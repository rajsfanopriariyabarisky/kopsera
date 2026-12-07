<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Bursa Tiket Permintaan & Diskusi Teknis';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
if ($primerId <= 0) {
    throw new RuntimeException('Akun pengguna tidak terhubung dengan Koperasi Primer.');
}

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'claim_quota') {
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $claimQty = round((float) ($_POST['claim_qty'] ?? 0), 2);
            $batchId = (int) ($_POST['batch_id'] ?? 0);

            if ($ticketId <= 0 || $claimQty <= 0) {
                throw new RuntimeException('Jumlah kuota yang diklaim harus lebih besar dari 0.');
            }

            $db->beginTransaction();

            // 1. Kunci baris Koperasi Primer untuk cek status & skor reputasi
            $coopStmt = $db->prepare("
                SELECT id, name, reliability_score, verification_status
                FROM cooperatives
                WHERE id = :pid AND type = 'PRIMER'
                FOR UPDATE
            ");
            $coopStmt->execute([':pid' => $primerId]);
            $coop = $coopStmt->fetch();

            if (!$coop || ($coop['verification_status'] ?? '') !== 'VERIFIED') {
                throw new RuntimeException('Status Koperasi Primer Anda belum terverifikasi untuk mengklaim tiket.');
            }

            // 2. Kunci baris Demand Ticket
            $tStmt = $db->prepare("
                SELECT
                    dt.*,
                    c.primer_id,
                    c.sekunder_id,
                    c.product_id,
                    c.selected_grade,
                    c.status AS contract_status,
                    p.type AS primer_type,
                    p.verification_status AS primer_verification_status,
                    p.parent_sekunder_id
                FROM demand_tickets dt
                INNER JOIN contracts c ON c.id = dt.contract_id
                LEFT JOIN cooperatives p ON p.id = c.primer_id
                WHERE dt.id = :tid
                FOR UPDATE
            ");
            $tStmt->execute([':tid' => $ticketId]);
            $ticket = $tStmt->fetch();

            if (!$ticket || (int) $ticket['primer_id'] !== $primerId) {
                throw new RuntimeException('Tiket kontrak ini bukan ditujukan kepada koperasi Anda.');
            }
            if (($ticket['primer_type'] ?? '') !== 'PRIMER' || ($ticket['primer_verification_status'] ?? '') !== 'VERIFIED') {
                throw new RuntimeException('Primer pada kontrak tidak bertipe PRIMER atau belum terverifikasi.');
            }
            if (
                (int) ($ticket['sekunder_id'] ?? 0) <= 0
                || (int) ($ticket['parent_sekunder_id'] ?? 0) <= 0
                || (int) $ticket['sekunder_id'] !== (int) $ticket['parent_sekunder_id']
            ) {
                throw new RuntimeException('Sekunder pada kontrak tidak sesuai dengan Sekunder induk Primer.');
            }
            if (!in_array($ticket['status'], ['OPEN', 'PARTIALLY_ALLOCATED'], true)) {
                throw new RuntimeException('Tiket permintaan sudah ditutup atau kuotanya telah terpenuhi.');
            }
            if (!in_array($ticket['contract_status'], ['WAITING_DP', 'ACTIVE', 'PRICE_LOCKED'], true)) {
                throw new RuntimeException('Kontrak untuk tiket ini belum aktif.');
            }
            if ($claimQty > (float) $ticket['remaining_qty']) {
                throw new RuntimeException('Jumlah klaim melebihi sisa kuota tiket (' . number_format((float) $ticket['remaining_qty'], 2, ',', '.') . ').');
            }

            // 3. Pastikan Primer memiliki kapabilitas aktif untuk produk ini
            $capStmt = $db->prepare("
                SELECT id FROM primer_product_capabilities
                WHERE primer_id = :pid AND product_id = :prod_id AND is_active = 1
                LIMIT 1
            ");
            $capStmt->execute([
                ':pid'     => $primerId,
                ':prod_id' => (int) $ticket['product_id'],
            ]);
            if (!$capStmt->fetch()) {
                throw new RuntimeException('Komoditas/produk ini belum terdaftar pada kapabilitas aktif koperasi Anda.');
            }

            // 4. Penalti pembatasan kuota 20% jika skor reputasi < 75
            if ((float) $coop['reliability_score'] < 75.0) {
                $existingStmt = $db->prepare("
                    SELECT COALESCE(SUM(committed_qty), 0)
                    FROM demand_allocations
                    WHERE ticket_id = :tid
                      AND primer_id = :pid
                      AND status NOT IN ('VETOED', 'REASSIGNED', 'DEFAULTED')
                ");
                $existingStmt->execute([':tid' => $ticketId, ':pid' => $primerId]);
                $alreadyClaimed = (float) $existingStmt->fetchColumn();
                $maxAllowed = round((float) $ticket['total_qty'] * 0.20, 2);

                if (($alreadyClaimed + $claimQty) > $maxAllowed) {
                    throw new RuntimeException(
                        'Skor reputasi di bawah 75 membatasi maksimal 20% kuota tiket (' . number_format($maxAllowed, 2, ',', '.') . ').'
                    );
                }
            }

            // 5. Jika memilih Batch Stok anggota, kunci dan reservasi stoknya
            // Kebijakan klaim tanpa batch tidak diubah; perubahan memerlukan keputusan terpisah.
            $linkedBatchId = null;
            if ($batchId > 0) {
                $bStmt = $db->prepare("
                    SELECT id, batch_code, grade_label, available_qty, reserved_qty
                    FROM primer_inventory_batches
                    WHERE id = :bid AND primer_id = :pid AND product_id = :prod_id AND status = 'AVAILABLE'
                    FOR UPDATE
                ");
                $bStmt->execute([
                    ':bid'     => $batchId,
                    ':pid'     => $primerId,
                    ':prod_id' => (int) $ticket['product_id'],
                ]);
                $batch = $bStmt->fetch();
                if (!$batch) {
                    throw new RuntimeException('Batch stok anggota yang dipilih tidak ditemukan atau tidak sesuai produk.');
                }
                if ($claimQty > (float) $batch['available_qty']) {
                    throw new RuntimeException('Stok tersedia pada batch ' . $batch['batch_code'] . ' tidak mencukupi.');
                }
                if (strcasecmp(trim((string) $batch['grade_label']), trim((string) $ticket['selected_grade'])) !== 0) {
                    throw new RuntimeException('Grade batch tidak cocok dengan kebutuhan Buyer pada tiket.');
                }

                $db->prepare("
                    UPDATE primer_inventory_batches
                    SET available_qty = available_qty - :q1,
                        reserved_qty = reserved_qty + :q2
                    WHERE id = :bid
                ")->execute([
                    ':q1'  => $claimQty,
                    ':q2'  => $claimQty,
                    ':bid' => $batchId,
                ]);
                $linkedBatchId = $batchId;
            }

            // 6. Simpan ke demand_allocations
            $lotCode = 'LOT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insAlloc = $db->prepare("
                INSERT INTO demand_allocations (
                    allocation_lot_code, ticket_id, primer_id, batch_id,
                    committed_qty, h2_checkin_status, status
                ) VALUES (
                    :lot, :tid, :pid, :bid,
                    :qty, 'PENDING', 'LOCKED_BY_PRIMER'
                )
            ");
            $insAlloc->execute([
                ':lot' => $lotCode,
                ':tid' => $ticketId,
                ':pid' => $primerId,
                ':bid' => $linkedBatchId,
                ':qty' => $claimQty,
            ]);
            $newAllocId = (int) $db->lastInsertId();

            // 7. Kurangi remaining_qty pada demand_tickets
            $newRemaining = round((float) $ticket['remaining_qty'] - $claimQty, 2);
            $newTicketStatus = ($newRemaining <= 0) ? 'FULLY_ALLOCATED' : 'PARTIALLY_ALLOCATED';

            $db->prepare("
                UPDATE demand_tickets
                SET remaining_qty = :rem,
                    status = :st
                WHERE id = :tid
            ")->execute([
                ':rem' => $newRemaining,
                ':st'  => $newTicketStatus,
                ':tid' => $ticketId,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $newAllocId,
                'PRIMER_CLAIM_TICKET_QUOTA',
                ['ticket_remaining_qty' => $ticket['remaining_qty']],
                [
                    'allocation_lot_code'  => $lotCode,
                    'ticket_code'          => $ticket['ticket_code'],
                    'committed_qty'        => $claimQty,
                    'batch_id'             => $linkedBatchId,
                    'ticket_remaining_qty' => $newRemaining,
                ],
                'Klaim kuota mandiri oleh Koperasi Primer pada bursa tiket permintaan.'
            );

            $db->prepare("
                INSERT INTO contract_primers (contract_id, primer_id, allocated_qty, status)
                VALUES (:cid, :pid, :qty, 'APPROVED')
                ON DUPLICATE KEY UPDATE
                    allocated_qty = allocated_qty + VALUES(allocated_qty),
                    status = 'APPROVED'
            ")->execute([
                ':cid' => (int) $ticket['contract_id'],
                ':pid' => $primerId,
                ':qty' => $claimQty,
            ]);

            $db->commit();
            $flashSuccess = 'Klaim kuota berhasil dicatat dengan kode lot ' . $lotCode . '. Menunggu persetujuan Koperasi Sekunder.';
        } elseif ($action === 'post_discussion') {
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $message = trim($_POST['message'] ?? '');
            if ($ticketId <= 0 || $message === '') {
                throw new RuntimeException('Pesan diskusi teknis tidak boleh kosong.');
            }

            $insDisc = $db->prepare("
                INSERT INTO ticket_discussions (ticket_id, sender_user_id, sender_coop_id, message)
                VALUES (:tid, :uid, :cid, :msg)
            ");
            $insDisc->execute([
                ':tid' => $ticketId,
                ':uid' => (int) $currentUser['id'],
                ':cid' => $primerId,
                ':msg' => $message,
            ]);
            $flashSuccess = 'Pertanyaan / catatan teknis berhasil dikirim ke moderator Sekunder.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

// Ambil status reputasi & verifikasi Koperasi Primer
$primerMetaStmt = $db->prepare("SELECT reliability_score, verification_status FROM cooperatives WHERE id = :pid LIMIT 1");
$primerMetaStmt->execute([':pid' => $primerId]);
$primerMeta = $primerMetaStmt->fetch() ?: ['reliability_score' => 100, 'verification_status' => 'VERIFIED'];
$reliabilityScore = (float) ($primerMeta['reliability_score'] ?? 100);
$isVerifiedCoop = (($primerMeta['verification_status'] ?? '') === 'VERIFIED');
$hasQuotaPenalty = ($reliabilityScore < 75.0);

// Ambil Tiket Permintaan Terbuka (Identitas Buyer Disamarkan via masked_code)
$ticketsStmt = $db->prepare("
    SELECT
        dt.*,
        c.contract_number,
        c.contract_type,
        c.selected_grade,
        c.product_id,
        c.status AS contract_status,
        b.masked_code AS buyer_masked_code,
        b.business_sector,
        p.name AS product_name,
        p.unit,
        (
            SELECT COALESCE(SUM(da.committed_qty), 0)
            FROM demand_allocations da
            WHERE da.ticket_id = dt.id
              AND da.primer_id = :pid_sub
              AND da.status NOT IN ('VETOED', 'REASSIGNED', 'DEFAULTED')
        ) AS my_committed_qty
    FROM demand_tickets dt
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    INNER JOIN primer_product_capabilities ppc
        ON ppc.product_id = c.product_id
       AND ppc.primer_id = :pid_cap
       AND ppc.is_active = 1
    WHERE dt.status IN ('OPEN', 'PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER')
      AND c.status IN ('WAITING_DP', 'ACTIVE', 'PRICE_LOCKED')
      AND c.primer_id = :pid_contract
    ORDER BY FIELD(dt.status, 'OPEN', 'PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER'), dt.delivery_date ASC
");
$ticketsStmt->execute([
    ':pid_sub' => $primerId,
    ':pid_cap' => $primerId,
    ':pid_contract' => $primerId,
]);
$tickets = $ticketsStmt->fetchAll();

// Ambil Batch Stok Tersedia milik Primer untuk Dropdown Klaim
$batchesStmt = $db->prepare("
    SELECT id, product_id, batch_code, grade_label, source_member_name, available_qty
    FROM primer_inventory_batches
    WHERE primer_id = :pid AND status = 'AVAILABLE' AND available_qty > 0
    ORDER BY production_date ASC
");
$batchesStmt->execute([':pid' => $primerId]);
$availableBatches = $batchesStmt->fetchAll();

// Ambil Diskusi Teknis untuk Tiket yang Tampil
$discByTicket = [];
if (!empty($tickets)) {
    $tIds = array_map(static fn($r) => (int) $r['id'], $tickets);
    $ph = implode(',', array_fill(0, count($tIds), '?'));
    $dStmt = $db->prepare("
        SELECT
            td.*,
            u.full_name,
            u.role AS sender_role,
            coop.name AS coop_name
        FROM ticket_discussions td
        INNER JOIN users u ON td.sender_user_id = u.id
        INNER JOIN cooperatives coop ON td.sender_coop_id = coop.id
        WHERE td.ticket_id IN ($ph)
          AND td.is_retracted = 0
        ORDER BY td.created_at ASC
    ");
    $dStmt->execute($tIds);
    foreach ($dStmt->fetchAll() as $dRow) {
        $discByTicket[(int) $dRow['ticket_id']][] = $dRow;
    }
}

// Ringkasan KPI Bursa Tiket
$claimableTicketsCount = 0;
$totalOpenRemainingQty = 0.0;
$totalMyCommittedQty = 0.0;
$totalMyCommittedValue = 0.0;

foreach ($tickets as $tStat) {
    $rem = (float) ($tStat['remaining_qty'] ?? 0);
    $mine = (float) ($tStat['my_committed_qty'] ?? 0);
    $price = (float) ($tStat['primer_unit_price'] ?? 0);

    if (in_array($tStat['status'] ?? '', ['OPEN', 'PARTIALLY_ALLOCATED'], true) && $rem > 0) {
        $claimableTicketsCount++;
        $totalOpenRemainingQty += $rem;
    }
    $totalMyCommittedQty += $mine;
    $totalMyCommittedValue += ($mine * $price);
}

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  :root {
    --kp-forest-950: #0a140e;
    --kp-forest-900: #0f1d14;
    --kp-forest-800: #162b1e;
    --kp-forest-700: #1f3d2b;
    --kp-lime: #b8dc72;
    --kp-lime-bright: #ccf085;
    --kp-lime-soft: rgba(184, 220, 114, 0.16);
    --kp-canvas: #f5f7f5;
    --kp-surface: #ffffff;
    --kp-subtle: #f4f7f5;
    --kp-border: #e1e8e3;
    --kp-border-strong: #c8d4cc;
    --kp-text-main: #101b14;
    --kp-text-sub: #47584d;
    --kp-text-muted: #6f8075;
  }

  /* Sinkronisasi Shell & Sidebar Dark Green + Clean White */
  body {
    background-color: var(--kp-canvas);
    color: var(--kp-text-main);
  }

  .sidebar {
    background: linear-gradient(180deg, var(--kp-forest-900) 0%, var(--kp-forest-950) 100%);
    border-right: 1px solid rgba(255, 255, 255, 0.08);
    color: #f4f7f4;
  }

  .sidebar-brand {
    background: rgba(255, 255, 255, 0.02);
    border-bottom-color: rgba(255, 255, 255, 0.08);
  }

  .brand-mark {
    background: linear-gradient(135deg, var(--kp-lime) 0%, #7cb832 100%);
    color: var(--kp-forest-950);
    box-shadow: 0 4px 12px rgba(184, 220, 114, 0.25);
  }

  .brand-title { color: #ffffff; }
  .brand-sub { color: #96ab9d; }

  .sidebar-role-box {
    background: rgba(184, 220, 114, 0.09);
    border-color: rgba(184, 220, 114, 0.24);
  }

  .sidebar-role-tag {
    background: var(--kp-lime);
    color: var(--kp-forest-950);
  }

  .sidebar-entity-name { color: #f3f7f4; }
  .nav-section-label { color: #7d9485; }

  .nav-link {
    color: #c5d4c9;
    border-left: 3px solid transparent;
  }

  .nav-link:hover {
    background: rgba(255, 255, 255, 0.07);
    color: #ffffff;
  }

  .nav-link.active {
    background: var(--kp-lime-soft);
    color: var(--kp-lime);
    border-left-color: var(--kp-lime);
    box-shadow: none;
  }

  .sidebar-footer {
    background: rgba(0, 0, 0, 0.18);
    border-top-color: rgba(255, 255, 255, 0.08);
  }

  .sidebar-footer .btn,
  .sidebar-footer a {
    background: rgba(255, 255, 255, 0.07);
    border-color: rgba(255, 255, 255, 0.16);
    color: #ffffff;
  }

  .sidebar-footer .btn:hover,
  .sidebar-footer a:hover {
    background: rgba(220, 38, 38, 0.22);
    border-color: rgba(248, 113, 113, 0.45);
    color: #fecaca;
  }

  .topbar {
    background: rgba(255, 255, 255, 0.96);
    border-bottom-color: var(--kp-border);
  }

  .page-heading {
    color: var(--kp-forest-900);
    font-weight: 800;
  }

  .user-pill {
    background: #f1f5f2;
    border-color: var(--kp-border);
    color: var(--kp-forest-900);
    white-space: nowrap;
  }

  /* Tombol & Badge Anti-Potong */
  .btn-primary {
    background: var(--kp-forest-800);
    border-color: var(--kp-forest-800);
    color: #ffffff;
    font-weight: 700;
    border-radius: 10px;
    white-space: nowrap;
  }

  .btn-primary:hover:not(:disabled) {
    background: var(--kp-forest-900);
  }

  .btn-secondary {
    background: #ffffff;
    border-color: var(--kp-border-strong);
    color: var(--kp-forest-900);
    font-weight: 700;
    border-radius: 10px;
    white-space: nowrap;
  }

  .btn-secondary:hover:not(:disabled) {
    background: #ecf4ee;
    border-color: var(--kp-forest-800);
  }

  .badge {
    white-space: nowrap;
    flex-shrink: 0;
  }

  /* KPI Strip */
  .mkt-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .mkt-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .mkt-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .mkt-kpi-card.is-lime::after {
    background: var(--kp-lime);
  }

  .mkt-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .mkt-kpi-val {
    font-size: 1.26rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .mkt-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
  }

  /* Shield Banner */
  .shield-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.85rem 1.15rem;
    border-radius: 14px;
    margin-bottom: 1.2rem;
    background: #f1f7f3;
    border: 1px solid #cde0d3;
    border-left: 4px solid var(--kp-forest-800);
    font-size: 0.83rem;
    color: var(--kp-text-sub);
    line-height: 1.48;
  }

  /* Filter Toolbar */
  .mkt-filter-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    flex-wrap: wrap;
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 0.95rem 1.15rem;
    margin-bottom: 1.25rem;
    box-shadow: 0 3px 10px rgba(15, 29, 20, 0.03);
  }

  .mkt-filter-inputs {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
    flex: 1;
  }

  .mkt-search-input,
  .mkt-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .mkt-search-input {
    min-width: 245px;
    flex: 1;
    max-width: 360px;
  }

  .mkt-search-input:focus,
  .mkt-select:focus {
    outline: none;
    background: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 0 0 3px rgba(22, 43, 30, 0.1);
  }

  /* Ticket Cards */
  .mkt-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.3rem 1.4rem;
    margin-bottom: 1.25rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
    transition: border-color 0.16s ease, box-shadow 0.16s ease;
  }

  .mkt-card:hover {
    border-color: #bfd1c4;
    box-shadow: 0 8px 20px rgba(15, 29, 20, 0.065);
  }

  .mkt-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1rem;
    flex-wrap: wrap;
    padding-bottom: 0.9rem;
    border-bottom: 1px solid var(--kp-border);
  }

  .ticket-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.2rem 0.65rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.74rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
  }

  .mkt-title {
    font-size: 1.02rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    margin-top: 0.4rem;
  }

  .mkt-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
    gap: 0.85rem;
    margin: 0.95rem 0;
    padding: 0.9rem 1rem;
    background: #f6f9f7;
    border: 1px solid #e3ece6;
    border-radius: 12px;
    font-size: 0.84rem;
  }

  .mkt-meta-label {
    color: var(--kp-text-muted);
    font-size: 0.73rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    display: block;
    margin-bottom: 0.2rem;
  }

  /* Quota Progress Bar */
  .quota-bar-wrap {
    margin: 0.75rem 0 0.95rem;
  }

  .quota-bar-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 0.78rem;
    color: var(--kp-text-sub);
    margin-bottom: 0.35rem;
  }

  .quota-bar-track {
    height: 8px;
    width: 100%;
    border-radius: 999px;
    background: #e4ece7;
    overflow: hidden;
  }

  .quota-bar-fill {
    height: 100%;
    background: linear-gradient(90deg, #162b1e 0%, #86b832 100%);
    border-radius: 999px;
  }

  /* Forum Diskusi Teknis */
  .disc-wrap {
    margin-top: 0.9rem;
    padding: 0.95rem 1.05rem;
    background: #f8faf8;
    border: 1px solid var(--kp-border);
    border-radius: 12px;
  }

  .disc-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    margin-bottom: 0.55rem;
    font-size: 0.81rem;
    font-weight: 800;
    color: var(--kp-forest-900);
  }

  .disc-row {
    padding: 0.55rem 0;
    border-bottom: 1px dashed var(--kp-border);
    font-size: 0.83rem;
    line-height: 1.48;
  }

  .disc-row:last-of-type {
    border-bottom: none;
  }

  .disc-form {
    display: flex;
    gap: 0.55rem;
    margin-top: 0.65rem;
  }

  /* Modal Estimate Box */
  .claim-calc-panel {
    padding: 0.85rem 1rem;
    border-radius: 12px;
    background: #f2f8f4;
    border: 1px solid #cde0d3;
    margin-bottom: 1rem;
    font-size: 0.83rem;
    color: var(--kp-text-sub);
  }

  .claim-calc-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.5rem;
  }

  /* Pagination Bar */
  .kp-pagination-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.85rem;
    flex-wrap: wrap;
    padding: 0.85rem 1.15rem;
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    margin-top: 0.5rem;
  }

  .kp-pagination-info {
    font-size: 0.8rem;
    color: var(--kp-text-muted);
  }

  .kp-pagination-controls {
    display: flex;
    align-items: center;
    gap: 0.35rem;
  }

  .kp-page-btn {
    min-width: 34px;
    height: 34px;
    padding: 0 0.65rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.79rem;
    font-weight: 700;
    cursor: pointer;
  }

  .kp-page-btn.active {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
  }

  .kp-page-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
  }

  @media (max-width: 640px) {
    .mkt-search-input,
    .mkt-select {
      width: 100%;
      max-width: none;
    }
    .disc-form {
      flex-direction: column;
    }
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if (!$isVerifiedCoop): ?>
  <div class="alert alert-danger">
    <strong>Akun Koperasi Belum Terverifikasi:</strong> Anda dapat melihat daftar tiket permintaan, namun tombol klaim kuota terkunci hingga Koperasi Sekunder menyelesaikan verifikasi badan hukum koperasi Anda.
  </div>
<?php elseif ($hasQuotaPenalty): ?>
  <div class="alert alert-warning">
    <strong>Pembatasan Kuota Aktif (Skor Reputasi <?= number_format($reliabilityScore, 0) ?>/100):</strong> Maksimal akumulasi klaim koperasi Anda per tiket dibatasi <strong>20% dari total volume tiket</strong> hingga skor keandalan kembali mencapai &ge; 75.
  </div>
<?php endif; ?>

<!-- 1. KPI Strip Bursa Tiket -->
<div class="mkt-kpi-grid">
  <div class="mkt-kpi-card is-lime">
    <div class="mkt-kpi-label">Tiket Terbuka Diklaim</div>
    <div class="mkt-kpi-val"><?= number_format($claimableTicketsCount, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">dari <?= count($tickets) ?> Tiket</small></div>
    <div class="mkt-kpi-sub">Total sisa kuota terbuka: <strong><?= number_format($totalOpenRemainingQty, 0, ',', '.') ?></strong> unit</div>
  </div>

  <div class="mkt-kpi-card">
    <div class="mkt-kpi-label">Total Komitmen Anda</div>
    <div class="mkt-kpi-val"><?= number_format($totalMyCommittedQty, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Unit</small></div>
    <div class="mkt-kpi-sub">Akumulasi volume yang sudah dikunci</div>
  </div>

  <div class="mkt-kpi-card is-lime">
    <div class="mkt-kpi-label">Estimasi Nilai Komitmen</div>
    <div class="mkt-kpi-val"><?= formatRupiah($totalMyCommittedValue) ?></div>
    <div class="mkt-kpi-sub">Berdasarkan harga bersih Primer per tiket</div>
  </div>

  <div class="mkt-kpi-card">
    <div class="mkt-kpi-label">Batas Klaim &amp; Reputasi</div>
    <div class="mkt-kpi-val"><?= $hasQuotaPenalty ? 'Maks 20%' : 'Maks 100%' ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">(Skor <?= number_format($reliabilityScore, 0) ?>)</small></div>
    <div class="mkt-kpi-sub"><?= count($availableBatches) ?> batch stok siap ditautkan</div>
  </div>
</div>

<!-- 2. Shield Banner Perlindungan Rantai Pasok -->
<div class="shield-banner">
  <div>
    <strong>Perlindungan Rantai Pasok Kopsera:</strong> Identitas perusahaan Buyer ditampilkan menggunakan <strong>Kode Anonim</strong>. Seluruh pengiriman dan penagihan dikoordinasikan satu pintu melalui Koperasi Sekunder Kabupaten Garut.
  </div>
  <a href="<?= e(BASE_URL . '/primer/inventory_batches.php') ?>" class="btn btn-secondary btn-sm">Kelola Batch Stok &rarr;</a>
</div>

<?php if (empty($tickets)): ?>
  <div class="card" style="text-align: center; color: var(--kp-text-muted); padding: 2.25rem;">
    <strong style="display: block; color: var(--kp-forest-900); font-size: 1rem; margin-bottom: 0.35rem;">Belum Ada Tiket Permintaan Terbuka</strong>
    Saat ini belum ada tiket permintaan yang sesuai dengan katalog kapabilitas aktif koperasi Anda. Pastikan komoditas usaha Anda sudah aktif di menu <a href="<?= e(BASE_URL . '/primer/capabilities.php') ?>" style="font-weight: 700; text-decoration: underline;">Profil &amp; Kapabilitas</a>.
  </div>
<?php else: ?>
  <!-- 3. Filter & Pencarian Bursa -->
  <div class="mkt-filter-bar">
    <div class="mkt-filter-inputs">
      <input type="text" id="mktSearchInput" class="mkt-search-input" placeholder="Cari kode tiket, komoditas, grade, atau kode buyer...">
      <select id="mktStatusFilter" class="mkt-select">
        <option value="">Semua Status Tiket</option>
        <option value="CLAIMABLE">Bisa Diklaim (OPEN / PARTIAL)</option>
        <option value="FILLED">Kuota Terpenuhi</option>
      </select>
      <select id="mktModeFilter" class="mkt-select">
        <option value="">Semua Jalur Logistik</option>
        <option value="HUB_CONSOLIDATION">HUB_CONSOLIDATION</option>
        <option value="DIRECT_DROP_WHITELABEL">DIRECT_DROP_WHITELABEL</option>
      </select>
    </div>
    <span class="badge badge-neutral" id="mktCountBadge"><?= count($tickets) ?> Tiket Ditampilkan</span>
  </div>

  <div id="mktTicketsContainer">
    <?php foreach ($tickets as $tk): ?>
      <?php
        $tid = (int) $tk['id'];
        $totalQty = max(0.01, (float) $tk['total_qty']);
        $remQty = (float) $tk['remaining_qty'];
        $myQty = (float) $tk['my_committed_qty'];
        $filledQty = max(0.0, round($totalQty - $remQty, 2));
        $filledPct = min(100, round(($filledQty / $totalQty) * 100, 1));

        $canClaim = $isVerifiedCoop && in_array($tk['status'], ['OPEN', 'PARTIALLY_ALLOCATED'], true) && $remQty > 0;
        $discs = $discByTicket[$tid] ?? [];

        // Hitung batas maksimal yang bisa diklaim Primer ini
        $effectiveMaxClaim = $remQty;
        if ($hasQuotaPenalty) {
            $maxTwentyPct = round($totalQty * 0.20, 2);
            $remainingCap = max(0.0, round($maxTwentyPct - $myQty, 2));
            $effectiveMaxClaim = min($remQty, $remainingCap);
        }

        $searchBlob = strtolower(
            ($tk['ticket_code'] ?? '') . ' ' .
            ($tk['product_name'] ?? '') . ' ' .
            ($tk['selected_grade'] ?? '') . ' ' .
            ($tk['buyer_masked_code'] ?? '') . ' ' .
            ($tk['business_sector'] ?? '')
        );
      ?>
      <div
        class="mkt-card"
        data-ticket-card="true"
        data-search="<?= e($searchBlob) ?>"
        data-claim-state="<?= $canClaim ? 'CLAIMABLE' : 'FILLED' ?>"
        data-mode="<?= e((string) ($tk['delivery_mode'] ?? '')) ?>">
        <div class="mkt-top">
          <div>
            <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
              <span class="ticket-code-pill"><?= e((string) $tk['ticket_code']) ?></span>
              <span class="badge <?= $canClaim ? 'badge-info' : 'badge-success' ?>"><?= e((string) $tk['status']) ?></span>
              <span class="badge badge-neutral"><?= e((string) $tk['buyer_masked_code']) ?> (<?= e((string) $tk['business_sector']) ?>)</span>
              <span class="badge badge-neutral">Termin #<?= (int) $tk['termin_number'] ?></span>
            </div>
            <div class="mkt-title">
              <?= e((string) $tk['product_name']) ?> &mdash; Mutu/Grade: <?= e((string) $tk['selected_grade']) ?>
            </div>
          </div>
          <div>
            <?php if ($canClaim && $effectiveMaxClaim > 0): ?>
              <button
                type="button"
                class="btn btn-primary btn-sm"
                onclick='openClaimModal(<?= json_encode([
                    "ticket_id"    => $tid,
                    "ticket_code"  => (string) $tk["ticket_code"],
                    "product_id"   => (int) $tk["product_id"],
                    "product_name" => (string) $tk["product_name"],
                    "grade"        => (string) $tk["selected_grade"],
                    "rem_qty"      => $remQty,
                    "max_claim"    => $effectiveMaxClaim,
                    "has_penalty"  => $hasQuotaPenalty,
                    "unit"         => (string) $tk["unit"],
                    "unit_price"   => (float) $tk["primer_unit_price"],
                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                + Klaim Kuota Suplai
              </button>
            <?php elseif ($canClaim && $effectiveMaxClaim <= 0): ?>
              <span class="badge badge-warning">Batas 20% Tercapai</span>
            <?php else: ?>
              <span class="badge badge-success">Kuota Terpenuhi</span>
            <?php endif; ?>
          </div>
        </div>

        <div class="quota-bar-wrap">
          <div class="quota-bar-head">
            <span>Progres Pemenuhan Kuota Tiket: <strong><?= number_format($filledQty, 0, ',', '.') ?> / <?= number_format($totalQty, 0, ',', '.') ?> <?= e((string) $tk['unit']) ?></strong></span>
            <span><strong><?= number_format($filledPct, 0) ?>%</strong> Terisi</span>
          </div>
          <div class="quota-bar-track">
            <div class="quota-bar-fill" style="width: <?= $filledPct ?>%;"></div>
          </div>
        </div>

        <div class="mkt-grid">
          <div>
            <span class="mkt-meta-label">Jadwal Kirim</span>
            <strong style="color: var(--kp-forest-900);"><?= e((string) $tk['delivery_date']) ?></strong>
          </div>
          <div>
            <span class="mkt-meta-label">Sisa Kuota Tersedia</span>
            <strong style="color: var(--kp-forest-800);"><?= number_format($remQty, 0, ',', '.') ?> <?= e((string) $tk['unit']) ?></strong>
            <small style="color: var(--kp-text-muted); display: block;">dari total <?= number_format($totalQty, 0, ',', '.') ?> <?= e((string) $tk['unit']) ?></small>
          </div>
          <div>
            <span class="mkt-meta-label">Harga Bersih Primer</span>
            <strong style="color: var(--kp-forest-900);"><?= formatRupiah($tk['primer_unit_price']) ?></strong>
            <small style="color: var(--kp-text-muted); display: block;">per <?= e((string) $tk['unit']) ?></small>
          </div>
          <div>
            <span class="mkt-meta-label">Komitmen Koperasi Anda</span>
            <strong style="color: <?= $myQty > 0 ? 'var(--kp-forest-800)' : 'var(--kp-text-muted)' ?>;"><?= number_format($myQty, 0, ',', '.') ?> <?= e((string) $tk['unit']) ?></strong>
          </div>
          <div>
            <span class="mkt-meta-label">Jalur Logistik</span>
            <span class="badge <?= ($tk['delivery_mode'] ?? '') === 'DIRECT_DROP_WHITELABEL' ? 'badge-warning' : 'badge-neutral' ?>" style="margin-top: 0.15rem;">
              <?= e((string) $tk['delivery_mode']) ?>
            </span>
          </div>
        </div>

        <div class="disc-wrap">
          <div class="disc-header">
            <span>Forum Klarifikasi Teknis (Primer &mdash; Sekunder)</span>
            <span class="badge badge-neutral"><?= count($discs) ?> Pesan</span>
          </div>
          <?php if (empty($discs)): ?>
            <div style="font-size: 0.81rem; color: var(--kp-text-muted);">Belum ada diskusi teknis pada tiket ini. Gunakan kolom di bawah untuk menanyakan detail sortasi, ukuran, atau kemasan.</div>
          <?php else: ?>
            <?php foreach ($discs as $d): ?>
              <div class="disc-row">
                <div style="display: flex; align-items: center; gap: 0.45rem; flex-wrap: wrap;">
                  <strong style="color: var(--kp-forest-900);"><?= e((string) $d['full_name']) ?></strong>
                  <span style="color: var(--kp-text-sub);">(<?= e((string) $d['coop_name']) ?>)</span>
                  <span class="badge <?= ($d['sender_role'] ?? '') === 'SEKUNDER' ? 'badge-info' : 'badge-neutral' ?>"><?= e((string) $d['sender_role']) ?></span>
                  <small style="color: var(--kp-text-muted);"><?= e((string) $d['created_at']) ?></small>
                </div>
                <div style="margin-top: 0.25rem; color: var(--kp-text-main);"><?= e((string) $d['message']) ?></div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
          <form method="POST" action="" class="disc-form">
            <?= csrfField() ?>
            <input type="hidden" name="form_action" value="post_discussion">
            <input type="hidden" name="ticket_id" value="<?= $tid ?>">
            <input type="text" name="message" class="form-control" placeholder="Tanyakan detail ukuran/kemasan/jadwal ke Koperasi Sekunder..." required>
            <button type="submit" class="btn btn-secondary btn-sm">Kirim Pesan</button>
          </form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <div id="mktNoMatchBox" class="card" style="display: none; text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
    Tidak ada tiket permintaan yang sesuai dengan kata kunci pencarian atau filter yang dipilih.
  </div>

  <div id="mktPaginationBar" class="kp-pagination-bar" style="display: none;">
    <div id="mktPaginationInfo" class="kp-pagination-info"></div>
    <div id="mktPaginationControls" class="kp-pagination-controls"></div>
  </div>
<?php endif; ?>

<!-- Modal Klaim Kuota Tiket -->
<div id="modalClaimQuota" class="modal-backdrop">
  <div class="modal-box" style="max-width: 540px;">
    <div class="modal-header">
      <h3 class="card-title" id="claimModalTitle">Klaim Kuota Suplai</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeClaimModal()">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="claim_quota">
      <input type="hidden" name="ticket_id" id="clm_ticket_id">

      <div id="clm_penalty_note" class="alert alert-warning" style="display: none; font-size: 0.81rem;">
        Karena skor reputasi koperasi di bawah 75, maksimal klaim pada tiket ini dibatasi hingga <strong id="clm_penalty_max_txt">0</strong>.
      </div>

      <div class="form-group">
        <label class="form-label" id="clm_qty_label">Jumlah Kuota yang Disanggupi</label>
        <input type="number" name="claim_qty" id="clm_qty" class="form-control" min="0.01" step="0.01" oninput="updateClaimEstimate()" required>
        <span class="form-hint" id="clm_unit_price_hint">Harga bersih satuan: Rp 0</span>
      </div>

      <div class="claim-calc-panel">
        <div class="claim-calc-row">
          <span>Estimasi Pendapatan Bersih Primer:</span>
          <strong id="clm_est_val" style="color: var(--kp-forest-900); font-size: 0.95rem;">Rp 0</strong>
        </div>
        <div style="font-size: 0.74rem; color: var(--kp-text-muted); margin-top: 0.2rem;">
          *Nilai aktual mengikuti berat bersih lolos QC pada Berita Acara Serah Terima (BAST).
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Tautkan Batch Stok Anggota (Opsional &mdash; Reservasi FIFO)</label>
        <select name="batch_id" id="clm_batch_select" class="form-control"></select>
        <span class="form-hint">Jika dipilih, stok pada batch anggota otomatis di-reservasi sebesar kuota klaim.</span>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeClaimModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Kunci Komitmen Kuota</button>
      </div>
    </form>
  </div>
</div>

<script>
  const PRIMER_BATCHES = <?= json_encode($availableBatches, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  let activeClaimData = null;

  function formatIdrSafe(val) {
    if (typeof Kopsera !== 'undefined' && Kopsera.formatRupiah) {
      return Kopsera.formatRupiah(val);
    }
    return 'Rp ' + Math.round(val).toLocaleString('id-ID');
  }

  function updateClaimEstimate() {
    if (!activeClaimData) return;
    const qty = parseFloat(document.getElementById('clm_qty').value) || 0;
    const est = qty * activeClaimData.unit_price;
    const estEl = document.getElementById('clm_est_val');
    if (estEl) {
      estEl.textContent = formatIdrSafe(est);
    }
  }

  function openClaimModal(data) {
    activeClaimData = data;
    document.getElementById('claimModalTitle').textContent = 'Klaim Kuota: ' + data.ticket_code + ' (' + data.product_name + ')';
    document.getElementById('clm_ticket_id').value = data.ticket_id;

    const maxAllowed = Number(data.max_claim || data.rem_qty || 0);
    document.getElementById('clm_qty_label').textContent =
      'Jumlah Sanggup Suplai (' + data.unit + ', Maks: ' + maxAllowed.toLocaleString('id-ID') + ')';
    document.getElementById('clm_unit_price_hint').textContent =
      'Harga bersih Primer: ' + formatIdrSafe(data.unit_price) + ' / ' + data.unit + ' (Grade ' + data.grade + ')';

    const penaltyBox = document.getElementById('clm_penalty_note');
    if (data.has_penalty) {
      penaltyBox.style.display = 'block';
      document.getElementById('clm_penalty_max_txt').textContent = maxAllowed.toLocaleString('id-ID') + ' ' + data.unit;
    } else {
      penaltyBox.style.display = 'none';
    }

    const qtyInput = document.getElementById('clm_qty');
    qtyInput.max = maxAllowed;
    qtyInput.value = maxAllowed;

    const bSel = document.getElementById('clm_batch_select');
    bSel.innerHTML = '<option value="0">-- Tanpa Reservasi Batch Spesifik (Siapkan Menjelang H-2) --</option>';
    PRIMER_BATCHES.filter(b => Number(b.product_id) === Number(data.product_id)).forEach(b => {
      const opt = document.createElement('option');
      opt.value = b.id;
      opt.textContent = b.batch_code + ' — ' + b.source_member_name + ' (Grade ' + b.grade_label + ', Tersedia: ' + Number(b.available_qty).toLocaleString('id-ID') + ' ' + data.unit + ')';
      bSel.appendChild(opt);
    });

    updateClaimEstimate();
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalClaimQuota');
    } else {
      document.getElementById('modalClaimQuota').classList.add('open');
    }
  }

  function closeClaimModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalClaimQuota');
    } else {
      document.getElementById('modalClaimQuota').classList.remove('open');
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    const cards = Array.from(document.querySelectorAll('[data-ticket-card="true"]'));
    if (cards.length === 0) return;

    const searchInput = document.getElementById('mktSearchInput');
    const statusFilter = document.getElementById('mktStatusFilter');
    const modeFilter = document.getElementById('mktModeFilter');
    const countBadge = document.getElementById('mktCountBadge');
    const noMatchBox = document.getElementById('mktNoMatchBox');
    const bar = document.getElementById('mktPaginationBar');
    const info = document.getElementById('mktPaginationInfo');
    const controls = document.getElementById('mktPaginationControls');

    const PER_PAGE = 5;
    let currentPage = 1;
    let filteredCards = cards.slice();

    function applyFilter() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const st = statusFilter ? statusFilter.value : '';
      const md = modeFilter ? modeFilter.value : '';

      filteredCards = cards.filter(function (card) {
        const matchText = q === '' || (card.getAttribute('data-search') || '').includes(q);
        const matchSt   = st === '' || (card.getAttribute('data-claim-state') || '') === st;
        const matchMd   = md === '' || (card.getAttribute('data-mode') || '') === md;
        return matchText && matchSt && matchMd;
      });

      if (countBadge) {
        countBadge.textContent = filteredCards.length + ' Tiket Ditampilkan';
      }
      renderPage(1);
    }

    function renderPage(page) {
      const total = filteredCards.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      cards.forEach(function (c) { c.style.display = 'none'; });

      if (total === 0) {
        if (noMatchBox) noMatchBox.style.display = '';
        if (bar) bar.style.display = 'none';
        return;
      }

      if (noMatchBox) noMatchBox.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredCards.slice(start, end).forEach(function (c) { c.style.display = ''; });

      if (total <= PER_PAGE) {
        if (bar) bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> tiket (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

      controls.innerHTML = '';

      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'kp-page-btn';
      prevBtn.innerHTML = '&lsaquo;';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', function () {
        if (currentPage > 1) renderPage(currentPage - 1);
      });
      controls.appendChild(prevBtn);

      for (let i = 1; i <= totalPages; i++) {
        const numBtn = document.createElement('button');
        numBtn.type = 'button';
        numBtn.className = 'kp-page-btn' + (i === currentPage ? ' active' : '');
        numBtn.textContent = String(i);
        numBtn.addEventListener('click', function () { renderPage(i); });
        controls.appendChild(numBtn);
      }

      const nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'kp-page-btn';
      nextBtn.innerHTML = '&rsaquo;';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', function () {
        if (currentPage < totalPages) renderPage(currentPage + 1);
      });
      controls.appendChild(nextBtn);
    }

    if (searchInput) searchInput.addEventListener('input', applyFilter);
    if (statusFilter) statusFilter.addEventListener('change', applyFilter);
    if (modeFilter) modeFilter.addEventListener('change', applyFilter);
    renderPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>