<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('403 Forbidden - Direct access is not allowed.');
}

// Muat konfigurasi inti dari folder config/
require_once dirname(__DIR__) . '/config/constants.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/security.php';

/**
 * Mengambil data lengkap pengguna yang sedang login beserta relasi Koperasi atau Buyer.
 */
function getCurrentUser(?PDO $pdo = null): ?array
{
    initSecureSession();

    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return null;
    }

    $db = $pdo ?? getDB();
    $stmt = $db->prepare("
        SELECT
            u.id,
            u.cooperative_id,
            u.buyer_id,
            u.role,
            u.full_name,
            u.email,
            u.phone,
            u.is_active,
            c.coop_code,
            c.type AS coop_type,
            c.name AS coop_name,
            c.district AS coop_district,
            c.reliability_score,
            c.verification_status AS coop_verification_status,
            b.masked_code AS buyer_masked_code,
            b.company_name AS buyer_company_name,
            b.business_sector AS buyer_sector,
            b.tier,
            b.tier AS buyer_tier,
            b.min_dp_pct,
            b.credit_limit,
            b.current_exposure,
            b.top_days,
            b.verification_status AS buyer_verification_status
        FROM users u
        LEFT JOIN cooperatives c ON u.cooperative_id = c.id
        LEFT JOIN buyers b ON u.buyer_id = b.id
        WHERE u.id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $userId]);
    $user = $stmt->fetch();

    if (!$user || (int) $user['is_active'] !== 1) {
        return null;
    }

    // Pastikan entitas koperasi tidak berstatus SUSPENDED
    if (in_array($user['role'], [ROLE_SEKUNDER, ROLE_PRIMER], true)) {
        if (empty($user['cooperative_id']) || ($user['coop_verification_status'] ?? '') === 'SUSPENDED') {
            return null;
        }
    }

    // Pastikan entitas buyer tidak berstatus SUSPENDED
    if ($user['role'] === ROLE_BUYER) {
        if (empty($user['buyer_id']) || ($user['buyer_verification_status'] ?? '') === 'SUSPENDED') {
            return null;
        }
    }

    return $user;
}

/**
 * Middleware wajib untuk memproteksi halaman dan endpoint berdasarkan role.
 */
function requireAuth(array $allowedRoles = []): array
{
    $user = getCurrentUser();

    if (!$user) {
        destroySessionAndRedirect('session_invalid');
    }

    if (!empty($allowedRoles) && !in_array($user['role'], $allowedRoles, true)) {
        if (isAjaxRequest()) {
            jsonResponse(false, 'Anda tidak memiliki hak akses untuk fitur ini.', [], 403);
        }

        $ownDashboard = ROLE_DASHBOARDS[$user['role']] ?? (BASE_URL . '/index.php?msg=session_invalid');
        header('Location: ' . $ownDashboard . '?err=unauthorized_area');
        exit;
    }

    return $user;
}

/**
 * Helper format tanggal Indonesia untuk tampilan tabel & dokumen.
 */
function formatDateIndo(?string $dateStr, bool $withTime = false): string
{
    if (empty($dateStr)) {
        return '-';
    }
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return (string) $dateStr;
    }
    $bulan = [
        1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun',
        'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des',
    ];
    $formatted = date('d', $ts) . ' ' . $bulan[(int) date('n', $ts)] . ' ' . date('Y', $ts);
    if ($withTime) {
        $formatted .= ' ' . date('H:i', $ts) . ' WIB';
    }
    return $formatted;
}