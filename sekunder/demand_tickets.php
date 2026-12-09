<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Tiket Permintaan & Moderasi Alokasi';

$authenticatedSekunderCoopId = (int) ($currentUser['cooperative_id'] ?? 0);
$sekunderCoopId = (int) ($currentUser['cooperative_id'] ?? (defined('SEKUNDER_COOP_ID') ? SEKUNDER_COOP_ID : 1));
$penaltyPoints = defined('H2_DEFAULT_PENALTY_POINTS') ? (float) H2_DEFAULT_PENALTY_POINTS : 10.0;

$filterContractId = isset($_GET['contract_id']) ? (int) $_GET['contract_id'] : 0;
$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'approve_allocation') {
            $allocId = (int) ($_POST['allocation_id'] ?? 0);
            $reason = trim($_POST['audit_reason'] ?? '');
            if ($reason === '') {
                throw new RuntimeException('Alasan persetujuan alokasi wajib diisi.');
            }

            $db->beginTransaction();

            if ($authenticatedSekunderCoopId <= 0) {
                throw new RuntimeException('Akun Sekunder tidak memiliki identitas koperasi yang valid.');
            }

            $stmt = $db->prepare("
                SELECT
                    da.*,
                    dt.primer_id AS ticket_primer_id,
                    c.primer_id AS contract_primer_id,
                    c.sekunder_id AS contract_sekunder_id,
                    contract_sekunder.type AS contract_sekunder_type,
                    contract_sekunder.verification_status AS contract_sekunder_verification_status,
                    contract_primer.type AS contract_primer_type,
                    contract_primer.verification_status AS contract_primer_verification_status,
                    contract_primer.parent_sekunder_id AS contract_primer_parent_sekunder_id
                FROM demand_allocations da
                INNER JOIN demand_tickets dt ON dt.id = da.ticket_id
                INNER JOIN contracts c ON c.id = dt.contract_id
                INNER JOIN cooperatives contract_sekunder ON contract_sekunder.id = c.sekunder_id
                LEFT JOIN cooperatives contract_primer ON contract_primer.id = c.primer_id
                WHERE da.id = :id
                  AND c.sekunder_id = :sekunder_id
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([
                ':id' => $allocId,
                ':sekunder_id' => $authenticatedSekunderCoopId,
            ]);
            $alloc = $stmt->fetch();

            if (!$alloc || (int) $alloc['contract_sekunder_id'] !== $authenticatedSekunderCoopId) {
                throw new RuntimeException('Alokasi tidak ditemukan atau bukan milik Sekunder Anda.');
            }
            if (!in_array($alloc['status'], ['LOCKED_BY_PRIMER', 'STANDBY_QUEUE'], true)) {
                throw new RuntimeException('Alokasi tidak ditemukan atau sudah diproses sebelumnya.');
            }
            if (
                (int) $alloc['primer_id'] <= 0
                || (int) $alloc['primer_id'] !== (int) $alloc['ticket_primer_id']
                || (int) $alloc['ticket_primer_id'] !== (int) $alloc['contract_primer_id']
                || ($alloc['contract_sekunder_type'] ?? '') !== 'SEKUNDER'
                || ($alloc['contract_sekunder_verification_status'] ?? '') !== 'VERIFIED'
                || ($alloc['contract_primer_type'] ?? '') !== 'PRIMER'
                || ($alloc['contract_primer_verification_status'] ?? '') !== 'VERIFIED'
                || (int) ($alloc['contract_primer_parent_sekunder_id'] ?? 0) !== (int) $alloc['contract_sekunder_id']
            ) {
                throw new RuntimeException('Primer alokasi tidak valid atau tidak sesuai dengan Sekunder canonical pada kontrak.');
            }

            $upd = $db->prepare("
                UPDATE demand_allocations
                SET status = 'APPROVED_BY_SEKUNDER'
                WHERE id = :id AND status = :previous_status
            ");
            $upd->execute([
                ':id' => $allocId,
                ':previous_status' => $alloc['status'],
            ]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('Status alokasi berubah; persetujuan dibatalkan.');
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $allocId,
                'APPROVE_PRIMER_QUOTA_CLAIM',
                ['status' => $alloc['status']],
                ['status' => 'APPROVED_BY_SEKUNDER', 'committed_qty' => $alloc['committed_qty']],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Klaim kuota ' . $alloc['allocation_lot_code'] . ' disetujui dan siap masuk tahap H-2 Check-In.';
        } elseif ($action === 'manual_assign_quota') {
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $assignQty = round((float) ($_POST['assign_qty'] ?? 0), 2);
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($assignQty <= 0) {
                throw new RuntimeException('Jumlah kuota penugasan harus lebih dari 0.');
            }
            if ($batchId <= 0) {
                throw new RuntimeException('Pilih batch stok Primer untuk alokasi manual.');
            }
            if ($reason === '') {
                throw new RuntimeException('Alasan penugasan manual wajib diisi untuk jejak audit.');
            }

            $db->beginTransaction();

            if ($authenticatedSekunderCoopId <= 0) {
                throw new RuntimeException('Akun Sekunder tidak memiliki identitas koperasi yang valid.');
            }

            $tStmt = $db->prepare("
                SELECT
                    dt.*,
                    c.primer_id AS contract_primer_id,
                    c.sekunder_id AS contract_sekunder_id,
                    contract_sekunder.type AS contract_sekunder_type,
                    contract_sekunder.verification_status AS contract_sekunder_verification_status,
                    contract_primer.type AS contract_primer_type,
                    contract_primer.verification_status AS contract_primer_verification_status,
                    contract_primer.parent_sekunder_id AS contract_primer_parent_sekunder_id,
                    contract_primer.name AS contract_primer_name
                FROM demand_tickets dt
                INNER JOIN contracts c ON c.id = dt.contract_id
                INNER JOIN cooperatives contract_sekunder ON contract_sekunder.id = c.sekunder_id
                LEFT JOIN cooperatives contract_primer ON contract_primer.id = c.primer_id
                WHERE dt.id = :id
                  AND c.sekunder_id = :sekunder_id
                FOR UPDATE
            ");
            $tStmt->execute([
                ':id' => $ticketId,
                ':sekunder_id' => $authenticatedSekunderCoopId,
            ]);
            $ticket = $tStmt->fetch();

            if (!$ticket) {
                throw new RuntimeException('Tiket permintaan tidak ditemukan atau bukan milik Sekunder Anda.');
            }
            if ((int) $ticket['contract_sekunder_id'] !== $authenticatedSekunderCoopId) {
                throw new RuntimeException('Sekunder kontrak tidak sesuai dengan akun Anda.');
            }
            if (
                ($ticket['contract_sekunder_type'] ?? '') !== 'SEKUNDER'
                || ($ticket['contract_sekunder_verification_status'] ?? '') !== 'VERIFIED'
            ) {
                throw new RuntimeException('Koperasi Sekunder pada kontrak tidak valid atau belum terverifikasi.');
            }
            $primerId = (int) $ticket['primer_id'];
            if (
                $primerId <= 0
                || $primerId !== (int) $ticket['contract_primer_id']
                || ($ticket['contract_primer_type'] ?? '') !== 'PRIMER'
                || ($ticket['contract_primer_verification_status'] ?? '') !== 'VERIFIED'
                || (int) ($ticket['contract_primer_parent_sekunder_id'] ?? 0) !== (int) $ticket['contract_sekunder_id']
            ) {
                throw new RuntimeException('Primer tiket tidak valid atau tidak sesuai dengan Sekunder canonical pada kontrak.');
            }
            if (in_array($ticket['status'], ['QC_COMPLETED', 'SETTLED', 'CANCELLED'], true)) {
                throw new RuntimeException('Tiket sudah selesai atau dibatalkan.');
            }
            if ($assignQty > (float) $ticket['remaining_qty']) {
                throw new RuntimeException('Jumlah alokasi melebihi sisa kuota tiket (' . $ticket['remaining_qty'] . ').');
            }

            $batchStmt = $db->prepare("
                SELECT pib.*
                FROM primer_inventory_batches pib
                INNER JOIN demand_tickets dt ON dt.id = :tid
                INNER JOIN contracts c ON dt.contract_id = c.id
                WHERE pib.id = :bid
                  AND pib.primer_id = :pid
                  AND dt.primer_id = c.primer_id
                  AND pib.primer_id = c.primer_id
                  AND pib.product_id = c.product_id
                  AND pib.status = 'AVAILABLE'
                  AND pib.available_qty >= :qty
                  AND pib.grade_label = c.selected_grade
                LIMIT 1
                FOR UPDATE
            ");
            $batchStmt->execute([
                ':tid' => $ticketId,
                ':bid' => $batchId,
                ':pid' => $primerId,
                ':qty' => $assignQty,
            ]);
            if (!$batchStmt->fetch()) {
                throw new RuntimeException('Batch tidak tersedia, tidak sesuai produk/Grade, atau stok tidak mencukupi.');
            }

            $updBatch = $db->prepare("
                UPDATE primer_inventory_batches
                SET available_qty = available_qty - :q1,
                    reserved_qty = reserved_qty + :q2
                WHERE id = :bid
                  AND primer_id = :pid
                  AND status = 'AVAILABLE'
                  AND available_qty >= :required_qty
            ");
            $updBatch->execute([
                ':q1' => $assignQty,
                ':q2' => $assignQty,
                ':bid' => $batchId,
                ':pid' => $primerId,
                ':required_qty' => $assignQty,
            ]);
            if ($updBatch->rowCount() !== 1) {
                throw new RuntimeException('Stok batch berubah atau tidak lagi mencukupi; alokasi dibatalkan.');
            }

            $lotCode = 'LOT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insAlloc = $db->prepare("
                INSERT INTO demand_allocations (
                    allocation_lot_code, ticket_id, primer_id, batch_id, committed_qty, h2_checkin_status, status
                ) VALUES (
                    :lot, :tid, :pid, :bid, :qty, 'PENDING', 'APPROVED_BY_SEKUNDER'
                )
            ");
            $insAlloc->execute([
                ':lot' => $lotCode,
                ':tid' => $ticketId,
                ':pid' => $primerId,
                ':bid' => $batchId,
                ':qty' => $assignQty,
            ]);
            $newAllocId = (int) $db->lastInsertId();

            $newRemaining = round((float) $ticket['remaining_qty'] - $assignQty, 2);
            $newTicketStatus = ($newRemaining <= 0) ? 'FULLY_ALLOCATED' : 'PARTIALLY_ALLOCATED';

            $updTicket = $db->prepare("
                UPDATE demand_tickets
                SET remaining_qty = :rem,
                    status = :st
                WHERE id = :id
            ");
            $updTicket->execute([
                ':rem' => $newRemaining,
                ':st'  => $newTicketStatus,
                ':id'  => $ticketId,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $newAllocId,
                'MANUAL_ASSIGN_TICKET_QUOTA',
                ['ticket_remaining_qty' => $ticket['remaining_qty']],
                [
                    'allocation_lot_code'  => $lotCode,
                    'primer_name'          => $ticket['contract_primer_name'],
                    'committed_qty'        => $assignQty,
                    'ticket_remaining_qty' => $newRemaining,
                ],
                $reason
            );
            $db->commit();
            $flashSuccess = 'Kuota sebesar ' . number_format($assignQty, 2, ',', '.') . ' berhasil dialokasikan ke ' . $ticket['contract_primer_name'] . '.';
        } elseif ($action === 'revoke_allocation') {
            $allocId = (int) ($_POST['allocation_id'] ?? 0);
            $applyPenalty = isset($_POST['apply_penalty']) && $_POST['apply_penalty'] === '1';
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($reason === '') {
                throw new RuntimeException('Alasan pembatalan/pengalihan kuota wajib diisi.');
            }

            $db->beginTransaction();

            if ($authenticatedSekunderCoopId <= 0) {
                throw new RuntimeException('Akun Sekunder tidak memiliki identitas koperasi yang valid.');
            }

            $aStmt = $db->prepare("
                SELECT
                    da.*,
                    dt.primer_id AS ticket_primer_id,
                    dt.remaining_qty AS ticket_remaining_qty,
                    dt.total_qty AS ticket_total_qty,
                    c.primer_id AS contract_primer_id,
                    c.sekunder_id AS contract_sekunder_id,
                    contract_sekunder.type AS contract_sekunder_type,
                    contract_sekunder.verification_status AS contract_sekunder_verification_status,
                    contract_primer.type AS contract_primer_type,
                    contract_primer.verification_status AS contract_primer_verification_status,
                    contract_primer.parent_sekunder_id AS contract_primer_parent_sekunder_id
                FROM demand_allocations da
                INNER JOIN demand_tickets dt ON dt.id = da.ticket_id
                INNER JOIN contracts c ON c.id = dt.contract_id
                INNER JOIN cooperatives contract_sekunder ON contract_sekunder.id = c.sekunder_id
                LEFT JOIN cooperatives contract_primer ON contract_primer.id = c.primer_id
                WHERE da.id = :id
                  AND c.sekunder_id = :sekunder_id
                FOR UPDATE
            ");
            $aStmt->execute([
                ':id' => $allocId,
                ':sekunder_id' => $authenticatedSekunderCoopId,
            ]);
            $alloc = $aStmt->fetch();

            if (!$alloc || in_array($alloc['status'], ['DELIVERED', 'VETOED', 'REASSIGNED', 'DEFAULTED'], true)) {
                throw new RuntimeException('Alokasi tidak ditemukan, bukan milik Sekunder Anda, sudah terkirim, atau sudah dibatalkan.');
            }
            if (
                (int) $alloc['contract_sekunder_id'] !== $authenticatedSekunderCoopId
                || ($alloc['contract_sekunder_type'] ?? '') !== 'SEKUNDER'
                || ($alloc['contract_sekunder_verification_status'] ?? '') !== 'VERIFIED'
                || (int) $alloc['primer_id'] <= 0
                || (int) $alloc['primer_id'] !== (int) $alloc['ticket_primer_id']
                || (int) $alloc['ticket_primer_id'] !== (int) $alloc['contract_primer_id']
                || ($alloc['contract_primer_type'] ?? '') !== 'PRIMER'
                || ($alloc['contract_primer_verification_status'] ?? '') !== 'VERIFIED'
                || (int) ($alloc['contract_primer_parent_sekunder_id'] ?? 0) !== (int) $alloc['contract_sekunder_id']
            ) {
                throw new RuntimeException('Alokasi tidak sesuai dengan relasi Primer canonical pada tiket dan kontrak.');
            }

            $newAllocStatus = $applyPenalty ? 'DEFAULTED' : 'VETOED';
            $h2Status = $applyPenalty ? 'DEFAULTED' : $alloc['h2_checkin_status'];

            $updAlloc = $db->prepare("
                UPDATE demand_allocations
                SET status = :st,
                    h2_checkin_status = :h2st
                WHERE id = :id AND status = :previous_status
            ");
            $updAlloc->execute([
                ':st'   => $newAllocStatus,
                ':h2st' => $h2Status,
                ':id'   => $allocId,
                ':previous_status' => $alloc['status'],
            ]);
            if ($updAlloc->rowCount() !== 1) {
                throw new RuntimeException('Status alokasi berubah; pembatalan dibatalkan.');
            }

            // Jika terkait batch stok, kembalikan reserved_qty ke available_qty
            if (!empty($alloc['batch_id']) && $alloc['status'] !== 'DISPATCHED') {
                $qty = (float) $alloc['committed_qty'];
                if ($qty <= 0) {
                    throw new RuntimeException('Kuantitas alokasi tidak valid untuk pengembalian stok.');
                }

                $batchStmt = $db->prepare("
                    SELECT id, primer_id, available_qty, reserved_qty
                    FROM primer_inventory_batches
                    WHERE id = :bid
                    FOR UPDATE
                ");
                $batchStmt->execute([':bid' => (int) $alloc['batch_id']]);
                $batch = $batchStmt->fetch();
                if (
                    !$batch
                    || (int) $batch['primer_id'] !== (int) $alloc['primer_id']
                    || (float) $batch['reserved_qty'] < $qty
                ) {
                    throw new RuntimeException('Batch bukan milik Primer allocation atau reserved_qty tidak mencukupi.');
                }

                $availableAfterReturn = (float) $batch['available_qty'] + $qty;
                $updBatch = $db->prepare("
                    UPDATE primer_inventory_batches
                    SET available_qty = available_qty + :q1,
                        reserved_qty = reserved_qty - :q2,
                        status = CASE
                            WHEN status = 'EXPIRED'
                                OR (expiry_date IS NOT NULL AND expiry_date < CURDATE())
                                THEN 'EXPIRED'
                            WHEN :available_after_qty > 0
                                THEN 'AVAILABLE'
                            ELSE status
                        END
                    WHERE id = :bid
                      AND primer_id = :pid
                      AND reserved_qty >= :required_qty
                ");
                $updBatch->execute([
                    ':q1'  => $qty,
                    ':q2'  => $qty,
                    ':bid' => (int) $alloc['batch_id'],
                    ':pid' => (int) $alloc['primer_id'],
                    ':required_qty' => $qty,
                    ':available_after_qty' => $availableAfterReturn,
                ]);
                if ($updBatch->rowCount() !== 1) {
                    throw new RuntimeException('Reservasi batch berubah; pengembalian stok dibatalkan.');
                }
            }

            $restoredRemaining = round((float) $alloc['ticket_remaining_qty'] + (float) $alloc['committed_qty'], 2);
            $restoredTicketStatus = ($restoredRemaining >= (float) $alloc['ticket_total_qty']) ? 'OPEN' : 'PARTIALLY_ALLOCATED';

            $updTicket = $db->prepare("
                UPDATE demand_tickets
                SET remaining_qty = :rem,
                    status = :st
                WHERE id = :id
            ");
            $updTicket->execute([
                ':rem' => $restoredRemaining,
                ':st'  => $restoredTicketStatus,
                ':id'  => (int) $alloc['ticket_id'],
            ]);

            if ($applyPenalty) {
                $penStmt = $db->prepare("
                    UPDATE cooperatives
                    SET reliability_score = GREATEST(0, reliability_score - :pts)
                    WHERE id = :pid
                ");
                $penStmt->execute([
                    ':pts' => $penaltyPoints,
                    ':pid' => (int) $alloc['primer_id'],
                ]);
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $allocId,
                'REVOKE_AND_RETURN_TICKET_QUOTA',
                ['status' => $alloc['status'], 'committed_qty' => $alloc['committed_qty']],
                [
                    'status'          => $newAllocStatus,
                    'penalty_applied' => $applyPenalty,
                    'restored_qty'    => $alloc['committed_qty'],
                ],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Kuota alokasi ' . $alloc['allocation_lot_code'] . ' ditarik kembali ke tiket utama dan siap dialihkan.';
        } elseif ($action === 'post_discussion') {
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $message = trim($_POST['message'] ?? '');
            if ($message === '') {
                throw new RuntimeException('Pesan tanggapan tidak boleh kosong.');
            }

            $insMsg = $db->prepare("
                INSERT INTO ticket_discussions (ticket_id, sender_user_id, sender_coop_id, message)
                VALUES (:tid, :uid, :cid, :msg)
            ");
            $insMsg->execute([
                ':tid' => $ticketId,
                ':uid' => (int) $currentUser['id'],
                ':cid' => $sekunderCoopId,
                ':msg' => $message,
            ]);
            $flashSuccess = 'Tanggapan moderator Sekunder berhasil dikirim ke forum tiket.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$availableBatches = $db->query("
    SELECT pib.id, pib.primer_id, pib.product_id, pib.batch_code,
           pib.grade_label, pib.available_qty,
           c.coop_code, c.name AS primer_name,
           pc.name AS product_name, pc.unit
    FROM primer_inventory_batches pib
    INNER JOIN cooperatives c ON c.id = pib.primer_id
    INNER JOIN products_catalog pc ON pc.id = pib.product_id
    WHERE pib.status = 'AVAILABLE'
      AND pib.available_qty > 0
    ORDER BY c.name ASC, pib.production_date ASC
")->fetchAll();

$sqlTickets = "
    SELECT
        dt.*,
        c.contract_number,
        c.contract_type,
        c.primer_id AS contract_primer_id,
        c.product_id AS contract_product_id,
        c.selected_grade,
        c.status AS contract_status,
        contract_primer.name AS contract_primer_name,
        b.company_name AS buyer_name,
        b.masked_code AS buyer_masked_code,
        p.name AS product_name,
        p.unit
    FROM demand_tickets dt
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN cooperatives contract_primer ON contract_primer.id = c.primer_id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
";
$params = [':sekunder_id' => $authenticatedSekunderCoopId];
$sqlTickets .= " WHERE c.sekunder_id = :sekunder_id ";
if ($filterContractId > 0) {
    $sqlTickets .= " AND dt.contract_id = :cid ";
    $params[':cid'] = $filterContractId;
}
$sqlTickets .= " ORDER BY FIELD(dt.status, 'OPEN', 'PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER', 'IN_DELIVERY', 'QC_COMPLETED', 'SETTLED', 'CANCELLED'), dt.delivery_date ASC";

$stmtTickets = $db->prepare($sqlTickets);
$stmtTickets->execute($params);
$tickets = $stmtTickets->fetchAll();

$allocsByTicket = [];
$discByTicket = [];

if (!empty($tickets)) {
    $ticketIds = array_map(static fn($r) => (int) $r['id'], $tickets);
    $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));

    $aQuery = $db->prepare("
        SELECT
            da.*,
            coop.coop_code,
            coop.name AS primer_name,
            coop.reliability_score
        FROM demand_allocations da
        INNER JOIN cooperatives coop ON da.primer_id = coop.id
        WHERE da.ticket_id IN ($placeholders)
        ORDER BY da.created_at ASC
    ");
    $aQuery->execute($ticketIds);
    foreach ($aQuery->fetchAll() as $aRow) {
        $allocsByTicket[(int) $aRow['ticket_id']][] = $aRow;
    }

    $dQuery = $db->prepare("
        SELECT
            td.*,
            u.full_name,
            u.role AS sender_role,
            coop.name AS coop_name
        FROM ticket_discussions td
        INNER JOIN users u ON td.sender_user_id = u.id
        INNER JOIN cooperatives coop ON td.sender_coop_id = coop.id
        WHERE td.ticket_id IN ($placeholders)
          AND td.is_retracted = 0
        ORDER BY td.created_at ASC
    ");
    $dQuery->execute($ticketIds);
    foreach ($dQuery->fetchAll() as $dRow) {
        $discByTicket[(int) $dRow['ticket_id']][] = $dRow;
    }
}

// Ringkasan KPI Operasional Tiket & Moderasi Alokasi
$totalTickets = count($tickets);
$openQuotaTickets = 0;
$totalAllocationsCount = 0;
$pendingModerationsCount = 0;

foreach ($tickets as $tItem) {
    $tidItem = (int) $tItem['id'];
    $remItem = (float) $tItem['remaining_qty'];
    if ($remItem > 0 && !in_array($tItem['status'], ['QC_COMPLETED', 'SETTLED', 'CANCELLED'], true)) {
        $openQuotaTickets++;
    }
    foreach ($allocsByTicket[$tidItem] ?? [] as $alItem) {
        $totalAllocationsCount++;
        if (in_array($alItem['status'], ['LOCKED_BY_PRIMER', 'STANDBY_QUEUE'], true)) {
            $pendingModerationsCount++;
        }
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

  .btn-danger {
    border-radius: 10px;
    font-weight: 700;
    white-space: nowrap;
  }

  .badge {
    white-space: nowrap;
    flex-shrink: 0;
  }

  /* KPI Strip */
  .dt-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(215px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .dt-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .dt-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .dt-kpi-card.accent::after {
    background: var(--kp-lime);
  }

  .dt-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .dt-kpi-val {
    font-size: 1.28rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .dt-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
  }

  /* Filter Banner & Toolbar */
  .kp-filter-banner {
    background: #f2f8f4;
    border: 1px solid #cde2d3;
    border-left: 4px solid var(--kp-forest-800);
    color: var(--kp-forest-900);
    border-radius: 12px;
    padding: 0.85rem 1.15rem;
    margin-bottom: 1.25rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.85rem;
    flex-wrap: wrap;
    font-size: 0.85rem;
  }

  .dt-toolbar-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.15rem 1.35rem;
    margin-bottom: 1.25rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 1rem;
    flex-wrap: wrap;
  }

  .dt-toolbar-controls {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
  }

  .dt-search-input,
  .dt-status-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .dt-search-input {
    min-width: 245px;
  }

  .dt-search-input:focus,
  .dt-status-select:focus {
    outline: none;
    background: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 0 0 3px rgba(22, 43, 30, 0.1);
  }

  /* Kartu Tiket Permintaan */
  .ticket-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-top: 4px solid var(--kp-forest-800);
    border-radius: 16px;
    padding: 1.35rem 1.45rem;
    margin-bottom: 1.35rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
  }

  .ticket-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1rem;
    flex-wrap: wrap;
    padding-bottom: 0.95rem;
    border-bottom: 1px solid var(--kp-border);
  }

  .ticket-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.24rem 0.7rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.75rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
  }

  .ticket-title-main {
    font-size: 0.96rem;
    font-weight: 700;
    color: var(--kp-forest-900);
    line-height: 1.45;
  }

  .ticket-stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 0.8rem;
    margin: 1rem 0 1.1rem;
  }

  .ticket-stat-item {
    padding: 0.78rem 0.95rem;
    background: var(--kp-subtle);
    border: 1px solid var(--kp-border);
    border-radius: 12px;
    font-size: 0.84rem;
    line-height: 1.45;
  }

  .ticket-stat-label {
    color: var(--kp-text-muted);
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    display: block;
    margin-bottom: 0.22rem;
  }

  .section-subhead {
    font-size: 0.83rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    margin-bottom: 0.55rem;
    display: flex;
    align-items: center;
    gap: 0.45rem;
  }

  /* Tabel Alokasi Primer Anti-Potong */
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
    padding: 0.78rem 0.95rem;
  }

  .table-wrap td {
    padding: 0.82rem 0.95rem;
    vertical-align: middle;
    line-height: 1.45;
  }

  .lot-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.18rem 0.56rem;
    border-radius: 8px;
    background: #eef5f0;
    border: 1px solid #d1e0d5;
    color: var(--kp-forest-900);
    font-size: 0.75rem;
    font-weight: 800;
    white-space: nowrap;
  }

  .col-nowrap {
    white-space: nowrap;
  }

  .col-primer {
    min-width: 195px;
  }

  /* Forum Klarifikasi Teknis */
  .disc-box {
    margin-top: 1.1rem;
    padding: 0.95rem 1.05rem;
    background: #f7faf8;
    border: 1px solid var(--kp-border);
    border-radius: 12px;
  }

  .disc-item {
    padding: 0.55rem 0;
    border-bottom: 1px dashed #d6e4da;
    font-size: 0.83rem;
    line-height: 1.5;
  }

  .disc-item:last-of-type {
    border-bottom: none;
  }

  .disc-form {
    display: flex;
    gap: 0.55rem;
    margin-top: 0.65rem;
    align-items: center;
  }

  .disc-form .form-control {
    background: #ffffff;
    border-color: var(--kp-border-strong);
    border-radius: 10px;
    font-size: 0.83rem;
  }

  /* Pagination Bar (1, 2, 3, dst.) */
  .kp-pagination-wrap {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 0.82rem 1.1rem;
    margin-top: 0.5rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.85rem;
    flex-wrap: wrap;
    box-shadow: 0 3px 10px rgba(15, 29, 20, 0.03);
  }

  .kp-pagination-info {
    font-size: 0.8rem;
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
    min-width: 34px;
    height: 34px;
    padding: 0 0.68rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.8rem;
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
    .dt-toolbar-controls,
    .dt-search-input,
    .dt-status-select {
      width: 100%;
    }
    .disc-form {
      flex-direction: column;
      align-items: stretch;
    }
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if ($filterContractId > 0): ?>
  <div class="kp-filter-banner">
    <div>
      <strong>Filter Kontrak Aktif:</strong> Menampilkan tiket khusus untuk Kontrak ID <strong>#<?= $filterContractId ?></strong>.
    </div>
    <a href="<?= e(BASE_URL . '/sekunder/demand_tickets.php') ?>" class="btn btn-secondary btn-sm">Tampilkan Semua Tiket</a>
  </div>
<?php endif; ?>

<div class="dt-kpi-grid">
  <div class="dt-kpi-card">
    <div class="dt-kpi-label">Total Demand Tickets</div>
    <div class="dt-kpi-val"><?= number_format($totalTickets, 0, ',', '.') ?> Tiket</div>
    <div class="dt-kpi-sub">Seluruh termin kontrak terbit</div>
  </div>
  <div class="dt-kpi-card accent">
    <div class="dt-kpi-label">Tiket Masih Buka Kuota</div>
    <div class="dt-kpi-val"><?= number_format($openQuotaTickets, 0, ',', '.') ?> Tiket</div>
    <div class="dt-kpi-sub">Masih memiliki sisa kuota alokasi</div>
  </div>
  <div class="dt-kpi-card">
    <div class="dt-kpi-label">Total Lot Alokasi Primer</div>
    <div class="dt-kpi-val"><?= number_format($totalAllocationsCount, 0, ',', '.') ?> Lot</div>
    <div class="dt-kpi-sub">Klaim mandiri &amp; penugasan Sekunder</div>
  </div>
  <div class="dt-kpi-card accent">
    <div class="dt-kpi-label">Menunggu Persetujuan Lot</div>
    <div class="dt-kpi-val"><?= number_format($pendingModerationsCount, 0, ',', '.') ?> Lot</div>
    <div class="dt-kpi-sub">Status LOCKED_BY_PRIMER / STANDBY</div>
  </div>
</div>

<?php if (empty($tickets)): ?>
  <div class="card" style="text-align: center; color: var(--kp-text-muted); padding: 2.25rem;">
    Belum ada Demand Ticket yang diterbitkan. Kunci harga kontrak di menu
    <a href="<?= e(BASE_URL . '/sekunder/rfq_contracts.php') ?>" style="color: var(--kp-forest-800); font-weight: 700;">RFQ &amp; Kontrak Buyer</a> terlebih dahulu.
  </div>
<?php else: ?>
  <div class="dt-toolbar-card">
    <div>
      <h2 class="card-title" style="margin: 0; font-size: 1rem;">Moderasi Alokasi Kuota &amp; Forum Teknis Tiket</h2>
      <p class="card-subtitle" style="margin: 0.2rem 0 0;">Setujui klaim Koperasi Primer, lakukan penugasan manual, atau tarik kuota gagal siap H-2</p>
    </div>
    <div class="dt-toolbar-controls">
      <input type="text" id="dtSearchInput" class="dt-search-input" placeholder="Cari kode tiket, komoditas, Buyer, atau Primer...">
      <select id="dtStatusFilter" class="dt-status-select">
        <option value="">Semua Status Tiket</option>
        <option value="OPEN">OPEN</option>
        <option value="PARTIALLY_ALLOCATED">PARTIALLY_ALLOCATED</option>
        <option value="FULLY_ALLOCATED">FULLY_ALLOCATED</option>
        <option value="APPROVED_BY_SEKUNDER">APPROVED_BY_SEKUNDER</option>
        <option value="IN_DELIVERY">IN_DELIVERY</option>
        <option value="QC_COMPLETED">QC_COMPLETED</option>
        <option value="SETTLED">SETTLED</option>
        <option value="CANCELLED">CANCELLED</option>
      </select>
    </div>
  </div>

  <div id="ticketsContainer">
    <?php foreach ($tickets as $tk): ?>
      <?php
        $tid = (int) $tk['id'];
        $allocs = $allocsByTicket[$tid] ?? [];
        $discs = $discByTicket[$tid] ?? [];
        $remQty = (float) $tk['remaining_qty'];

        $primerNamesJoined = implode(' ', array_map(static fn($a) => ($a['primer_name'] ?? '') . ' ' . ($a['allocation_lot_code'] ?? ''), $allocs));
        $searchBlob = strtolower(
            ($tk['ticket_code'] ?? '') . ' ' .
            ($tk['contract_number'] ?? '') . ' ' .
            ($tk['product_name'] ?? '') . ' ' .
            ($tk['buyer_name'] ?? '') . ' ' .
            ($tk['buyer_masked_code'] ?? '') . ' ' .
            $primerNamesJoined
        );
      ?>
      <div class="ticket-card" data-ticket-card="true" data-search="<?= e($searchBlob) ?>" data-status="<?= e($tk['status']) ?>">
        <div class="ticket-head">
          <div>
            <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.45rem;">
              <span class="ticket-code-pill"><?= e($tk['ticket_code']) ?></span>
              <span class="badge badge-info"><?= e($tk['status']) ?></span>
              <span class="badge badge-neutral">Termin #<?= (int) $tk['termin_number'] ?></span>
              <span class="badge <?= $tk['contract_status'] === 'WAITING_DP' ? 'badge-warning' : 'badge-success' ?>">
                Kontrak: <?= e($tk['contract_status']) ?>
              </span>
            </div>
            <div class="ticket-title-main">
              <?= e($tk['product_name']) ?> (Grade: <?= e($tk['selected_grade']) ?>) &mdash; Buyer: <?= e($tk['buyer_name']) ?> (<?= e($tk['buyer_masked_code']) ?>)
            </div>
          </div>
          <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
            <?php if ($remQty > 0 && !in_array($tk['status'], ['QC_COMPLETED', 'SETTLED', 'CANCELLED'], true)): ?>
              <button
                type="button"
                class="btn btn-primary btn-sm"
                onclick='openManualAssignModal(<?= json_encode([
                    "ticket_id"   => $tid,
                    "ticket_code" => $tk["ticket_code"],
                    "primer_id"   => (int) $tk["contract_primer_id"],
                    "primer_name" => $tk["contract_primer_name"],
                    "product_id"  => (int) $tk["contract_product_id"],
                    "grade"       => $tk["selected_grade"],
                    "rem_qty"     => $remQty,
                    "unit"        => $tk["unit"],
                ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                + Alokasi Manual ke Primer
              </button>
            <?php endif; ?>
          </div>
        </div>

        <div class="ticket-stats">
          <div class="ticket-stat-item">
            <span class="ticket-stat-label">Tanggal Pengiriman</span>
            <strong style="color: var(--kp-forest-900);"><?= e($tk['delivery_date']) ?></strong>
          </div>
          <div class="ticket-stat-item">
            <span class="ticket-stat-label">Total Target / Sisa Kuota</span>
            <strong style="color: var(--kp-forest-900);"><?= number_format((float) $tk['total_qty'], 0, ',', '.') ?> <?= e($tk['unit']) ?></strong>
            <span style="color: var(--kp-text-sub);">
              (Sisa: <strong style="color: var(--kp-forest-800);"><?= number_format($remQty, 0, ',', '.') ?> <?= e($tk['unit']) ?></strong>)
            </span>
          </div>
          <div class="ticket-stat-item">
            <span class="ticket-stat-label">Harga Bersih Primer</span>
            <strong style="color: var(--kp-forest-800);"><?= formatRupiah($tk['primer_unit_price']) ?> / <?= e($tk['unit']) ?></strong>
          </div>
          <div class="ticket-stat-item">
            <span class="ticket-stat-label">Jalur Logistik</span>
            <strong style="color: var(--kp-forest-900);"><?= e($tk['delivery_mode']) ?></strong>
          </div>
        </div>

        <div class="section-subhead">
          <span>Daftar Alokasi Koperasi Primer</span>
          <span class="badge badge-neutral"><?= count($allocs) ?> Lot</span>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Kode Lot</th>
                <th>Koperasi Primer</th>
                <th>Kuota</th>
                <th>Sumber</th>
                <th>H-2 Check-In</th>
                <th>Status</th>
                <th>Moderasi</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($allocs)): ?>
                <tr>
                  <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.25rem;">
                    Belum ada Primer yang mengklaim atau ditugaskan pada tiket ini.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($allocs as $al): ?>
                  <?php
                    $sourceLabel = !empty($al['supply_offer_id'])
                        ? 'Supply-Push #' . (int) $al['supply_offer_id']
                        : (!empty($al['batch_id']) ? 'Klaim Batch #' . (int) $al['batch_id'] : 'Alokasi Langsung');
                  ?>
                  <tr>
                    <td class="col-nowrap"><span class="lot-code-pill"><?= e($al['allocation_lot_code']) ?></span></td>
                    <td class="col-primer">
                      <strong style="color: var(--kp-forest-900);"><?= e($al['primer_name']) ?></strong><br>
                      <small style="color: var(--kp-text-muted);">Skor Reputasi: <strong><?= number_format((float) $al['reliability_score'], 0) ?>/100</strong></small>
                    </td>
                    <td class="col-nowrap"><strong style="color: var(--kp-forest-900);"><?= number_format((float) $al['committed_qty'], 0, ',', '.') ?> <?= e($tk['unit']) ?></strong></td>
                    <td class="col-nowrap"><small style="color: var(--kp-text-sub);"><?= e($sourceLabel) ?></small></td>
                    <td class="col-nowrap">
                      <?php if ($al['h2_checkin_status'] === 'CONFIRMED'): ?>
                        <span class="badge badge-success">Siap (<?= e($al['h2_checkin_at'] ?? '-') ?>)</span>
                      <?php elseif ($al['h2_checkin_status'] === 'DEFAULTED'): ?>
                        <span class="badge badge-danger">Default H-2</span>
                      <?php else: ?>
                        <span class="badge badge-neutral">Belum Check-In</span>
                      <?php endif; ?>
                    </td>
                    <td class="col-nowrap"><span class="badge badge-info"><?= e($al['status']) ?></span></td>
                    <td class="col-nowrap">
                      <div style="display: flex; gap: 0.35rem; flex-wrap: nowrap;">
                        <?php if (in_array($al['status'], ['LOCKED_BY_PRIMER', 'STANDBY_QUEUE'], true)): ?>
                          <button
                            type="button"
                            class="btn btn-primary btn-sm"
                            onclick='openApproveAllocModal(<?= (int) $al["id"] ?>, <?= json_encode($al["allocation_lot_code"]) ?>)'>
                            Setujui
                          </button>
                        <?php endif; ?>
                        <?php if (!in_array($al['status'], ['DELIVERED', 'VETOED', 'REASSIGNED', 'DEFAULTED'], true)): ?>
                          <button
                            type="button"
                            class="btn btn-danger btn-sm"
                            onclick='openRevokeAllocModal(<?= (int) $al["id"] ?>, <?= json_encode($al["allocation_lot_code"]) ?>)'>
                            Tarik Kuota
                          </button>
                        <?php endif; ?>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <div class="disc-box">
          <div style="font-size: 0.81rem; font-weight: 800; color: var(--kp-forest-900); margin-bottom: 0.45rem;">
            Forum Klarifikasi Teknis Tiket (Sekunder &mdash; Primer):
          </div>
          <?php if (empty($discs)): ?>
            <div style="font-size: 0.8rem; color: var(--kp-text-muted); margin-bottom: 0.45rem;">
              Belum ada pertanyaan atau catatan teknis pada tiket ini.
            </div>
          <?php else: ?>
            <?php foreach ($discs as $d): ?>
              <div class="disc-item">
                <strong style="color: var(--kp-forest-900);"><?= e($d['full_name']) ?></strong>
                <span style="color: var(--kp-text-sub);">(<?= e($d['coop_name']) ?>)</span>
                <span class="badge badge-neutral"><?= e($d['sender_role']) ?></span>
                <small style="color: var(--kp-text-muted);">(<?= e($d['created_at']) ?>)</small>:
                <div style="margin-top: 0.22rem; color: var(--kp-text-main);"><?= e($d['message']) ?></div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
          <form method="POST" action="" class="disc-form">
            <?= csrfField() ?>
            <input type="hidden" name="form_action" value="post_discussion">
            <input type="hidden" name="ticket_id" value="<?= $tid ?>">
            <input type="text" name="message" class="form-control" placeholder="Tulis arahan teknis / jawaban untuk Koperasi Primer..." required>
            <button type="submit" class="btn btn-secondary btn-sm">Kirim Tanggapan</button>
          </form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <div id="dtNoMatchBox" class="card" style="display: none; text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
    Tidak ada Demand Ticket yang sesuai dengan kata kunci pencarian atau filter status Anda.
  </div>

  <div id="dtPaginationBar" class="kp-pagination-wrap" style="display: none;">
    <div id="dtPaginationInfo" class="kp-pagination-info"></div>
    <div id="dtPaginationControls" class="kp-pagination-controls"></div>
  </div>
<?php endif; ?>

<!-- Modal Setujui Klaim Kuota -->
<div id="modalApproveAlloc" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="approveAllocTitle">Setujui Alokasi Kuota Primer</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalApproveAlloc" onclick="closeDtModal('modalApproveAlloc')">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="approve_allocation">
      <input type="hidden" name="allocation_id" id="app_alloc_id">
      <div class="form-group">
        <label class="form-label">Catatan Persetujuan (Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Kapasitas stok batch Primer terverifikasi sesuai standar grade"></textarea>
      </div>
      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalApproveAlloc" onclick="closeDtModal('modalApproveAlloc')">Batal</button>
        <button type="submit" class="btn btn-primary">Setujui Alokasi</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Alokasi Manual ke Primer -->
<div id="modalManualAssign" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="manualAssignTitle">Alokasi Manual Kuota ke Primer</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalManualAssign" onclick="closeDtModal('modalManualAssign')">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="manual_assign_quota">
      <input type="hidden" name="ticket_id" id="man_ticket_id">

      <div class="form-group">
        <label class="form-label">Primer canonical kontrak</label>
        <div id="man_primer_name" class="form-control"></div>
      </div>

      <div class="form-group">
        <label class="form-label">Batch Stok Primer yang Dipakai</label>
        <select name="batch_id" id="man_batch_id" class="form-control" required>
          <option value="">Pilih batch stok</option>
          <?php foreach ($availableBatches as $batch): ?>
            <option
              value="<?= (int) $batch['id'] ?>"
              data-primer-id="<?= (int) $batch['primer_id'] ?>"
              data-product-id="<?= (int) $batch['product_id'] ?>"
              data-grade="<?= e($batch['grade_label']) ?>">
              <?= e($batch['primer_name'] . ' — ' . $batch['batch_code'] . ' — ' . $batch['product_name'] . ' Grade ' . $batch['grade_label'] . ' (tersedia ' . number_format((float) $batch['available_qty'], 2, ',', '.') . ' ' . $batch['unit'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
        <small id="man_batch_info" class="form-hint"></small>
      </div>

      <div class="form-group">
        <label class="form-label" id="man_qty_label">Jumlah Kuota Dialokasikan</label>
        <input type="number" name="assign_qty" id="man_assign_qty" class="form-control" min="0.01" step="0.01" required>
      </div>

      <div class="form-group">
        <label class="form-label">Alasan Penugasan / Pengalihan Kuota (Wajib Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Pengalihan kuota cadangan ke Koperasi Cikajang untuk mempercepat pemenuhan jadwal kirim"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalManualAssign" onclick="closeDtModal('modalManualAssign')">Batal</button>
        <button type="submit" class="btn btn-primary">Tetapkan Alokasi</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Tarik / Batalkan Kuota Primer -->
<div id="modalRevokeAlloc" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="revokeAllocTitle">Tarik Kembali Kuota Alokasi</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalRevokeAlloc" onclick="closeDtModal('modalRevokeAlloc')">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="revoke_allocation">
      <input type="hidden" name="allocation_id" id="rev_alloc_id">

      <div class="form-group">
        <label style="display: flex; align-items: flex-start; gap: 0.55rem; font-size: 0.85rem; line-height: 1.45; cursor: pointer;">
          <input type="checkbox" name="apply_penalty" value="1" style="margin-top: 0.2rem;">
          <span>Terapkan penalti skor reputasi (-<?= number_format($penaltyPoints, 0) ?> poin) karena wanprestasi / gagal siap H-2</span>
        </label>
      </div>

      <div class="form-group">
        <label class="form-label">Alasan Penarikan Kuota (Wajib Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Primer gagal konfirmasi H-2 sehingga kuota ditarik untuk dialihkan ke Primer lain"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalRevokeAlloc" onclick="closeDtModal('modalRevokeAlloc')">Batal</button>
        <button type="submit" class="btn btn-danger">Tarik &amp; Kembalikan ke Tiket</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openDtModal(id) {
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal(id);
    } else {
      document.getElementById(id).classList.add('open');
    }
  }

  function closeDtModal(id) {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal(id);
    } else {
      document.getElementById(id).classList.remove('open');
    }
  }

  function openApproveAllocModal(id, code) {
    document.getElementById('approveAllocTitle').textContent = 'Setujui Alokasi ' + code;
    document.getElementById('app_alloc_id').value = id;
    openDtModal('modalApproveAlloc');
  }

  function openManualAssignModal(data) {
    document.getElementById('manualAssignTitle').textContent = 'Alokasi Manual: ' + data.ticket_code;
    document.getElementById('man_ticket_id').value = data.ticket_id;
    document.getElementById('man_primer_name').textContent = data.primer_name;
    document.getElementById('man_qty_label').textContent = 'Jumlah Kuota (' + data.unit + ', Maks: ' + data.rem_qty + ')';
    const qtyInput = document.getElementById('man_assign_qty');
    qtyInput.max = data.rem_qty;
    qtyInput.value = data.rem_qty;

    const batchSelect = document.getElementById('man_batch_id');
    let matchingBatchCount = 0;
    Array.from(batchSelect.options).forEach(function (option) {
      if (option.value === '') return;
      const matches =
        option.dataset.primerId === String(data.primer_id) &&
        option.dataset.productId === String(data.product_id) &&
        option.dataset.grade.toLowerCase() === String(data.grade).toLowerCase();
      option.hidden = !matches;
      option.disabled = !matches;
      if (matches) matchingBatchCount++;
    });
    batchSelect.value = '';
    document.getElementById('man_batch_info').textContent = matchingBatchCount > 0
      ? 'Batch dibatasi ke Primer, produk, dan grade pada kontrak.'
      : 'Tidak ada batch tersedia untuk Primer, produk, dan grade kontrak ini.';
    openDtModal('modalManualAssign');
  }

  function openRevokeAllocModal(id, code) {
    document.getElementById('revokeAllocTitle').textContent = 'Tarik Kuota ' + code;
    document.getElementById('rev_alloc_id').value = id;
    openDtModal('modalRevokeAlloc');
  }

  document.addEventListener('DOMContentLoaded', function () {
    const cards = Array.from(document.querySelectorAll('[data-ticket-card="true"]'));
    const noMatchBox = document.getElementById('dtNoMatchBox');
    const searchInput = document.getElementById('dtSearchInput');
    const statusFilter = document.getElementById('dtStatusFilter');
    const bar = document.getElementById('dtPaginationBar');
    const info = document.getElementById('dtPaginationInfo');
    const controls = document.getElementById('dtPaginationControls');

    if (cards.length === 0) return;

    const PER_PAGE = 3;
    let currentPage = 1;
    let filteredCards = cards.slice();

    function applyTicketFilters() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const st = statusFilter ? statusFilter.value : '';

      filteredCards = cards.filter(function (card) {
        const matchText = q === '' || (card.getAttribute('data-search') || '').includes(q);
        const matchStatus = st === '' || (card.getAttribute('data-status') || '') === st;
        return matchText && matchStatus;
      });
      renderTicketCardsPage(1);
    }

    function renderTicketCardsPage(page) {
      const total = filteredCards.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      cards.forEach(function (card) {
        card.style.display = 'none';
      });

      if (total === 0) {
        if (noMatchBox) noMatchBox.style.display = '';
        if (bar) bar.style.display = 'none';
        return;
      }

      if (noMatchBox) noMatchBox.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredCards.slice(start, end).forEach(function (card) {
        card.style.display = '';
      });

      if (total <= PER_PAGE) {
        if (bar) bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> Demand Ticket (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

      controls.innerHTML = '';

      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'kp-page-btn';
      prevBtn.innerHTML = '&lsaquo;';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', function () {
        if (currentPage > 1) renderTicketCardsPage(currentPage - 1);
      });
      controls.appendChild(prevBtn);

      for (let i = 1; i <= totalPages; i++) {
        const numBtn = document.createElement('button');
        numBtn.type = 'button';
        numBtn.className = 'kp-page-btn' + (i === currentPage ? ' active' : '');
        numBtn.textContent = String(i);
        numBtn.addEventListener('click', function () {
          renderTicketCardsPage(i);
        });
        controls.appendChild(numBtn);
      }

      const nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'kp-page-btn';
      nextBtn.innerHTML = '&rsaquo;';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', function () {
        if (currentPage < totalPages) renderTicketCardsPage(currentPage + 1);
      });
      controls.appendChild(nextBtn);
    }

    if (searchInput) searchInput.addEventListener('input', applyTicketFilters);
    if (statusFilter) statusFilter.addEventListener('change', applyTicketFilters);

    renderTicketCardsPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>