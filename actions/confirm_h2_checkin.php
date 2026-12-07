<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$isAjax = (
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
);

function respondH2(bool $ok, string $message, bool $isAjax = false): never
{
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($ok ? 200 : 422);
        echo json_encode(['success' => $ok, 'message' => $message]);
        exit;
    }
    $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $message;
    $param = $ok ? 'msg=' . urlencode($message) : 'err=' . urlencode($message);
    header('Location: ' . BASE_URL . '/primer/deliveries.php?' . $param);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondH2(false, 'Metode permintaan tidak valid.', $isAjax);
}

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
requireValidCsrf();

$primerId = (int) $currentUser['cooperative_id'];
$allocationId = (int) ($_POST['allocation_id'] ?? 0);

if ($allocationId <= 0) {
    respondH2(false, 'ID alokasi pengiriman tidak valid.', $isAjax);
}

try {
    $stmt = $db->prepare("
        SELECT da.id, da.allocation_lot_code, da.status
        FROM demand_allocations da
        WHERE da.id = :id AND da.primer_id = :pid
        LIMIT 1
    ");
    $stmt->execute([
        ':id'  => $allocationId,
        ':pid' => $primerId,
    ]);
    $alloc = $stmt->fetch();

    if (!$alloc) {
        throw new RuntimeException('Data alokasi pengiriman tidak ditemukan untuk koperasi Anda.');
    }
    if ($alloc['status'] !== 'APPROVED_BY_SEKUNDER') {
        throw new RuntimeException('Alokasi tidak dalam status menunggu konfirmasi H-2 (Status saat ini: ' . $alloc['status'] . ').');
    }

    $upd = $db->prepare("
        UPDATE demand_allocations
        SET h2_checkin_status = 'CONFIRMED',
            h2_checkin_at = NOW(),
            status = 'APPROVED_BY_SEKUNDER'
        WHERE id = :id AND primer_id = :pid
    ");
    $upd->execute([
        ':id'  => $allocationId,
        ':pid' => $primerId,
    ]);

    respondH2(true, 'Konfirmasi kesiapan H-2 untuk ' . $alloc['allocation_lot_code'] . ' berhasil tercatat.', $isAjax);
} catch (Throwable $e) {
    respondH2(false, $e->getMessage(), $isAjax);
}