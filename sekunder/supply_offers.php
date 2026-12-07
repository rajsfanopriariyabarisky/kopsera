<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Moderasi & Distribusi Suplai Primer';

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'verify_offer') {
            $offerId = (int) ($_POST['offer_id'] ?? 0);
            $newStatus = $_POST['new_status'] ?? 'VERIFIED_OPEN';
            $reason = trim($_POST['audit_reason'] ?? '');

            if (!in_array($newStatus, ['VERIFIED_OPEN', 'CANCELLED'], true)) {
                throw new RuntimeException('Status moderasi suplai tidak valid.');
            }
            if ($reason === '') {
                throw new RuntimeException('Catatan moderasi wajib diisi untuk audit log.');
            }

            $db->beginTransaction();

            $stmt = $db->prepare("SELECT * FROM supply_push_offers WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $offerId]);
            $offer = $stmt->fetch();

            if (!$offer) {
                throw new RuntimeException('Data pengajuan suplai tidak ditemukan.');
            }

            // Jika dibatalkan/ditolak, kembalikan sisa stok batch yang ter-reservasi
            if ($newStatus === 'CANCELLED' && (float) $offer['remaining_qty'] > 0) {
                $rem = round((float) $offer['remaining_qty'], 2);
                $batchStmt = $db->prepare("
                    SELECT id, primer_id, reserved_qty
                    FROM primer_inventory_batches
                    WHERE id = :bid AND primer_id = :pid
                    FOR UPDATE
                ");
                $batchStmt->execute([
                    ':bid' => (int) $offer['batch_id'],
                    ':pid' => (int) $offer['primer_id'],
                ]);
                $batch = $batchStmt->fetch();
                if (!$batch) {
                    throw new RuntimeException('Batch untuk sisa offer tidak ditemukan.');
                }
                if (round((float) $batch['reserved_qty'], 2) < $rem) {
                    throw new RuntimeException('Reservasi batch tidak mencukupi untuk mengembalikan sisa offer.');
                }

                $updBatch = $db->prepare("
                    UPDATE primer_inventory_batches
                    SET available_qty = available_qty + :q1,
                        reserved_qty = reserved_qty - :q2,
                        status = 'AVAILABLE'
                    WHERE id = :bid
                      AND primer_id = :pid
                      AND reserved_qty >= :required_qty
                ");
                $updBatch->execute([
                    ':q1'           => $rem,
                    ':q2'           => $rem,
                    ':bid'          => (int) $offer['batch_id'],
                    ':pid'          => (int) $offer['primer_id'],
                    ':required_qty' => $rem,
                ]);
                if ($updBatch->rowCount() !== 1) {
                    throw new RuntimeException('Reservasi batch berubah atau tidak mencukupi; pembatalan offer dibatalkan.');
                }
            }

            $upd = $db->prepare("
                UPDATE supply_push_offers
                SET status = :st,
                    remaining_qty = IF(:st_chk = 'CANCELLED', 0, remaining_qty)
                WHERE id = :id
            ");
            $upd->execute([
                ':st'     => $newStatus,
                ':st_chk' => $newStatus,
                ':id'     => $offerId,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'supply_push_offers',
                $offerId,
                'MODERATE_SUPPLY_PUSH_OFFER',
                ['status' => $offer['status']],
                ['status' => $newStatus],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Status pengajuan suplai ' . $offer['offer_code'] . ' diperbarui menjadi ' . $newStatus . '.';
        } elseif ($action === 'match_offer_to_ticket') {
            $offerId = (int) ($_POST['offer_id'] ?? 0);
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $allocQty = round((float) ($_POST['alloc_qty'] ?? 0), 2);
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($allocQty <= 0) {
                throw new RuntimeException('Volume distribusi harus lebih besar dari 0.');
            }
            if ($reason === '') {
                throw new RuntimeException('Alasan pencocokan suplai wajib diisi.');
            }

            $db->beginTransaction();

            $oStmt = $db->prepare("SELECT * FROM supply_push_offers WHERE id = :id FOR UPDATE");
            $oStmt->execute([':id' => $offerId]);
            $offer = $oStmt->fetch();

            if (!$offer || !in_array($offer['status'], ['VERIFIED_OPEN', 'PARTIALLY_ASSIGNED'], true)) {
                throw new RuntimeException('Pengajuan suplai tidak tersedia untuk didistribusikan.');
            }
            if ($allocQty > (float) $offer['remaining_qty']) {
                throw new RuntimeException('Volume distribusi melebihi sisa kapasitas suplai Primer.');
            }

            $tStmt = $db->prepare("
                SELECT
                    dt.*,
                    c.id AS contract_id,
                    c.primer_id AS contract_primer_id,
                    c.sekunder_id AS contract_sekunder_id,
                    c.product_id,
                    c.selected_grade,
                    contract_primer.type AS contract_primer_type,
                    contract_primer.verification_status AS contract_primer_verification_status,
                    contract_primer.parent_sekunder_id,
                    contract_sekunder.id AS contract_sekunder_record_id,
                    contract_sekunder.type AS contract_sekunder_type,
                    contract_sekunder.verification_status AS contract_sekunder_verification_status
                FROM demand_tickets dt
                INNER JOIN contracts c ON dt.contract_id = c.id
                LEFT JOIN cooperatives contract_primer ON contract_primer.id = c.primer_id
                LEFT JOIN cooperatives contract_sekunder ON contract_sekunder.id = c.sekunder_id
                WHERE dt.id = :tid
                FOR UPDATE
            ");
            $tStmt->execute([':tid' => $ticketId]);
            $ticket = $tStmt->fetch();

            if (!$ticket || !in_array($ticket['status'], ['OPEN', 'PARTIALLY_ALLOCATED'], true)) {
                throw new RuntimeException('Tiket permintaan tidak valid atau kuotanya sudah penuh.');
            }
            $sekunderId = (int) ($currentUser['cooperative_id'] ?? 0);
            if ($sekunderId <= 0 || $sekunderId !== (int) ($ticket['contract_sekunder_id'] ?? 0)) {
                throw new RuntimeException('Akun Sekunder Anda tidak sesuai dengan Sekunder pada kontrak tiket.');
            }
            if ((int) $ticket['contract_primer_id'] !== (int) $offer['primer_id']) {
                throw new RuntimeException('Primer pada offer tidak sama dengan Primer tujuan kontrak.');
            }
            if (
                ($ticket['contract_primer_type'] ?? '') !== 'PRIMER'
                || ($ticket['contract_primer_verification_status'] ?? '') !== 'VERIFIED'
            ) {
                throw new RuntimeException('Primer kontrak tidak bertipe PRIMER atau belum terverifikasi.');
            }
            if (
                (int) ($ticket['contract_sekunder_id'] ?? 0) <= 0
                || (int) ($ticket['parent_sekunder_id'] ?? 0) <= 0
                || (int) $ticket['contract_sekunder_id'] !== (int) $ticket['parent_sekunder_id']
                || (int) ($ticket['contract_sekunder_record_id'] ?? 0) !== (int) $ticket['contract_sekunder_id']
                || ($ticket['contract_sekunder_type'] ?? '') !== 'SEKUNDER'
                || ($ticket['contract_sekunder_verification_status'] ?? '') !== 'VERIFIED'
            ) {
                throw new RuntimeException('Sekunder kontrak harus VERIFIED dan sesuai dengan Sekunder induk Primer.');
            }
            if ((int) $ticket['product_id'] !== (int) $offer['product_id']) {
                throw new RuntimeException('Komoditas/produk pada tiket tidak cocok dengan pengajuan suplai Primer.');
            }
            if (strcasecmp(trim((string) $ticket['selected_grade']), trim((string) $offer['grade_label'])) !== 0) {
                throw new RuntimeException('Grade suplai Primer tidak cocok dengan Grade yang diminta Buyer.');
            }
            if ($allocQty > (float) $ticket['remaining_qty']) {
                throw new RuntimeException('Volume distribusi melebihi sisa kebutuhan pada tiket tujuan.');
            }

            $batchStmt = $db->prepare("
                SELECT id, reserved_qty, grade_label
                FROM primer_inventory_batches
                WHERE id = :bid AND primer_id = :pid AND product_id = :prod_id
                FOR UPDATE
            ");
            $batchStmt->execute([
                ':bid' => (int) $offer['batch_id'],
                ':pid' => (int) $offer['primer_id'],
                ':prod_id' => (int) $offer['product_id'],
            ]);
            $batch = $batchStmt->fetch();
            if (!$batch) {
                throw new RuntimeException('Batch penawaran suplai tidak ditemukan.');
            }
            if (strcasecmp(trim((string) $batch['grade_label']), trim((string) $ticket['selected_grade'])) !== 0) {
                throw new RuntimeException('Grade batch tidak cocok dengan kebutuhan Buyer.');
            }
            if ($allocQty > (float) $batch['reserved_qty']) {
                throw new RuntimeException('Volume distribusi melebihi reservasi batch yang tersedia.');
            }

            $lotCode = 'LOT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insAlloc = $db->prepare("
                INSERT INTO demand_allocations (
                    allocation_lot_code, ticket_id, primer_id, batch_id, supply_offer_id,
                    committed_qty, h2_checkin_status, status
                ) VALUES (
                    :lot, :tid, :pid, :bid, :oid,
                    :qty, 'PENDING', 'APPROVED_BY_SEKUNDER'
                )
            ");
            $insAlloc->execute([
                ':lot' => $lotCode,
                ':tid' => $ticketId,
                ':pid' => (int) $offer['primer_id'],
                ':bid' => (int) $offer['batch_id'],
                ':oid' => $offerId,
                ':qty' => $allocQty,
            ]);

            $newOfferRem = round((float) $offer['remaining_qty'] - $allocQty, 2);
            $newOfferSt = ($newOfferRem <= 0) ? 'FULLY_ASSIGNED' : 'PARTIALLY_ASSIGNED';
            $updOffer = $db->prepare("UPDATE supply_push_offers SET remaining_qty = :rem, status = :st WHERE id = :id");
            $updOffer->execute([':rem' => $newOfferRem, ':st' => $newOfferSt, ':id' => $offerId]);

            $newTicketRem = round((float) $ticket['remaining_qty'] - $allocQty, 2);
            $newTicketSt = ($newTicketRem <= 0) ? 'FULLY_ALLOCATED' : 'PARTIALLY_ALLOCATED';
            $updTicket = $db->prepare("UPDATE demand_tickets SET remaining_qty = :rem, status = :st WHERE id = :id");
            $updTicket->execute([':rem' => $newTicketRem, ':st' => $newTicketSt, ':id' => $ticketId]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'supply_push_offers',
                $offerId,
                'MATCH_SUPPLY_OFFER_TO_TICKET',
                ['offer_remaining' => $offer['remaining_qty']],
                [
                    'allocation_lot_code' => $lotCode,
                    'ticket_code'         => $ticket['ticket_code'],
                    'committed_qty'       => $allocQty,
                    'offer_remaining'     => $newOfferRem,
                ],
                $reason
            );

            $db->prepare("
                INSERT INTO contract_primers (contract_id, primer_id, allocated_qty, status)
                VALUES (:cid, :pid, :qty, 'APPROVED')
                ON DUPLICATE KEY UPDATE
                    allocated_qty = allocated_qty + VALUES(allocated_qty),
                    status = 'APPROVED'
            ")->execute([
                ':cid' => (int) $ticket['contract_id'],
                ':pid' => (int) $offer['primer_id'],
                ':qty' => $allocQty,
            ]);

            $db->commit();
            $flashSuccess = 'Suplai ' . $offer['offer_code'] . ' berhasil dipasangkan ke tiket ' . $ticket['ticket_code'] . ' (' . $lotCode . ').';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$offers = $db->query("
    SELECT
        spo.*,
        coop.coop_code,
        coop.name AS primer_name,
        p.name AS product_name,
        p.unit,
        pib.batch_code
    FROM supply_push_offers spo
    INNER JOIN cooperatives coop ON spo.primer_id = coop.id
    INNER JOIN products_catalog p ON spo.product_id = p.id
    INNER JOIN primer_inventory_batches pib ON spo.batch_id = pib.id
    ORDER BY FIELD(spo.status, 'SUBMITTED', 'VERIFIED_OPEN', 'PARTIALLY_ASSIGNED', 'FULLY_ASSIGNED', 'CANCELLED'), spo.ready_date ASC
")->fetchAll();

$openTickets = $db->query("
    SELECT
        dt.id,
        dt.ticket_code,
        dt.delivery_date,
        dt.remaining_qty,
        dt.primer_unit_price,
        c.product_id,
        b.company_name AS buyer_name,
        p.name AS product_name,
        p.unit
    FROM demand_tickets dt
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE dt.status IN ('OPEN', 'PARTIALLY_ALLOCATED')
      AND dt.remaining_qty > 0
    ORDER BY dt.delivery_date ASC
")->fetchAll();

// Statistik Ringkas Pengajuan Suplai
$totalOffers = count($offers);
$submittedOffers = 0;
$activeSupplyOffers = 0;
$fullyAssignedOffers = 0;

foreach ($offers as $ofStat) {
    if ($ofStat['status'] === 'SUBMITTED') {
        $submittedOffers++;
    }
    if (in_array($ofStat['status'], ['SUBMITTED', 'VERIFIED_OPEN', 'PARTIALLY_ASSIGNED'], true) && (float) $ofStat['remaining_qty'] > 0) {
        $activeSupplyOffers++;
    }
    if ($ofStat['status'] === 'FULLY_ASSIGNED') {
        $fullyAssignedOffers++;
    }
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
  .so-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(215px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .so-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .so-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .so-kpi-card.accent::after {
    background: var(--kp-lime);
  }

  .so-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .so-kpi-val {
    font-size: 1.28rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .so-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
  }

  /* Card & Toolbar */
  .card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.35rem 1.45rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
  }

  .card-title {
    color: var(--kp-forest-900);
    font-weight: 800;
  }

  .so-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
  }

  .so-search-input,
  .so-status-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .so-search-input {
    min-width: 245px;
  }

  .so-search-input:focus,
  .so-status-select:focus {
    outline: none;
    background: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 0 0 3px rgba(22, 43, 30, 0.1);
  }

  /* Tabel Anti-Potong */
  .table-wrap {
    border: 1px solid var(--kp-border);
    border-radius: 12px;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
  }

  .table-wrap thead {
    background: #f7faf8;
  }

  .table-wrap th {
    color: var(--kp-forest-800);
    font-weight: 800;
    font-size: 0.72rem;
    letter-spacing: 0.05em;
    white-space: nowrap;
    padding: 0.85rem 1rem;
  }

  .table-wrap td {
    padding: 0.9rem 1rem;
    vertical-align: top;
    line-height: 1.48;
  }

  .offer-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.2rem 0.62rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.72rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
  }

  .batch-tag {
    display: inline-flex;
    align-items: center;
    padding: 0.15rem 0.5rem;
    border-radius: 6px;
    background: #eef5f0;
    border: 1px solid #d1e0d5;
    color: var(--kp-forest-900);
    font-size: 0.71rem;
    font-weight: 700;
    white-space: nowrap;
  }

  .col-nowrap {
    white-space: nowrap;
  }

  .col-entity {
    min-width: 215px;
  }

  .col-product {
    min-width: 215px;
    max-width: 300px;
  }

  .col-vol {
    min-width: 175px;
    white-space: nowrap;
  }

  .offer-notes {
    display: block;
    font-size: 0.8rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
    line-height: 1.45;
  }

  /* Mini Progress Stok Tersedia */
  .vol-track {
    width: 100%;
    height: 6px;
    background: #e5ece7;
    border-radius: 999px;
    overflow: hidden;
    margin: 0.35rem 0 0.25rem;
  }

  .vol-fill {
    height: 100%;
    background: linear-gradient(90deg, var(--kp-forest-800) 0%, #5da128 100%);
    border-radius: 999px;
  }

  /* Box Info Modal */
  .modal-summary-box {
    background: #f2f8f4;
    border: 1px solid #cde2d3;
    border-radius: 12px;
    padding: 0.85rem 1rem;
    margin-bottom: 1rem;
    font-size: 0.83rem;
    line-height: 1.55;
    color: var(--kp-forest-900);
  }

  /* Pagination Bar (1, 2, 3, dst.) */
  .kp-pagination-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.85rem;
    flex-wrap: wrap;
    padding: 0.78rem 1rem;
    background: #f8faf8;
    border-top: 1px solid var(--kp-border);
  }

  .kp-pagination-info {
    font-size: 0.79rem;
    color: var(--kp-text-muted);
    font-weight: 500;
  }

  .kp-pagination-info strong {
    color: var(--kp-forest-900);
  }

  .kp-pagination-controls {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    flex-wrap: wrap;
  }

  .kp-page-btn {
    min-width: 33px;
    height: 33px;
    padding: 0 0.65rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.79rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.16s ease;
  }

  .kp-page-btn:hover:not(:disabled) {
    border-color: var(--kp-forest-800);
    background: #ecf4ee;
    color: var(--kp-forest-900);
  }

  .kp-page-btn.active {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 3px 8px rgba(15, 29, 20, 0.18);
  }

  .kp-page-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
  }

  @media (max-width: 640px) {
    .so-toolbar-right,
    .so-search-input,
    .so-status-select {
      width: 100%;
    }
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="so-kpi-grid">
  <div class="so-kpi-card">
    <div class="so-kpi-label">Total Pengajuan Suplai</div>
    <div class="so-kpi-val"><?= number_format($totalOffers, 0, ',', '.') ?> Penawaran</div>
    <div class="so-kpi-sub">Supply-Push masuk dari Koperasi Primer</div>
  </div>
  <div class="so-kpi-card accent">
    <div class="so-kpi-label">Menunggu Moderasi</div>
    <div class="so-kpi-val"><?= number_format($submittedOffers, 0, ',', '.') ?> Pengajuan</div>
    <div class="so-kpi-sub">Status SUBMITTED perlu verifikasi</div>
  </div>
  <div class="so-kpi-card">
    <div class="so-kpi-label">Kapasitas Siap Dipasangkan</div>
    <div class="so-kpi-val"><?= number_format($activeSupplyOffers, 0, ',', '.') ?> Penawaran</div>
    <div class="so-kpi-sub">Memiliki sisa volume siap kirim ke Buyer</div>
  </div>
  <div class="so-kpi-card accent">
    <div class="so-kpi-label">Terserap Penuh ke Tiket</div>
    <div class="so-kpi-val"><?= number_format($fullyAssignedOffers, 0, ',', '.') ?> Penawaran</div>
    <div class="so-kpi-sub">Status FULLY_ASSIGNED (100% teralokasi)</div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Pengajuan Kapasitas Suplai Mandiri (Supply-Push Koperasi Primer)</h2>
      <p class="card-subtitle">Verifikasi stok panen mandiri Koperasi Primer dan pasangkan dengan Demand Ticket Buyer yang terbuka</p>
    </div>
    <div class="so-toolbar-right">
      <input type="text" id="soSearchInput" class="so-search-input" placeholder="Cari kode offer, batch, Koperasi Primer, atau komoditas...">
      <select id="soStatusFilter" class="so-status-select">
        <option value="">Semua Status</option>
        <option value="SUBMITTED">SUBMITTED</option>
        <option value="VERIFIED_OPEN">VERIFIED_OPEN</option>
        <option value="PARTIALLY_ASSIGNED">PARTIALLY_ASSIGNED</option>
        <option value="FULLY_ASSIGNED">FULLY_ASSIGNED</option>
        <option value="CANCELLED">CANCELLED</option>
      </select>
      <span class="badge badge-neutral">Total: <?= $totalOffers ?> Pengajuan</span>
    </div>
  </div>
  <div class="table-wrap">
    <table id="supplyOffersTable">
      <thead>
        <tr>
          <th>Kode &amp; Koperasi Primer</th>
          <th>Komoditas / Produk</th>
          <th>Tersedia / Diajukan</th>
          <th>Harga Harapan Primer</th>
          <th>Tanggal Siap Panen/Kirim</th>
          <th>Status</th>
          <th>Aksi Sekunder</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($offers)): ?>
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada pengajuan suplai mandiri dari Koperasi Primer.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($offers as $of): ?>
            <?php
              $offeredQty = (float) $of['offered_qty'];
              $remainingQty = (float) $of['remaining_qty'];
              $pctRemaining = $offeredQty > 0 ? min(100, max(0, round(($remainingQty / $offeredQty) * 100, 1))) : 0;
              $canMatch = in_array($of['status'], ['VERIFIED_OPEN', 'PARTIALLY_ASSIGNED'], true) && $remainingQty > 0;

              $statusBadge = 'badge-info';
              if ($of['status'] === 'SUBMITTED') {
                  $statusBadge = 'badge-warning';
              } elseif ($of['status'] === 'FULLY_ASSIGNED') {
                  $statusBadge = 'badge-success';
              } elseif ($of['status'] === 'CANCELLED') {
                  $statusBadge = 'badge-danger';
              }

              $searchBlob = strtolower(
                  ($of['offer_code'] ?? '') . ' ' .
                  ($of['batch_code'] ?? '') . ' ' .
                  ($of['primer_name'] ?? '') . ' ' .
                  ($of['coop_code'] ?? '') . ' ' .
                  ($of['product_name'] ?? '') . ' ' .
                  ($of['grade_label'] ?? '')
              );
            ?>
            <tr data-search="<?= e($searchBlob) ?>" data-status="<?= e($of['status']) ?>">
              <td class="col-entity">
                <div style="display: flex; align-items: center; gap: 0.4rem; flex-wrap: nowrap; margin-bottom: 0.32rem;">
                  <span class="offer-code-pill"><?= e($of['offer_code']) ?></span>
                  <span class="batch-tag">Batch: <?= e($of['batch_code']) ?></span>
                </div>
                <strong style="color: var(--kp-forest-900);"><?= e($of['primer_name']) ?></strong><br>
                <small style="color: var(--kp-text-muted);"><?= e($of['coop_code']) ?></small>
              </td>
              <td class="col-product">
                <strong style="color: var(--kp-forest-900);"><?= e($of['product_name']) ?></strong>
                <span class="badge badge-neutral" style="margin-left: 0.25rem;">Grade: <?= e($of['grade_label']) ?></span>
                <span class="offer-notes"><?= e($of['notes'] ?? '-') ?></span>
              </td>
              <td class="col-vol">
                <strong style="color: var(--kp-forest-900);"><?= number_format($remainingQty, 0, ',', '.') ?> <?= e($of['unit']) ?></strong>
                <div class="vol-track">
                  <div class="vol-fill" style="width: <?= $pctRemaining ?>%;"></div>
                </div>
                <small style="color: var(--kp-text-muted);">dari <?= number_format($offeredQty, 0, ',', '.') ?> <?= e($of['unit']) ?> (<?= $pctRemaining ?>%)</small>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-800);"><?= formatRupiah($of['asking_unit_price']) ?></strong>
                <small style="color: var(--kp-text-muted);">/ <?= e($of['unit']) ?></small>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-900);"><?= e($of['ready_date']) ?></strong>
              </td>
              <td class="col-nowrap">
                <span class="badge <?= $statusBadge ?>"><?= e($of['status']) ?></span>
              </td>
              <td class="col-nowrap">
                <div style="display: flex; gap: 0.4rem; flex-wrap: nowrap;">
                  <?php if ($canMatch): ?>
                    <button
                      type="button"
                      class="btn btn-primary btn-sm"
                      onclick='openMatchOfferModal(<?= json_encode([
                          "offer_id"      => (int) $of["id"],
                          "offer_code"    => $of["offer_code"],
                          "primer_name"   => $of["primer_name"],
                          "product_id"    => (int) $of["product_id"],
                          "product_name"  => $of["product_name"],
                          "grade_label"   => $of["grade_label"],
                          "remaining_qty" => $remainingQty,
                          "unit"          => $of["unit"],
                      ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                      Pasangkan ke Tiket
                    </button>
                  <?php endif; ?>
                  <?php if ($of['status'] === 'SUBMITTED'): ?>
                    <button
                      type="button"
                      class="btn btn-secondary btn-sm"
                      onclick='openVerifyOfferModal(<?= (int) $of["id"] ?>, <?= json_encode($of["offer_code"]) ?>)'>
                      Moderasi
                    </button>
                  <?php endif; ?>
                  <?php if (!$canMatch && $of['status'] !== 'SUBMITTED'): ?>
                    <span style="font-size: 0.78rem; color: var(--kp-text-muted);">Selesai diproses</span>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="soNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada pengajuan suplai Primer yang cocok dengan filter atau kata kunci pencarian Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="soPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="soPaginationInfo" class="kp-pagination-info"></div>
      <div id="soPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- Modal Moderasi Status Offer -->
<div id="modalVerifyOffer" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="verifyOfferTitle">Moderasi Pengajuan Suplai</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalVerifyOffer" onclick="closeSupplyModal('modalVerifyOffer')">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="verify_offer">
      <input type="hidden" name="offer_id" id="ver_offer_id">

      <div class="form-group">
        <label class="form-label">Keputusan Moderasi</label>
        <select name="new_status" class="form-control" required>
          <option value="VERIFIED_OPEN">VERIFIED_OPEN (Valid &amp; Siap Ditawarkan ke Buyer)</option>
          <option value="CANCELLED">CANCELLED (Tolak / Batalkan Pengajuan Suplai)</option>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label">Catatan Pemeriksaan (Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Sampel mutu dan kesiapan panen Primer telah diverifikasi"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalVerifyOffer" onclick="closeSupplyModal('modalVerifyOffer')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Status</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Pasangkan Suplai Primer ke Demand Ticket -->
<div id="modalMatchOffer" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="matchOfferTitle">Distribusikan Suplai ke Tiket Buyer</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalMatchOffer" onclick="closeSupplyModal('modalMatchOffer')">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="match_offer_to_ticket">
      <input type="hidden" name="offer_id" id="match_offer_id">

      <div class="modal-summary-box" id="matchOfferSummary"></div>

      <div class="form-group">
        <label class="form-label">Pilih Tiket Permintaan Buyer yang Sesuai</label>
        <select name="ticket_id" id="match_ticket_select" class="form-control" required></select>
        <span class="form-hint" id="match_ticket_hint">Hanya menampilkan tiket aktif dengan komoditas yang sama.</span>
      </div>

      <div class="form-group">
        <label class="form-label" id="match_qty_label">Volume Dialokasikan</label>
        <input type="number" name="alloc_qty" id="match_alloc_qty" class="form-control" min="0.01" step="0.01" required>
      </div>

      <div class="form-group">
        <label class="form-label">Alasan Pencocokan Suplai (Wajib Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Alokasi stok kentang siap panen dari Primer untuk memenuhi kontrak Buyer"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalMatchOffer" onclick="closeSupplyModal('modalMatchOffer')">Batal</button>
        <button type="submit" id="matchSubmitBtn" class="btn btn-primary">Alokasikan Sekarang</button>
      </div>
    </form>
  </div>
</div>

<script>
  const OPEN_TICKETS_DATA = <?= json_encode($openTickets, JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

  function openSupplyModal(id) {
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal(id);
    } else {
      document.getElementById(id).classList.add('open');
    }
  }

  function closeSupplyModal(id) {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal(id);
    } else {
      document.getElementById(id).classList.remove('open');
    }
  }

  function openVerifyOfferModal(id, code) {
    document.getElementById('verifyOfferTitle').textContent = 'Moderasi Suplai ' + code;
    document.getElementById('ver_offer_id').value = id;
    openSupplyModal('modalVerifyOffer');
  }

  function openMatchOfferModal(data) {
    document.getElementById('matchOfferTitle').textContent = 'Distribusikan ' + data.offer_code + ' (' + data.product_name + ')';
    document.getElementById('match_offer_id').value = data.offer_id;
    document.getElementById('match_qty_label').textContent =
      'Volume Dialokasikan (' + data.unit + ', Tersedia: ' + Number(data.remaining_qty).toLocaleString('id-ID') + ')';

    document.getElementById('matchOfferSummary').innerHTML =
      'Koperasi Primer: <strong>' + data.primer_name + '</strong><br>' +
      'Komoditas &amp; Grade: <strong>' + data.product_name + ' (' + data.grade_label + ')</strong><br>' +
      'Sisa Kapasitas Suplai: <strong>' + Number(data.remaining_qty).toLocaleString('id-ID') + ' ' + data.unit + '</strong>';

    const select = document.getElementById('match_ticket_select');
    const submitBtn = document.getElementById('matchSubmitBtn');
    const hint = document.getElementById('match_ticket_hint');
    select.innerHTML = '';

    const matching = OPEN_TICKETS_DATA.filter(t => Number(t.product_id) === Number(data.product_id));
    if (matching.length === 0) {
      const opt = document.createElement('option');
      opt.value = '';
      opt.textContent = 'Tidak ada tiket Buyer terbuka untuk komoditas ini';
      select.appendChild(opt);
      submitBtn.disabled = true;
      hint.style.color = 'var(--danger-text)';
      hint.textContent = 'Belum ada Demand Ticket aktif untuk komoditas ini. Kunci kontrak Buyer terlebih dahulu.';
    } else {
      matching.forEach(t => {
        const opt = document.createElement('option');
        opt.value = t.id;
        opt.textContent =
          t.ticket_code + ' — ' + t.buyer_name +
          ' (Sisa: ' + Number(t.remaining_qty).toLocaleString('id-ID') + ' ' + t.unit +
          ', Kirim: ' + t.delivery_date + ')';
        select.appendChild(opt);
      });
      submitBtn.disabled = false;
      hint.style.color = '';
      hint.textContent = 'Hanya menampilkan tiket aktif dengan komoditas yang sama.';
    }

    const qtyInput = document.getElementById('match_alloc_qty');
    qtyInput.max = data.remaining_qty;
    qtyInput.value = data.remaining_qty;

    openSupplyModal('modalMatchOffer');
  }

  document.addEventListener('DOMContentLoaded', function () {
    const table = document.getElementById('supplyOffersTable');
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById('soNoMatchRow');
    const searchInput = document.getElementById('soSearchInput');
    const statusFilter = document.getElementById('soStatusFilter');
    const bar = document.getElementById('soPaginationBar');
    const info = document.getElementById('soPaginationInfo');
    const controls = document.getElementById('soPaginationControls');

    if (allRows.length === 0) return;

    const PER_PAGE = 5;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyOfferFilters() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const st = statusFilter ? statusFilter.value : '';

      filteredRows = allRows.filter(function (row) {
        const matchText = q === '' || (row.getAttribute('data-search') || '').includes(q);
        const matchStatus = st === '' || (row.getAttribute('data-status') || '') === st;
        return matchText && matchStatus;
      });
      renderOffersPage(1);
    }

    function renderOffersPage(page) {
      const total = filteredRows.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      allRows.forEach(function (row) {
        row.style.display = 'none';
      });

      if (total === 0) {
        if (noMatchRow) noMatchRow.style.display = '';
        bar.style.display = 'none';
        return;
      }

      if (noMatchRow) noMatchRow.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredRows.slice(start, end).forEach(function (row) {
        row.style.display = '';
      });

      if (total <= PER_PAGE) {
        bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> pengajuan suplai (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

      controls.innerHTML = '';

      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'kp-page-btn';
      prevBtn.innerHTML = '&lsaquo;';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', function () {
        if (currentPage > 1) renderOffersPage(currentPage - 1);
      });
      controls.appendChild(prevBtn);

      for (let i = 1; i <= totalPages; i++) {
        const numBtn = document.createElement('button');
        numBtn.type = 'button';
        numBtn.className = 'kp-page-btn' + (i === currentPage ? ' active' : '');
        numBtn.textContent = String(i);
        numBtn.addEventListener('click', function () {
          renderOffersPage(i);
        });
        controls.appendChild(numBtn);
      }

      const nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'kp-page-btn';
      nextBtn.innerHTML = '&rsaquo;';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', function () {
        if (currentPage < totalPages) renderOffersPage(currentPage + 1);
      });
      controls.appendChild(nextBtn);
    }

    if (searchInput) searchInput.addEventListener('input', applyOfferFilters);
    if (statusFilter) statusFilter.addEventListener('change', applyOfferFilters);

    renderOffersPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>