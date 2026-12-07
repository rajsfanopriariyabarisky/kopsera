<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$isAjax = (
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
);

function respondApprove(bool $ok, string $message, bool $isAjax = false): never
{
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($ok ? 200 : 422);
        echo json_encode(['success' => $ok, 'message' => $message]);
        exit;
    }
    $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $message;
    $param = $ok ? 'msg=' . urlencode($message) : 'err=' . urlencode($message);
    header('Location: ' . BASE_URL . '/sekunder/demand_tickets.php?' . $param);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondApprove(false, 'Metode permintaan tidak valid.', $isAjax);
}

$db = getDB();
requireAuth([ROLE_SEKUNDER]);
requireValidCsrf();

$allocationId = (int) ($_POST['allocation_id'] ?? 0);
$decision = strtoupper(trim($_POST['decision'] ?? 'APPROVE'));
$reviewNotes = trim($_POST['review_notes'] ?? '');

if ($allocationId <= 0 || !in_array($decision, ['APPROVE', 'REJECT'], true)) {
    respondApprove(false, 'Parameter persetujuan alokasi tidak valid.', $isAjax);
}

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
        SELECT da.*, dt.id AS ticket_id, dt.total_qty AS ticket_total_qty, dt.remaining_qty AS ticket_remaining_qty
        FROM demand_allocations da
        INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
        WHERE da.id = :id
        FOR UPDATE
    ");
    $stmt->execute([':id' => $allocationId]);
    $alloc = $stmt->fetch();

    if (!$alloc) {
        throw new RuntimeException('Data alokasi tidak ditemukan.');
    }
    if ($alloc['status'] !== 'LOCKED_BY_PRIMER') {
        throw new RuntimeException('Alokasi ini sudah diproses sebelumnya (Status: ' . $alloc['status'] . ').');
    }

    if ($decision === 'APPROVE') {
        $upd = $db->prepare("
            UPDATE demand_allocations
            SET status = 'APPROVED_BY_SEKUNDER'
            WHERE id = :id
        ");
        $upd->execute([
            ':id'   => $allocationId,
        ]);

        // Jika kuota tiket sudah 0 dan tidak ada lagi alokasi berstatus CLAIMED, naikkan status tiket
        $pendingClaimsStmt = $db->prepare("
            SELECT COUNT(*) FROM demand_allocations
            WHERE ticket_id = :tid AND status = 'LOCKED_BY_PRIMER'
        ");
        $pendingClaimsStmt->execute([':tid' => (int) $alloc['ticket_id']]);

        if ((float) $alloc['ticket_remaining_qty'] <= 0 && (int) $pendingClaimsStmt->fetchColumn() === 0) {
            $db->prepare("UPDATE demand_tickets SET status = 'APPROVED_BY_SEKUNDER' WHERE id = :tid")
               ->execute([':tid' => (int) $alloc['ticket_id']]);
        }

        $db->commit();
        respondApprove(true, 'Alokasi ' . $alloc['allocation_lot_code'] . ' disetujui dan siap dijadwalkan untuk H-2 Check-In.', $isAjax);
    } else {
        $upd = $db->prepare("
            UPDATE demand_allocations
            SET status = 'VETOED',
                h2_checkin_status = 'DEFAULTED'
            WHERE id = :id
        ");
        $upd->execute([':id' => $allocationId]);

        // Kembalikan volume kuota ke demand_tickets
        $restoredRemaining = round((float) $alloc['ticket_remaining_qty'] + (float) $alloc['committed_qty'], 2);
        $restoredStatus = ($restoredRemaining >= (float) $alloc['ticket_total_qty']) ? 'OPEN' : 'PARTIALLY_ALLOCATED';

        $db->prepare("
            UPDATE demand_tickets
            SET remaining_qty = :rem,
                status = :st
            WHERE id = :tid
        ")->execute([
            ':rem' => $restoredRemaining,
            ':st'  => $restoredStatus,
            ':tid' => (int) $alloc['ticket_id'],
        ]);

        $db->commit();
        respondApprove(true, 'Alokasi ' . $alloc['allocation_lot_code'] . ' dibatalkan dan kuota dikembalikan ke tiket.', $isAjax);
    }
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    respondApprove(false, $e->getMessage(), $isAjax);
}