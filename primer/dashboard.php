<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Dashboard Koperasi Primer';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
if ($primerId <= 0) {
    throw new RuntimeException('Akun pengguna tidak terhubung dengan Koperasi Primer.');
}

// 1. Profil & Skor Reputasi Koperasi Primer
$coopStmt = $db->prepare("SELECT * FROM cooperatives WHERE id = :id AND type = 'PRIMER' LIMIT 1");
$coopStmt->execute([':id' => $primerId]);
$coop = $coopStmt->fetch();
if (!$coop) {
    throw new RuntimeException('Data Koperasi Primer tidak ditemukan.');
}

$score = (float) $coop['reliability_score'];
$hasBank = !empty($coop['bank_account_number']);

// 2. Ringkasan Metrik Operasional Primer
$capStmt = $db->prepare("SELECT COUNT(*) FROM primer_product_capabilities WHERE primer_id = :pid AND is_active = 1");
$capStmt->execute([':pid' => $primerId]);
$activeCapsCount = (int) $capStmt->fetchColumn();

$batchStmt = $db->prepare("
    SELECT
        COUNT(*) AS batch_count,
        COALESCE(SUM(available_qty), 0) AS total_available
    FROM primer_inventory_batches
    WHERE primer_id = :pid AND status = 'AVAILABLE'
");
$batchStmt->execute([':pid' => $primerId]);
$batchSummary = $batchStmt->fetch();

$allocCountStmt = $db->prepare("
    SELECT COUNT(*)
    FROM demand_allocations
    WHERE primer_id = :pid
      AND status IN ('LOCKED_BY_PRIMER', 'STANDBY_QUEUE', 'APPROVED_BY_SEKUNDER', 'DISPATCHED')
");
$allocCountStmt->execute([':pid' => $primerId]);
$activeAllocCount = (int) $allocCountStmt->fetchColumn();

$payoutStmt = $db->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN disbursement_status = 'TRANSFERRED' THEN net_amount ELSE 0 END), 0) AS disbursed_total,
        COALESCE(SUM(CASE WHEN disbursement_status IN ('PENDING_TRANSFER', 'PENDING_BANK_DATA') THEN net_amount ELSE 0 END), 0) AS pending_total
    FROM settlement_ledgers
    WHERE cooperative_id = :pid AND recipient_type = 'PRIMER_NET'
");
$payoutStmt->execute([':pid' => $primerId]);
$payoutSummary = $payoutStmt->fetch();

