<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('403 Forbidden - Direct access is not allowed.');
}

require_once __DIR__ . '/constants.php';

// ============================================================================
// 1. HTTP SECURITY HEADERS (ANTI-CLICKJACKING & MIME SNIFFING)
// ============================================================================
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

// ============================================================================
// 2. HARDENED SESSION INITIALIZER & ANTI-HIJACKING
// ============================================================================
function initSecureSession(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443;

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.gc_maxlifetime', (string) SESSION_IDLE_TIMEOUT);

        session_name(SESSION_COOKIE_NAME);
        session_set_cookie_params([
            'lifetime' => 0, // Habis saat browser ditutup
            'path'     => BASE_URL . '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        session_start();
    }

    // Validasi integritas sesi jika user sudah login
    if (isset($_SESSION['user_id'])) {
        $currentUaHash = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? 'unknown');

        // 1. Cek konsistensi User-Agent (cegah session hijacking lintas browser/device)
        if (!isset($_SESSION['ua_hash']) || !hash_equals($_SESSION['ua_hash'], $currentUaHash)) {
            destroySessionAndRedirect('session_invalid');
        }

        // 2. Cek batas waktu idle (timeout)
        if (isset($_SESSION['last_activity']) && (time() - (int) $_SESSION['last_activity']) > SESSION_IDLE_TIMEOUT) {
            destroySessionAndRedirect('session_expired');
        }

        $_SESSION['last_activity'] = time();
    }
}

/**
 * Menghancurkan seluruh data sesi secara bersih dan mengarahkan ke halaman login.
 */
function destroySessionAndRedirect(string $reasonCode = 'logged_out'): never
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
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
        session_destroy();
    }

    if (isAjaxRequest()) {
        jsonResponse(false, 'Sesi berakhir atau tidak valid. Silakan login ulang.', ['redirect' => BASE_URL . '/index.php?msg=' . urlencode($reasonCode)], 401);
    }

    header('Location: ' . BASE_URL . '/index.php?msg=' . urlencode($reasonCode));
    exit;
}

// ============================================================================
// 3. CSRF PROTECTION (FORM POST & AJAX HEADER)
// ============================================================================
function generateCsrfToken(): string
{
    initSecureSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(generateCsrfToken()) . '">';
}

function verifyCsrfToken(?string $token = null): bool
{
    initSecureSession();
    if (empty($_SESSION['csrf_token'])) {
        return false;
    }

    $submittedToken = $token
        ?? ($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));

    if (!is_string($submittedToken) || $submittedToken === '') {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $submittedToken);
}

function requireValidCsrf(bool $forceJson = false): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        if ($forceJson || isAjaxRequest()) {
            jsonResponse(false, 'Metode HTTP tidak diizinkan.', [], 405);
        }
        http_response_code(405);
        exit('405 Method Not Allowed');
    }

    if (!verifyCsrfToken()) {
        if ($forceJson || isAjaxRequest()) {
            jsonResponse(false, 'Token keamanan (CSRF) tidak valid atau kedaluwarsa. Muat ulang halaman.', [], 403);
        }
        http_response_code(403);
        exit('403 Forbidden - Invalid CSRF Token.');
    }
}

// ============================================================================
// 4. SANITASI OUTPUT, RESPONSE JSON, & VALIDATOR FILE UPLOAD
// ============================================================================
function e(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function isAjaxRequest(): bool
{
    return (
        strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
        || str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
    );
}

function jsonResponse(bool $success, string $message, array $data = [], int $statusCode = 200): never
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    http_response_code($statusCode);
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data'    => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function formatRupiah(float|int|string|null $amount): string
{
    $num = (float) ($amount ?? 0);
    return 'Rp ' . number_format($num, 0, ',', '.');
}

/**
 * Validasi ketat unggahan dokumen/foto (cegah upload PHP shell & spoofing ekstensi).
 *
 * @param array  $file         Elemen dari $_FILES['nama_field']
 * @param string $subDir       Subfolder di dalam uploads/ (coop_profiles, legal_docs, qc_proofs, payments)
 * @param array  $allowedTypes Daftar tipe yang diizinkan: ['pdf', 'jpg', 'png', 'webp']
 * @return string              Path relatif dari root aplikasi, misal: 'uploads/legal_docs/abc123.pdf'
 * @throws RuntimeException
 */
function validateAndStoreUpload(array $file, string $subDir, array $allowedTypes = ['pdf', 'jpg', 'png', 'webp']): string
{
    $allowedSubDirs = ['coop_profiles', 'legal_docs', 'qc_proofs', 'payments'];
    if (!in_array($subDir, $allowedSubDirs, true)) {
        throw new RuntimeException('Direktori penyimpanan unggahan tidak valid.');
    }

    if (!isset($file['error']) || is_array($file['error'])) {
        throw new RuntimeException('Format parameter file tidak valid.');
    }

    switch ($file['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_NO_FILE:
            throw new RuntimeException('File wajib diunggah.');
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            throw new RuntimeException('Ukuran file melebihi batas maksimal 5 MB.');
        default:
            throw new RuntimeException('Terjadi kesalahan saat mengunggah file.');
    }

    if ($file['size'] > MAX_UPLOAD_SIZE_BYTES) {
        throw new RuntimeException('Ukuran file maksimal adalah 5 MB.');
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Sumber file unggahan tidak sah.');
    }

    $mimeMap = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
    ];

    $allowedMimeToExt = [];
    foreach ($allowedTypes as $type) {
        if (isset($mimeMap[$type])) {
            $allowedMimeToExt[$mimeMap[$type]] = $type;
        }
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo->file($file['tmp_name']);

    if ($detectedMime === false || !isset($allowedMimeToExt[$detectedMime])) {
        throw new RuntimeException('Tipe file tidak diizinkan. Gunakan: ' . strtoupper(implode(', ', $allowedTypes)));
    }

    $targetDir = UPLOAD_PATH . DIRECTORY_SEPARATOR . $subDir;
    if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
        throw new RuntimeException('Gagal menyiapkan folder penyimpanan server.');
    }

    $safeExtension = $allowedMimeToExt[$detectedMime];
    $safeFilename  = date('Ymd_His') . '_' . bin2hex(random_bytes(12)) . '.' . $safeExtension;
    $destination   = $targetDir . DIRECTORY_SEPARATOR . $safeFilename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('Gagal menyimpan file ke server.');
    }

    return 'uploads/' . $subDir . '/' . $safeFilename;
}

// Jalankan inisialisasi sesi otomatis setiap kali security.php di-load
initSecureSession();