<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    $expectedCronKey = defined('CRON_SECRET_KEY') ? (string) CRON_SECRET_KEY : 'kopsera-cron-garut-2026';
    $providedKey = (string) ($_GET['cron_key'] ?? '');
    if (!hash_equals($expectedCronKey, $providedKey)) {
        requireAuth([ROLE_SEKUNDER]);
    }
}

$db = getDB();
$deadlineHours = defined('H2_DEADLINE_HOURS') ? (int) H2_DEADLINE_HOURS : 48;
$processed = [];

try {
    $db->beginTransaction();
    $stmt = $db->prepare("
        SELECT da.*, dt.ticket_code, dt.delivery_date, dt.ticket_code,
               dt.total_qty, dt.remaining_qty, coop.reliability_score
        FROM demand_allocations da
        INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
        INNER JOIN cooperatives coop ON da.primer_id = coop.id
        WHERE da.status = 'APPROVED_BY_SEKUNDER'
          AND da.h2_checkin_status = 'PENDING'
          AND TIMESTAMPDIFF(HOUR, NOW(), CONCAT(dt.delivery_date, ' 08:00:00')) <= :hours
        FOR UPDATE
    ");
    $stmt->execute([':hours' => $deadlineHours]);
    $rows = $stmt->fetchAll();

    foreach ($rows as $row) {
        $allocId = (int) $row['id'];
        $qty = (float) $row['committed_qty'];
        $db->prepare("
            UPDATE demand_allocations
            SET status = 'DEFAULTED', h2_checkin_status = 'DEFAULTED'
            WHERE id = :id
        ")->execute([':id' => $allocId]);

        $ticketStmt = $db->prepare("
            SELECT remaining_qty, total_qty
            FROM demand_tickets
            WHERE id = :tid
            FOR UPDATE
        ");
        $ticketStmt->execute([':tid' => (int) $row['ticket_id']]);
        $ticket = $ticketStmt->fetch();
        $remaining = round((float) $ticket['remaining_qty'] + $qty, 2);
        $status = $remaining >= (float) $ticket['total_qty'] ? 'OPEN' : 'PARTIALLY_ALLOCATED';
        $db->prepare("
            UPDATE demand_tickets SET remaining_qty = :qty, status = :status WHERE id = :tid
        ")->execute([
            ':qty' => $remaining,
            ':status' => $status,
            ':tid' => (int) $row['ticket_id'],
        ]);

        $db->prepare("
            UPDATE primer_inventory_batches
            SET available_qty = available_qty + :qty,
                reserved_qty = GREATEST(0, reserved_qty - :reserved)
            WHERE id = :bid
        ")->execute([
            ':qty' => $qty,
            ':reserved' => $qty,
            ':bid' => (int) $row['batch_id'],
        ]);

        $db->prepare("
            UPDATE cooperatives
            SET reliability_score = GREATEST(0, reliability_score - :penalty)
            WHERE id = :pid
        ")->execute([
            ':penalty' => 15.0,
            ':pid' => (int) $row['primer_id'],
        ]);

        $processed[] = $row['allocation_lot_code'];
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if ($isCli) {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    http_response_code(500);
    echo e('Gagal memproses tenggat H-2.');
    exit;
}

if ($isCli) {
    echo 'KOPSERA H-2 check: ' . count($processed) . ' allocation(s) processed.' . PHP_EOL;
} else {
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'processed' => $processed], JSON_UNESCAPED_UNICODE);
}
