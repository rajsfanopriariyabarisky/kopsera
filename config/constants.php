<?php
declare(strict_types=1);

// Blokir akses langsung via URL browser
if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('403 Forbidden - Direct access is not allowed.');
}

// Zona waktu wajib WIB (Kabupaten Garut / Jawa Barat)
date_default_timezone_set('Asia/Jakarta');

// ============================================================================
// 1. IDENTITAS APLIKASI & PATH SISTEM
// ============================================================================
define('APP_NAME', 'KOPSERA');
define('APP_FULL_NAME', 'Koperasi Sekunder Rantai Pasok Kabupaten Garut');
define('APP_REGENCY', 'Kabupaten Garut');
define('SEKUNDER_COOP_ID', 1); // ID Koperasi Sekunder Pusat di tabel cooperatives

// Base URL otomatis untuk XAMPP (http://localhost/kopsera)
define('BASE_URL', '/kopsera');
define('ROOT_PATH', dirname(__DIR__));
define('UPLOAD_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'uploads');

// ============================================================================
// 2. KONFIGURASI DATABASE MYSQL (XAMPP MARIADB)
// ============================================================================
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'kopsera');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// ============================================================================
// 3. ROLE & ROUTING DASHBOARD (ISOLASI HAK AKSES)
// ============================================================================
define('ROLE_SEKUNDER', 'SEKUNDER_ADMIN');
define('ROLE_PRIMER', 'PRIMER_ADMIN');
define('ROLE_BUYER', 'BUYER_PIC');

define('ROLE_DASHBOARDS', [
    ROLE_SEKUNDER => BASE_URL . '/sekunder/dashboard.php',
    ROLE_PRIMER   => BASE_URL . '/primer/dashboard.php',
    ROLE_BUYER    => BASE_URL . '/buyer/dashboard.php',
]);

// ============================================================================
// 4. PARAMETER ATURAN BISNIS & ANTI-CELAH OPERASIONAL
// ============================================================================
// Syarat minimal Koperasi Primer terverifikasi sebelum kontrak komersial dibuka
define('MIN_VERIFIED_PRIMERS', 5);

// Batas umur data API Harga Komoditas (jam) sebelum Circuit Breaker aktif
define('API_STALE_HOURS', 24);

// Batas waktu konfirmasi kesiapan barang oleh Primer sebelum tanggal kirim (48 jam = H-2)
define('H2_DEADLINE_HOURS', 48);

// Parameter finansial & susut default (dapat diatur Sekunder sebelum kontrak aktif)
define('DEFAULT_OPERATOR_FEE_PCT', 8.00);
define('DEFAULT_RESERVE_FUND_PCT', 1.00);
define('DEFAULT_SHRINKAGE_TOLERANCE_PCT', 2.00);

// Aturan skor reputasi Primer & pembatasan klaim kuota otomatis
define('RELIABILITY_MIN_SCORE', 75.00);
define('RELIABILITY_MAX_QUOTA_PCT', 20.00);
define('H2_DEFAULT_PENALTY_POINTS', 15.00);

// ============================================================================
// 5. KEAMANAN SESSION & FILE UPLOAD
// ============================================================================
define('SESSION_COOKIE_NAME', 'KOPSERA_SESSID');
define('SESSION_IDLE_TIMEOUT', 7200); // 2 jam (7200 detik)
define('MAX_UPLOAD_SIZE_BYTES', 5 * 1024 * 1024); // Maksimal 5 MB per file