<?php
declare(strict_types=1);

require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/config/security.php';

// Pastikan sesi KOPSERA_SESSID aktif sebelum dibersihkan
initSecureSession();

// Kosongkan seluruh data sesi di memori
$_SESSION = [];

// Hapus cookie sesi KOPSERA_SESSID di browser
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

// Hancurkan file sesi di server
if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}

header('Location: ' . BASE_URL . '/index.php?msg=logged_out&logged_out=1');
exit;