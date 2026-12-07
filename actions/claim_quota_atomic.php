<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$isAjax = (
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
);

function respondClaim(bool $ok, string $message, array $extra = [], bool $isAjax = false): never
{
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($ok ? 200 : 422);
        echo json_encode(array_merge(['success' => $ok, 'message' => $message], $extra));
        exit;
    }
    $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $message;
    $param = $ok ? 'msg=' . urlencode($message) : 'err=' . urlencode($message);
    header('Location: ' . BASE_URL . '/primer/market_tickets.php?' . $param);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondClaim(false, 'Metode permintaan tidak diizinkan.', [], $isAjax);
}

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
requireValidCsrf();

$primerId = (int) $currentUser['cooperative_id'];
$reliabilityScore = (float) ($currentUser['reliability_score'] ?? 100);
$ticketId = (int) ($_POST['ticket_id'] ?? 0);
$claimQty = round((float) ($_POST['claim_qty'] ?? 0), 2);
$notes = trim($_POST['claim_notes'] ?? '');

if ($ticketId <= 0 || $claimQty <= 0) {
    respondClaim(false, 'Tiket tujuan dan volume klaim wajib diisi dengan benar.', [], $isAjax);
}

try {
    $db->beginTransaction();

    $tStmt = $db->prepare("
        SELECT dt.*, c.product_id, c.status AS contract_status
        FROM demand_tickets dt
        INNER JOIN contracts c ON dt.contract_id = c.id
        WHERE dt.id = :tid
        FOR UPDATE
    ");
    $tStmt->execute([':tid' => $ticketId]);
    $ticket = $tStmt->fetch();

    if (!$ticket || !in_array($ticket['status'], ['OPEN', 'PARTIALLY_ALLOCATED'], true)) {
        throw new RuntimeException('Tiket permintaan sudah ditutup atau kuotanya telah habis.');
    }
    if (!in_array($ticket['contract_status'], ['WAITING_DP', 'ACTIVE'], true)) {
        throw new RuntimeException('Status kontrak belum aktif untuk diklaim.');
    }

    $capStmt = $db->prepare("
        SELECT id
        FROM primer_product_capabilities
        WHERE primer_id = :pid AND product_id = :prod_id AND is_active = 1
        LIMIT 1
    ");
    $capStmt->execute([
        ':pid'     => $primerId,
        ':prod_id' => (int) $ticket['product_id'],
    ]);
    if (!$capStmt->fetch()) {
        throw new RuntimeException('Komoditas/produk pada tiket ini belum terdaftar di kapabilitas aktif koperasi Anda.');
    }

    $remainingQty = (float) $ticket['remaining_qty'];
    $totalTicketQty = (float) $ticket['total_qty'];

    $maxAllowedQty = $remainingQty;
    if ($reliabilityScore < RELIABILITY_MIN_SCORE) {
        $scoreCap = round($totalTicketQty * (RELIABILITY_MAX_QUOTA_PCT / 100), 2);
        $maxAllowedQty = min($remainingQty, max(1.0, $scoreCap));
    }

    if ($claimQty > $maxAllowedQty) {
        throw new RuntimeException(
            'Volume klaim melebihi batas kuota yang diizinkan (' . number_format($maxAllowedQty, 2, ',', '.') . ').'
        );
    }

    $allocCode = 'ALC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $insAlloc = $db->prepare("
        INSERT INTO ticket_allocations (
            allocation_code, ticket_id, primer_id, allocated_qty, agreed_primer_unit_price,
            allocation_source, status, notes
        ) VALUES (
            :acode, :tid, :pid, :qty, :price,
            'PRIMER_SELF_CLAIM', 'CLAIMED', :notes
        )
    ");
    $insAlloc->execute([
        ':acode' => $allocCode,
        ':tid'   => $ticketId,
        ':pid'   => $primerId,
        ':qty'   => $claimQty,
        ':price' => $ticket['primer_unit_price'],
        ':notes' => $notes !== '' ? $notes : 'Klaim kuota atomik oleh Koperasi Primer',
    ]);

    $newRemaining = round($remainingQty - $claimQty, 2);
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

    $db->commit();

    respondClaim(
        true,
        'Klaim kuota ' . number_format($claimQty, 2, ',', '.') . ' berhasil dikunci (' . $allocCode . ').',
        [
            'allocation_code' => $allocCode,
            'remaining_qty'   => $newRemaining,
            'ticket_status'   => $newTicketStatus,
        ],
        $isAjax
    );
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    respondClaim(false, $e->getMessage(), [], $isAjax);
}