// 3. Tiket Permintaan Terbuka yang Cocok dengan Kapabilitas Primer (Identitas Buyer Disamarkan)
$ticketsStmt = $db->prepare("
    SELECT
        dt.id,
        dt.ticket_code,
        dt.termin_number,
        dt.delivery_date,
        dt.delivery_mode,
        dt.total_qty,
        dt.remaining_qty,
        dt.primer_unit_price,
        dt.status,
        c.contract_number,
        c.contract_type,
        c.selected_grade,
        b.masked_code AS buyer_masked_code,
        b.business_sector,
        p.name AS product_name,
        p.unit
    FROM demand_tickets dt
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    INNER JOIN primer_product_capabilities ppc
        ON ppc.product_id = c.product_id
       AND ppc.primer_id = :pid
       AND ppc.is_active = 1
    WHERE dt.status IN ('OPEN', 'PARTIALLY_ALLOCATED')
      AND dt.remaining_qty > 0
      AND c.status IN ('WAITING_DP', 'ACTIVE', 'PRICE_LOCKED')
    ORDER BY dt.delivery_date ASC
    LIMIT 6
");
$ticketsStmt->execute([':pid' => $primerId]);
$matchingTickets = $ticketsStmt->fetchAll();

// 4. Jadwal Alokasi & Konfirmasi H-2 Terdekat
$deliveriesStmt = $db->prepare("
    SELECT
        da.id,
        da.allocation_lot_code,
        da.committed_qty,
        da.h2_checkin_status,
        da.h2_checkin_at,
        da.status,
        dt.ticket_code,
        dt.delivery_date,
        dt.delivery_mode,
        c.selected_grade,
        p.name AS product_name,
        p.unit
    FROM demand_allocations da
    INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE da.primer_id = :pid
      AND da.status IN ('LOCKED_BY_PRIMER', 'STANDBY_QUEUE', 'APPROVED_BY_SEKUNDER', 'DISPATCHED')
    ORDER BY dt.delivery_date ASC
    LIMIT 6
");
$deliveriesStmt->execute([':pid' => $primerId]);
$upcomingDeliveries = $deliveriesStmt->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .primer-split {
    display: grid;
    grid-template-columns: 1.2fr 1fr;
    gap: 1.25rem;
  }
  .quick-bar {
    display: flex;
    flex-wrap: wrap;
    gap: 0.6rem;
    margin-bottom: 1.25rem;
  }
  @media (max-width: 1024px) {
    .primer-split {
      grid-template-columns: 1fr;
    }
  }
</style>

<?php if (isset($_GET['err']) && $_GET['err'] === 'unauthorized_area'): ?>
  <div class="alert alert-warning">
    Akses dialihkan: Anda masuk sebagai <strong><?= e($coop['name']) ?></strong> (Portal Koperasi Primer).
  </div>
<?php endif; ?>

<?php if (!$hasBank): ?>
  <div class="alert alert-warning">
    <strong>Rekening Kliring Belum Tercatat:</strong> Pencairan hasil BAST akan tertahan otomatis (<code>PENDING_BANK_DATA</code>) hingga nomor rekening resmi badan hukum koperasi didaftarkan melalui Koperasi Sekunder.
  </div>
<?php endif; ?>

<?php if ($score < 75): ?>
  <div class="alert alert-danger">
    <strong>Pembatasan Kuota Aktif (Skor Reputasi <?= number_format($score, 0) ?>/100):</strong> Karena skor keandalan di bawah 75, klaim kuota per tiket dibatasi maksimal 20% hingga performa pengiriman kembali pulih.
  </div>
<?php endif; ?>

<div class="quick-bar">
  <a href="<?= e(BASE_URL . '/primer/market_tickets.php') ?>" class="btn btn-primary">Bursa Tiket Permintaan (<?= count($matchingTickets) ?> Cocok)</a>
  <a href="<?= e(BASE_URL . '/primer/inventory_batches.php') ?>" class="btn btn-secondary">Catat Batch Panen / Stok</a>
  <a href="<?= e(BASE_URL . '/primer/supply_push.php') ?>" class="btn btn-secondary">Ajukan Kapasitas Suplai</a>
  <a href="<?= e(BASE_URL . '/primer/deliveries.php') ?>" class="btn btn-secondary">Konfirmasi H-2 &amp; Pengiriman</a>
</div>

<div class="stat-grid">
  <div class="stat-card">
    <div class="stat-label">Skor Keandalan Koperasi</div>
    <div class="stat-value"><?= number_format($score, 0) ?> / 100</div>
    <div class="stat-foot"><?= number_format((int) $coop['member_count'], 0, ',', '.') ?> anggota &bull; Kec. <?= e($coop['district']) ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Kapabilitas &amp; Batch Stok</div>
    <div class="stat-value"><?= (int) ($batchSummary['batch_count'] ?? 0) ?> Batch</div>
    <div class="stat-foot"><?= $activeCapsCount ?> komoditas aktif &bull; Stok siap: <?= number_format((float) ($batchSummary['total_available'] ?? 0), 0, ',', '.') ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Alokasi Pengiriman Aktif</div>
    <div class="stat-value"><?= $activeAllocCount ?> Lot</div>
    <div class="stat-foot">Wajib konfirmasi kesiapan maksimal H-2</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Dana Bersih Cair (BAST)</div>
    <div class="stat-value" style="color: var(--brand-primary);"><?= formatRupiah($payoutSummary['disbursed_total'] ?? 0) ?></div>
    <div class="stat-foot">Menunggu transfer: <?= formatRupiah($payoutSummary['pending_total'] ?? 0) ?></div>
  </div>
</div>

<div class="primer-split">
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Tiket Permintaan Terbuka (Sesuai Kapabilitas)</h2>
      <a href="<?= e(BASE_URL . '/primer/market_tickets.php') ?>" class="btn btn-secondary btn-sm">Lihat Bursa</a>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Tiket &amp; Buyer</th>
            <th>Komoditas</th>
            <th>Sisa Kuota</th>
            <th>Harga Bersih</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($matchingTickets)): ?>
            <tr>
              <td colspan="4" style="text-align: center; color: var(--text-muted); padding: 1.25rem;">
                Belum ada tiket permintaan terbuka yang sesuai dengan katalog kapabilitas Anda.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($matchingTickets as $tk): ?>
              <tr>
                <td>
                  <strong><?= e($tk['ticket_code']) ?></strong><br>
                  <span class="badge badge-neutral"><?= e($tk['buyer_masked_code']) ?></span>
                </td>
                <td>
                  <?= e($tk['product_name']) ?><br>
                  <small style="color: var(--text-muted);">Grade: <?= e($tk['selected_grade']) ?> &bull; Kirim: <?= e($tk['delivery_date']) ?></small>
                </td>
                <td>
                  <strong><?= number_format((float) $tk['remaining_qty'], 0, ',', '.') ?> <?= e($tk['unit']) ?></strong>
                </td>
                <td>
                  <strong style="color: var(--brand-primary);"><?= formatRupiah($tk['primer_unit_price']) ?></strong>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Jadwal Alokasi &amp; Check-In H-2</h2>
      <a href="<?= e(BASE_URL . '/primer/deliveries.php') ?>" class="btn btn-secondary btn-sm">Kelola Kirim</a>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Kode Lot</th>
            <th>Volume</th>
            <th>Status H-2</th>
            <th>Status Lot</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($upcomingDeliveries)): ?>
            <tr>
              <td colspan="4" style="text-align: center; color: var(--text-muted); padding: 1.25rem;">
                Belum ada alokasi pengiriman aktif.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($upcomingDeliveries as $dl): ?>
              <tr>
                <td>
                  <strong><?= e($dl['allocation_lot_code']) ?></strong><br>
                  <small style="color: var(--text-muted);"><?= e($dl['product_name']) ?> (<?= e($dl['delivery_date']) ?>)</small>
                </td>
                <td><?= number_format((float) $dl['committed_qty'], 0, ',', '.') ?> <?= e($dl['unit']) ?></td>
                <td>
                  <?php if ($dl['h2_checkin_status'] === 'CONFIRMED'): ?>
                    <span class="badge badge-success">CONFIRMED</span>
                  <?php elseif ($dl['h2_checkin_status'] === 'DEFAULTED'): ?>
                    <span class="badge badge-danger">DEFAULTED</span>
                  <?php else: ?>
                    <span class="badge badge-warning">PENDING H-2</span>
                  <?php endif; ?>
                </td>
                <td><span class="badge badge-info"><?= e($dl['status']) ?></span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>