<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

requireValidCsrf();

$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$password = (string) ($_POST['password'] ?? '');

if ($email === '' || $password === '') {
    header('Location: ' . BASE_URL . '/index.php?err=empty_credentials');
    exit;
}

try {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT
            u.id,
            u.full_name,
            u.email,
            u.password_hash,
            u.role,
            u.cooperative_id,
            u.buyer_id,
            u.is_active,
            c.verification_status AS coop_status,
            b.verification_status AS buyer_status
        FROM users u
        LEFT JOIN cooperatives c ON u.cooperative_id = c.id
        LEFT JOIN buyers b ON u.buyer_id = b.id
        WHERE LOWER(u.email) = :email
        LIMIT 1
    ");
    $stmt->execute([':email' => $email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        header('Location: ' . BASE_URL . '/index.php?err=invalid_credentials');
        exit;
    }

    if ((int) $user['is_active'] !== 1) {
        header('Location: ' . BASE_URL . '/index.php?err=inactive_account');
        exit;
    }

    if (in_array($user['role'], [ROLE_SEKUNDER, ROLE_PRIMER], true) && ($user['coop_status'] ?? '') === 'SUSPENDED') {
        header('Location: ' . BASE_URL . '/index.php?err=inactive_account');
        exit;
    }

    if ($user['role'] === ROLE_BUYER && ($user['buyer_status'] ?? '') === 'SUSPENDED') {
        header('Location: ' . BASE_URL . '/index.php?err=inactive_account');
        exit;
    }

    // Regenerasi ID sesi dan simpan fingerprint yang diwajibkan oleh config/security.php
    session_regenerate_id(true);
    $_SESSION['user_id']        = (int) $user['id'];
    $_SESSION['role']           = (string) $user['role'];
    $_SESSION['full_name']      = (string) $user['full_name'];
    $_SESSION['cooperative_id'] = $user['cooperative_id'] !== null ? (int) $user['cooperative_id'] : null;
    $_SESSION['buyer_id']       = $user['buyer_id'] !== null ? (int) $user['buyer_id'] : null;
    $_SESSION['ua_hash']        = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
    $_SESSION['last_activity']  = time();

    $targetDashboard = ROLE_DASHBOARDS[$user['role']] ?? (BASE_URL . '/index.php?err=invalid_role');

    session_write_close();

    header('Location: ' . $targetDashboard);
    exit;
} catch (Throwable $e) {
    error_log('[KOPSERA LOGIN ERROR] ' . $e->getMessage());
    header('Location: ' . BASE_URL . '/index.php?err=system_error');
    exit;
}