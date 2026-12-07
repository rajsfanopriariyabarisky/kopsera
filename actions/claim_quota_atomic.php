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
        SELECT
            dt.*,
            c.primer_id,
            c.sekunder_id,
            c.product_id,
            c.status AS contract_status,
            p.type AS primer_type,
            p.verification_status AS primer_verification_status,
            p.parent_sekunder_id
        FROM demand_tickets dt
        INNER JOIN contracts c ON dt.contract_id = c.id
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
    // Kebijakan klaim tanpa batch tidak diubah; perubahan memerlukan keputusan terpisah.
    $insAlloc = $db->prepare("
        INSERT INTO demand_allocations (
            allocation_lot_code, ticket_id, primer_id, batch_id,
            committed_qty, h2_checkin_status, status
        ) VALUES (
            :acode, :tid, :pid, NULL,
            :qty, 'PENDING', 'LOCKED_BY_PRIMER'
        )
    ");
    $insAlloc->execute([
        ':acode' => $allocCode,
        ':tid'   => $ticketId,
        ':pid'   => $primerId,
        ':qty'   => $claimQty,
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
            'allocation_lot_code' => $allocCode,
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