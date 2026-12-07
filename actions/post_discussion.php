<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$isAjax = (
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
);

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER, ROLE_SEKUNDER]);

function respondDiscussion(bool $ok, string $message, string $role, bool $isAjax = false): never
{
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($ok ? 200 : 422);
        echo json_encode(['success' => $ok, 'message' => $message]);
        exit;
    }
    $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $message;
    $param = $ok ? 'msg=' . urlencode($message) : 'err=' . urlencode($message);
    $fallback = ($role === ROLE_PRIMER)
        ? BASE_URL . '/primer/market_tickets.php'
        : BASE_URL . '/sekunder/ticket_allocation.php';
    header('Location: ' . $fallback . '?' . $param);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondDiscussion(false, 'Metode permintaan tidak valid.', $currentUser['role'], $isAjax);
}

requireValidCsrf();

$ticketId = (int) ($_POST['ticket_id'] ?? 0);
$message = trim($_POST['message'] ?? '');

if ($ticketId <= 0 || $message === '') {
    respondDiscussion(false, 'Tiket tujuan dan isi pesan diskusi wajib diisi.', $currentUser['role'], $isAjax);
}

try {
    $chk = $db->prepare("SELECT id FROM demand_tickets WHERE id = :tid LIMIT 1");
    $chk->execute([':tid' => $ticketId]);
    if (!$chk->fetch()) {
        throw new RuntimeException('Tiket permintaan tidak ditemukan.');
    }

    $ins = $db->prepare("
        INSERT INTO ticket_discussions (ticket_id, user_id, sender_role, message)
        VALUES (:tid, :uid, :role, :msg)
    ");
    $ins->execute([
        ':tid'  => $ticketId,
        ':uid'  => (int) $currentUser['id'],
        ':role' => $currentUser['role'],
        ':msg'  => $message,
    ]);

    respondDiscussion(true, 'Pesan diskusi teknis berhasil dikirim.', $currentUser['role'], $isAjax);
} catch (Throwable $e) {
    respondDiscussion(false, $e->getMessage(), $currentUser['role'], $isAjax);
}