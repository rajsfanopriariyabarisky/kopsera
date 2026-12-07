<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/db.php';

$isCli = (PHP_SAPI === 'cli');

// Jika diakses lewat browser/HTTP, wajib login sebagai SEKUNDER atau menyertakan cron_key yang valid
if (!$isCli) {
    require_once dirname(__DIR__) . '/includes/auth_guard.php';
    $expectedCronKey = defined('CRON_SECRET_KEY') ? (string) CRON_SECRET_KEY : 'kopsera-cron-garut-2026';
    $providedKey = (string) ($_GET['cron_key'] ?? '');

    if ($providedKey === '' || !hash_equals($expectedCronKey, $providedKey)) {
        requireAuth([ROLE_SEKUNDER]);
    }
}

$db = getDB();
$deadlineHours = defined('H2_DEADLINE_HOURS') ? (int) H2_DEADLINE_HOURS : 48;
$minReliabilityScore = defined('RELIABILITY_MIN_SCORE') ? (float) RELIABILITY_MIN_SCORE : 75.0;
$penaltyPoints = 15.0;

$processedLogs = [];
$errorMessage = '';

try {
    $db->beginTransaction();

    // Cari alokasi APPROVED_BY_SEKUNDER yang belum H-2 Check-In dan sisa waktu menuju hari pengiriman (08:00 WIB) <= H-2
    $overdueStmt = $db->prepare("
        SELECT
            ta.id AS allocation_id,
            ta.allocation_code,
            ta.ticket_id,
            ta.primer_id,
            ta.allocated_qty,
            dt.ticket_code,
            dt.delivery_date,
            dt.total_qty AS ticket_total_qty,
            dt.remaining_qty AS ticket_remaining_qty,
            coop.coop_code,
            coop.name AS primer_name,
            coop.reliability_score,
            p.name AS product_name,
            p.unit
        FROM ticket_allocations ta
        INNER JOIN demand_tickets dt ON ta.ticket_id = dt.id
        INNER JOIN contracts c ON dt.contract_id = c.id
        INNER JOIN products_catalog p ON c.product_id = p.id
        INNER JOIN cooperatives coop ON ta.primer_id = coop.id
        WHERE ta.status = 'APPROVED_BY_SEKUNDER'
          AND ta.h2_checked_in_at IS NULL
          AND TIMESTAMPDIFF(HOUR, NOW(), CONCAT(dt.delivery_date, ' 08:00:00')) <= :deadline_hours
        FOR UPDATE
    ");
    $overdueStmt->execute([':deadline_hours' => $deadlineHours]);
    $overdueAllocations = $overdueStmt->fetchAll();

    $updAllocStmt = $db->prepare("
        UPDATE ticket_allocations
        SET status = 'DEFAULTED_H2',
            notes = CONCAT(
                COALESCE(notes, ''),
                ' | [AUTO-H2-FAILOVER ', NOW(), '] Melewati batas konfirmasi H-', :hours, ' jam'
            )
        WHERE id = :aid
    ");

    $updScoreStmt = $db->prepare("
        UPDATE cooperatives
        SET reliability_score = GREATEST(0, reliability_score - :penalty)
        WHERE id = :pid AND type = 'PRIMER'
    ");

    $getTicketFreshStmt = $db->prepare("
        SELECT total_qty, remaining_qty
        FROM demand_tickets
        WHERE id = :tid
        FOR UPDATE
    ");

    $updTicketStmt = $db->prepare("
        UPDATE demand_tickets
        SET remaining_qty = :rem,
            status = :st
        WHERE id = :tid
    ");

    foreach ($overdueAllocations as $row) {
        $allocId = (int) $row['allocation_id'];
        $ticketId = (int) $row['ticket_id'];
        $primerId = (int) $row['primer_id'];
        $allocQty = (float) $row['allocated_qty'];
        $oldScore = (float) $row['reliability_score'];
        $newScore = max(0.0, $oldScore - $penaltyPoints);

        // 1. Tandai alokasi gagal H-2
        $updAllocStmt->execute([
            ':hours' => $deadlineHours,
            ':aid'   => $allocId,
        ]);

        // 2. Kurangi skor reputasi Koperasi Primer
        $updScoreStmt->execute([
            ':penalty' => $penaltyPoints,
            ':pid'     => $primerId,
        ]);

        // 3. Kembalikan volume kuota ke demand_tickets secara kumulatif (aman jika >1 lot gagal pada tiket yang sama)
        $getTicketFreshStmt->execute([':tid' => $ticketId]);
        $freshTicket = $getTicketFreshStmt->fetch();

        $restoredRem = round((float) $freshTicket['remaining_qty'] + $allocQty, 2);
        $restoredStatus = ($restoredRem >= (float) $freshTicket['total_qty']) ? 'OPEN' : 'PARTIALLY_ALLOCATED';

        $updTicketStmt->execute([
            ':rem' => $restoredRem,
            ':st'  => $restoredStatus,
            ':tid' => $ticketId,
        ]);

        $processedLogs[] = [
            'allocation_code' => $row['allocation_code'],
            'ticket_code'     => $row['ticket_code'],
            'delivery_date'   => $row['delivery_date'],
            'primer_name'     => $row['primer_name'] . ' (' . $row['coop_code'] . ')',
            'product_name'    => $row['product_name'],
            'restored_qty'    => number_format($allocQty, 2, ',', '.') . ' ' . $row['unit'],
            'score_change'    => number_format($oldScore, 0) . ' -> ' . number_format($newScore, 0)
                . ($newScore < $minReliabilityScore ? ' [KUOTA DIBATASI 20%]' : ''),
        ];
    }

    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $errorMessage = $e->getMessage();
}

// Output mode CLI
if ($isCli) {
    echo '[' . date('Y-m-d H:i:s') . '] KOPSERA CRON: Pengecekan Tenggat H-' . $deadlineHours . " Jam\n";
    if ($errorMessage !== '') {
        fwrite(STDERR, 'ERROR: ' . $errorMessage . "\n");
        exit(1);
    }
    if (empty($processedLogs)) {
        echo "Status: Semua alokasi pengiriman aktif masih dalam batas waktu aman.\n";
    } else {
        echo 'Ditemukan ' . count($processedLogs) . " alokasi melewati tenggat H-2 (otomatis failover):\n";
        foreach ($processedLogs as $log) {
            echo sprintf(
                "- %s | Tiket: %s (Kirim: %s) | %s | Kuota Dikembalikan: %s | Skor: %s\n",
                $log['allocation_code'],
                $log['ticket_code'],
                $log['delivery_date'],
                $log['primer_name'],
                $log['restored_qty'],
                $log['score_change']
            );
        }
    }
    exit(0);
}

// Output mode Browser / Admin Sekunder
$pageTitle = 'Audit Otomatis Tenggat H-2 Check-In';
require_once dirname(__DIR__) . '/includes/header.php';
?>
<div class="card">
  <div class="card-header">
    <h2 class="card-title">Hasil Eksekusi Cron: Pemeriksaan Tenggat H-<?= $deadlineHours ?> Jam</h2>
    <a href="<?= e(BASE_URL . '/sekunder/ticket_allocation.php') ?>" class="btn btn-secondary btn-sm">Ke Alokasi & Failover</a>
  </div>

  <?php if ($errorMessage !== ''): ?>
    <div class="alert alert-danger">Gagal menjalankan audit H-2: <?= e($errorMessage) ?></div>
  <?php elseif (empty($processedLogs)): ?>
    <div class="alert alert-success">
      Pengecekan selesai pada <strong><?= date('d M Y H:i:s') ?> WIB</strong>. Tidak ada alokasi pengiriman yang melewati batas waktu konfirmasi H-<?= $deadlineHours ?> jam.
    </div>
  <?php else: ?>
    <div class="alert alert-warning">
      Ditemukan <strong><?= count($processedLogs) ?> alokasi</strong> yang melewati batas waktu H-<?= $deadlineHours ?> jam. Status telah diubah menjadi <strong>DEFAULTED_H2</strong> dan kuota dikembalikan ke tiket terbuka.
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Kode Alokasi & Tiket</th>
            <th>Jadwal Kirim</th>
            <th>Koperasi Primer</th>
            <th>Komoditas & Kuota Dikembalikan</th>
            <th>Perubahan Skor Reputasi</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($processedLogs as $log): ?>
            <tr>
              <td>
                <strong><?= e($log['allocation_code']) ?></strong><br>
                <small style="color: var(--text-muted);"><?= e($log['ticket_code']) ?></small>
              </td>
              <td><?= e($log['delivery_date']) ?></td>
              <td><?= e($log['primer_name']) ?></td>
              <td>
                <?= e($log['product_name']) ?><br>
                <strong><?= e($log['restored_qty']) ?></strong>
              </td>
              <td><span class="badge badge-danger"><?= e($log['score_change']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>