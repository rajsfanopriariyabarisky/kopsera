<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Command Center Sekunder Garut';

// 1. Statistik Jaringan Koperasi Primer
$verifiedPrimersCount = getVerifiedPrimerCount($db);
$networkReady = isNetworkReadyForContracts($db);

$totalMembers = (int) $db->query("SELECT COALESCE(SUM(member_count), 0) FROM cooperatives WHERE type = 'PRIMER' AND verification_status = 'VERIFIED'")->fetchColumn();

// 2. Statistik Buyer & RFQ Aktif
$pendingBuyersCount = (int) $db->query("SELECT COUNT(*) FROM buyers WHERE verification_status = 'PENDING_VERIFICATION'")->fetchColumn();
$activeContractsCount = (int) $db->query("SELECT COUNT(*) FROM contracts WHERE status IN ('PRICE_LOCKED', 'WAITING_DP', 'ACTIVE')")->fetchColumn();
$draftRfqCount = (int) $db->query("SELECT COUNT(*) FROM contracts WHERE status IN ('DRAFT_RFQ', 'COUNTER_OFFER')")->fetchColumn();

// 3. Cek Circuit Breaker API Komoditas (> 24 jam tidak update)
$staleApiStmt = $db->prepare("
    SELECT sku, name, last_api_price, last_api_updated_at
    FROM products_catalog
    WHERE category_type = 'RAW_COMMODITY'
      AND is_active = 1
      AND (last_api_updated_at IS NULL OR last_api_updated_at < DATE_SUB(NOW(), INTERVAL :hours HOUR))
");
$staleApiStmt->execute([':hours' => API_STALE_HOURS]);
$staleApiProducts = $staleApiStmt->fetchAll();

// 4. Ringkasan 5 Koperasi Primer Garut
$primers = $db->query("
    SELECT
        c.id,
        c.coop_code,
        c.name,
        c.district,
        c.member_count,
        c.reliability_score,
        c.bank_account_number,
        c.verification_status,
        COUNT(ppc.id) AS total_products
    FROM cooperatives c
    LEFT JOIN primer_product_capabilities ppc ON ppc.primer_id = c.id AND ppc.is_active = 1
    WHERE c.type = 'PRIMER'
    GROUP BY c.id
    ORDER BY c.id ASC
")->fetchAll();

// 5. Tiket Permintaan Terbaru yang Butuh Moderasi / Persetujuan Sekunder
$recentTickets = $db->query("
    SELECT
        dt.id,
        dt.ticket_code,
        dt.delivery_date,
        dt.total_qty,
        dt.remaining_qty,
        dt.status,
        c.contract_number,
        c.contract_type,
        b.company_name AS buyer_name,
        p.name AS product_name,
        p.unit
    FROM demand_tickets dt
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE dt.status IN ('OPEN', 'PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER')
    ORDER BY dt.delivery_date ASC
    LIMIT 6
")->fetchAll();

// 6. Pengajuan Suplai Mandiri (Supply-Push) dari Primer yang Menunggu Alokasi
$pendingOffers = $db->query("
    SELECT
        spo.id,
        spo.offer_code,
        spo.offered_qty,
        spo.remaining_qty,
        spo.asking_unit_price,
        spo.ready_date,
        spo.status,
        coop.name AS primer_name,
        p.name AS product_name,
        p.unit
    FROM supply_push_offers spo
    INNER JOIN cooperatives coop ON spo.primer_id = coop.id
    INNER JOIN products_catalog p ON spo.product_id = p.id
    WHERE spo.status IN ('SUBMITTED', 'VERIFIED_OPEN', 'PARTIALLY_ASSIGNED')
    ORDER BY spo.ready_date ASC
    LIMIT 5
")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .split-2col {
    display: grid;
    grid-template-columns: 1.35fr 1fr;
    gap: 1.25rem;
  }
  .quick-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 0.6rem;
    margin-bottom: 1.25rem;
  }
  .score-bar-wrap {
    display: flex;
    align-items: center;
    gap: 0.5rem;
  }
  .score-track {
    width: 64px;
    height: 6px;
    background: var(--bg-subtle);
    border-radius: 999px;
    overflow: hidden;
  }
  .score-fill {
    height: 100%;
    background: var(--brand-primary);
  }
  @media (max-width: 1024px) {
    .split-2col {
      grid-template-columns: 1fr;
    }
  }
</style>

<?php if (isset($_GET['err']) && $_GET['err'] === 'unauthorized_area'): ?>
  <div class="alert alert-warning">
    Akses dialihkan: Area yang Anda buka khusus untuk role lain. Anda berada di panel operator pusat Koperasi Sekunder.
  </div>
<?php endif; ?>

<?php if (!$networkReady): ?>
  <div class="alert alert-danger">
    <strong>Kunci Operasional Aktif:</strong> Jumlah Koperasi Primer terverifikasi saat ini baru <?= $verifiedPrimersCount ?> dari minimal <?= MIN_VERIFIED_PRIMERS ?> entitas. Pembuatan kontrak komersial dikunci hingga syarat jaringan terpenuhi.
  </div>
<?php endif; ?>

<?php if (!empty($staleApiProducts)): ?>
  <div class="alert alert-warning">
    <strong>Circuit Breaker API Harga Komoditas:</strong> <?= count($staleApiProducts) ?> komoditas mentah belum diperbarui lebih dari <?= API_STALE_HOURS ?> jam. Auto-pricing ditahan sementara sampai harga diverifikasi di menu <a href="<?= e(BASE_URL . '/sekunder/catalog.php') ?>">Katalog & Harga API</a>.
  </div>
<?php endif; ?>

<div class="quick-actions">
  <a href="<?= e(BASE_URL . '/sekunder/rfq_contracts.php') ?>" class="btn btn-primary">Kelola RFQ & Kontrak (<?= $draftRfqCount ?> Baru)</a>
  <a href="<?= e(BASE_URL . '/sekunder/buyers.php') ?>" class="btn btn-secondary">Verifikasi Buyer (<?= $pendingBuyersCount ?> Pending)</a>
  <a href="<?= e(BASE_URL . '/sekunder/demand_tickets.php') ?>" class="btn btn-secondary">Moderasi Tiket & Kuota</a>
  <a href="<?= e(BASE_URL . '/sekunder/supply_offers.php') ?>" class="btn btn-secondary">Distribusi Suplai Primer</a>
</div>

<div class="stat-grid">
  <div class="stat-card">
    <div class="stat-label">Jaringan Koperasi Primer</div>
    <div class="stat-value"><?= $verifiedPrimersCount ?> Entitas</div>
    <div class="stat-foot">Total <?= number_format($totalMembers, 0, ',', '.') ?> petani & peternak binaan</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">RFQ Masuk & Negosiasi</div>
    <div class="stat-value"><?= $draftRfqCount ?> Permintaan</div>
    <div class="stat-foot">Menunggu penetapan fee & Price Lock</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Kontrak & Order Aktif</div>
    <div class="stat-value"><?= $activeContractsCount ?> Transaksi</div>
    <div class="stat-foot">Skema Beli Putus & Kontrak Terjadwal</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Antrean Verifikasi KYB Buyer</div>
    <div class="stat-value"><?= $pendingBuyersCount ?> Perusahaan</div>
    <div class="stat-foot">Wajib verifikasi legalitas & plafon kredit</div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Status Operasional Jaringan Primer Kabupaten Garut</h2>
    <a href="<?= e(BASE_URL . '/sekunder/primers.php') ?>" class="btn btn-secondary btn-sm">Detail & Rekening Kliring</a>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Kode</th>
          <th>Nama Koperasi Primer</th>
          <th>Kecamatan</th>
          <th>Anggota</th>
          <th>Produk Aktif</th>
          <th>Rekening Kliring</th>
          <th>Skor Reputasi</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($primers as $pr): ?>
          <?php $score = (float) $pr['reliability_score']; ?>
          <tr>
            <td><strong><?= e($pr['coop_code']) ?></strong></td>
            <td><?= e($pr['name']) ?></td>
            <td><?= e($pr['district']) ?></td>
            <td><?= number_format((int) $pr['member_count'], 0, ',', '.') ?> org</td>
            <td><?= (int) $pr['total_products'] ?> item</td>
            <td>
              <?php if (!empty($pr['bank_account_number'])): ?>
                <span class="badge badge-success">Lengkap</span>
              <?php else: ?>
                <span class="badge badge-warning">Belum Diisi</span>
              <?php endif; ?>
            </td>
            <td>
              <div class="score-bar-wrap">
                <div class="score-track">
                  <div class="score-fill" style="width: <?= min(100, max(0, $score)) ?>%;"></div>
                </div>
                <span><?= number_format($score, 0) ?></span>
              </div>
            </td>
            <td>
              <?php if ($pr['verification_status'] === 'VERIFIED'): ?>
                <span class="badge badge-success">VERIFIED</span>
              <?php elseif ($pr['verification_status'] === 'PENDING'): ?>
                <span class="badge badge-warning">PENDING</span>
              <?php else: ?>
                <span class="badge badge-danger">SUSPENDED</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="split-2col">
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Tiket Permintaan & Alokasi Berjalan</h2>
      <a href="<?= e(BASE_URL . '/sekunder/demand_tickets.php') ?>" class="btn btn-secondary btn-sm">Buka Panel Tiket</a>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Tiket / Kontrak</th>
            <th>Buyer & Komoditas</th>
            <th>Sisa Kuota</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($recentTickets)): ?>
            <tr>
              <td colspan="4" style="color: var(--text-muted); text-align: center;">Belum ada tiket permintaan aktif.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($recentTickets as $tk): ?>
              <tr>
                <td>
                  <strong><?= e($tk['ticket_code']) ?></strong><br>
                  <small style="color: var(--text-muted);">Kirim: <?= e($tk['delivery_date']) ?></small>
                </td>
                <td>
                  <?= e($tk['buyer_name']) ?><br>
                  <small style="color: var(--text-secondary);"><?= e($tk['product_name']) ?></small>
                </td>
                <td>
                  <?= number_format((float) $tk['remaining_qty'], 0, ',', '.') ?> / <?= number_format((float) $tk['total_qty'], 0, ',', '.') ?> <?= e($tk['unit']) ?>
                </td>
                <td><span class="badge badge-info"><?= e($tk['status']) ?></span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Pengajuan Kapasitas Suplai Primer</h2>
      <a href="<?= e(BASE_URL . '/sekunder/supply_offers.php') ?>" class="btn btn-secondary btn-sm">Distribusi Suplai</a>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Kode / Primer</th>
            <th>Komoditas</th>
            <th>Sisa Sanggup</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($pendingOffers)): ?>
            <tr>
              <td colspan="4" style="color: var(--text-muted); text-align: center;">Belum ada pengajuan suplai mandiri dari Primer.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($pendingOffers as $of): ?>
              <tr>
                <td>
                  <strong><?= e($of['offer_code']) ?></strong><br>
                  <small style="color: var(--text-muted);"><?= e($of['primer_name']) ?></small>
                </td>
                <td><?= e($of['product_name']) ?></td>
                <td><?= number_format((float) $of['remaining_qty'], 0, ',', '.') ?> <?= e($of['unit']) ?></td>
                <td><span class="badge badge-warning"><?= e($of['status']) ?></span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>