<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('403 Forbidden - Direct access is not allowed.');
}

require_once __DIR__ . '/constants.php';

/**
 * Mengembalikan koneksi singleton PDO dengan konfigurasi aman untuk transaksi atomik.
 */
function getDB(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false, // Wajib false agar prepared statement & tipe numerik asli
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+07:00'",
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        error_log('[KOPSERA DB ERROR] ' . $e->getMessage());
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "Database connection failed.\n");
            exit(1);
        }
        http_response_code(500);
        exit('Koneksi database gagal. Pastikan service MySQL di XAMPP aktif.');
    }

    return $pdo;
}

// Inisialisasi variabel global $pdo agar siap dipakai di file yang melakukan require_once
$pdo = getDB();

/**
 * Menghitung jumlah Koperasi Primer yang berstatus VERIFIED.
 */
function getVerifiedPrimerCount(PDO $pdo): int
{
    $stmt = $pdo->query("SELECT COUNT(*) FROM cooperatives WHERE type = 'PRIMER' AND verification_status = 'VERIFIED'");
    return (int) $stmt->fetchColumn();
}

/**
 * Mengecek apakah jaringan Primer sudah memenuhi syarat minimal operasional (>= 5 Primer).
 */
function isNetworkReadyForContracts(PDO $pdo): bool
{
    return getVerifiedPrimerCount($pdo) >= MIN_VERIFIED_PRIMERS;
}

/**
 * Mencatat setiap intervensi penting / pengalihan kuota ke tabel audit_logs (wajib alasan).
 *
 * @throws InvalidArgumentException Jika alasan kosong.
 */
function writeAuditLog(
    PDO $pdo,
    int $actorUserId,
    string $entityType,
    int $entityId,
    string $action,
    ?array $oldValue,
    ?array $newValue,
    string $reason
): void {
    $cleanReason = trim($reason);
    if ($cleanReason === '') {
        throw new InvalidArgumentException('Alasan perubahan wajib diisi untuk pencatatan audit.');
    }

    $sql = "INSERT INTO audit_logs (
                actor_user_id, entity_type, entity_id, action, old_value_json, new_value_json, reason
            ) VALUES (
                :actor_user_id, :entity_type, :entity_id, :action, :old_value_json, :new_value_json, :reason
            )";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':actor_user_id'  => $actorUserId,
        ':entity_type'    => $entityType,
        ':entity_id'      => $entityId,
        ':action'         => $action,
        ':old_value_json' => $oldValue !== null ? json_encode($oldValue, JSON_UNESCAPED_UNICODE) : null,
        ':new_value_json' => $newValue !== null ? json_encode($newValue, JSON_UNESCAPED_UNICODE) : null,
        ':reason'         => $cleanReason,
    ]);
}