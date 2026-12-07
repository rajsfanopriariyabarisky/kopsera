<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_BUYER]);
$buyerId = (int) $currentUser['buyer_id'];
$pageTitle = 'Dashboard Pengadaan B2B Buyer';

$isVerified = (($currentUser['buyer_status'] ?? '') === 'VERIFIED');
$isTier2 = (($currentUser['buyer_tier'] ?? '') === 'TIER_2_TOP');
$creditLimit = (float) ($currentUser['credit_limit'] ?? 0);
$currentExposure = (float) ($currentUser['current_exposure'] ?? 0);
$availableCredit = max(0.0, $creditLimit - $currentExposure);

// 1. Statistik Kontrak & RFQ Buyer
$contractStatsStmt = $db->prepare("
    SELECT
        COUNT(CASE WHEN status IN ('DRAFT_RFQ', 'COUNTER_OFFER') THEN 1 END) AS pending_rfq,
        COUNT(CASE WHEN status IN ('PRICE_LOCKED', 'WAITING_DP', 'ACTIVE') THEN 1 END) AS active_contracts,
        COUNT(CASE WHEN status = 'COMPLETED' THEN 1 END) AS completed_contracts
    FROM contracts
    WHERE buyer_id = :bid
");
$contractStatsStmt->execute([':bid' => $buyerId]);
$contractStats = $contractStatsStmt->fetch();

// 2. Statistik Tagihan (Invoice) Buyer
$invStatsStmt = $db->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN i.payment_status IN ('UNPAID', 'OVERDUE') THEN i.gross_amount ELSE 0 END), 0) AS unpaid_total,
        COUNT(CASE WHEN i.payment_status IN ('UNPAID', 'OVERDUE') THEN 1 END) AS unpaid_count,
        COALESCE(SUM(CASE WHEN i.payment_status = 'VERIFICATION_PENDING' THEN i.gross_amount ELSE 0 END), 0) AS verifying_total
    FROM invoices i
    INNER JOIN contracts c ON i.contract_id = c.id
    WHERE c.buyer_id = :bid
");
$invStatsStmt->execute([':bid' => $buyerId]);
$invStats = $invStatsStmt->fetch();

// 3. Daftar RFQ & Kontrak Terbaru
$recentContractsStmt = $db->prepare("
    SELECT
        c.id,
        c.contract_number,
        c.contract_type,
        c.selected_grade,
        c.total_qty,
        c.locked_buyer_unit_price,
        c.start_date,
        c.end_date,
        c.status,
        p.name AS product_name,
        p.unit
    FROM contracts c
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE c.buyer_id = :bid
    ORDER BY c.created_at DESC
    LIMIT 6
");
$recentContractsStmt->execute([':bid' => $buyerId]);
$recentContracts = $recentContractsStmt->fetchAll();

// 4. Tagihan Aktif & BAST Menunggu Konfirmasi
$unpaidInvoicesStmt = $db->prepare("
    SELECT
        i.id,
        i.invoice_number,
        i.invoice_type,
        i.gross_amount,
        i.due_date,
        i.payment_status,
        c.contract_number
    FROM invoices i
    INNER JOIN contracts c ON i.contract_id = c.id
    WHERE c.buyer_id = :bid
      AND i.payment_status IN ('UNPAID', 'VERIFICATION_PENDING', 'OVERDUE')
    ORDER BY i.due_date ASC
    LIMIT 5
");
$unpaidInvoicesStmt->execute([':bid' => $buyerId]);
$unpaidInvoices = $unpaidInvoicesStmt->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .split-2col {
    display: grid;
    grid-template-columns: 1.25fr 1fr;
    gap: 1.25rem;
  }
  .action-strip {
    display: flex;
    flex-wrap: wrap;
    gap: 0.65rem;
    margin-bottom: 1.25rem;
  }
  @media (max-width: 1024px) {
    .split-2col {
      grid-template-columns: 1fr;
    }
  }
</style>

<?php if (isset($_GET['err']) && $_GET['err'] === 'kyb_pending'): ?>
  <div class="alert alert-warning">
    <strong>Pengajuan RFQ Belum Dibuka:</strong> Dokumen legalitas perusahaan Anda (NPWP & NIB) masih dalam proses verifikasi KYB oleh Koperasi Sekunder Kabupaten Garut.
  </div>
<?php elseif (isset($_GET['err']) && $_GET['err'] === 'unauthorized_area'): ?>
  <div class="alert alert-warning">
    Akses dialihkan: Halaman tersebut khusus untuk pengelola koperasi. Anda berada di portal Buyer B2B.
  </div>
<?php endif; ?>

<?php if (!$isVerified): ?>
  <div class="alert alert-warning">
    <strong>Status Akun: Menunggu Verifikasi KYB.</strong> Tim Koperasi Sekunder sedang meninjau NPWP, NIB, dan alamat titik bongkar perusahaan Anda. Setelah disetujui, tombol pengajuan permintaan (RFQ) akan otomatis aktif.
  </div>
<?php endif; ?>

<div class="action-strip">
  <?php if ($isVerified): ?>
    <a href="<?= e(BASE_URL . '/buyer/create_rfq.php') ?>" class="btn btn-primary">+ Ajukan Permintaan (RFQ)</a>
  <?php else: ?>
    <button type="button" class="btn btn-primary" disabled>+ Ajukan Permintaan (Menunggu KYB)</button>
  <?php endif; ?>
  <a href="<?= e(BASE_URL . '/buyer/contracts.php') ?>" class="btn btn-secondary">Kontrak & Penerimaan BAST</a>
  <a href="<?= e(BASE_URL . '/buyer/invoices.php') ?>" class="btn btn-secondary">Tagihan & Bukti Bayar (<?= (int) ($invStats['unpaid_count'] ?? 0) ?>)</a>
</div>

<div class="stat-grid">
  <div class="stat-card">
    <div class="stat-label">Skema Pembayaran Perusahaan</div>
    <div class="stat-value" style="font-size: 1.15rem;">
      <?= $isTier2 ? 'Tier 2 — TOP ' . (int) $currentUser['top_days'] . ' Hari' : 'Tier 1 — CBD / DP ' . number_format((float) $currentUser['min_dp_pct'], 0) . '%' ?>
    </div>
    <div class="stat-foot">Kode Mitra: <?= e($currentUser['buyer_masked_code']) ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-label"><?= $isTier2 ? 'Sisa Plafon Kredit Tersedia' : 'Ketentuan Uang Muka (DP)' ?></div>
    <div class="stat-value" style="color: var(--brand-primary); font-size: 1.25rem;">
      <?= $isTier2 ? formatRupiah($availableCredit) : 'Min. ' . number_format((float) $currentUser['min_dp_pct'], 0) . '% Sebelum Kirim' ?>
    </div>
    <div class="stat-foot">
      <?= $isTier2 ? 'Plafon total: ' . formatRupiah($creditLimit) : 'Pelunasan sisa setelah BAST terbit' ?>
    </div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Kontrak & RFQ Berjalan</div>
    <div class="stat-value"><?= (int) ($contractStats['active_contracts'] ?? 0) ?> Aktif</div>
    <div class="stat-foot"><?= (int) ($contractStats['pending_rfq'] ?? 0) ?> menunggu penawaran harga Sekunder</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Tagihan Belum Dibayar</div>
    <div class="stat-value" style="color: <?= (float) ($invStats['unpaid_total'] ?? 0) > 0 ? 'var(--danger-text)' : 'var(--text-primary)' ?>; font-size: 1.25rem;">
      <?= formatRupiah($invStats['unpaid_total'] ?? 0) ?>
    </div>
    <div class="stat-foot">Dalam verifikasi mutasi: <?= formatRupiah($invStats['verifying_total'] ?? 0) ?></div>
  </div>
</div>

<div class="split-2col">
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Pengajuan RFQ & Kontrak Pasokan Terbaru</h2>
      <a href="<?= e(BASE_URL . '/buyer/contracts.php') ?>" class="btn btn-secondary btn-sm">Semua Kontrak</a>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>No. Dokumen & Skema</th>
            <th>Komoditas</th>
            <th>Volume</th>
            <th>Harga Satuan</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($recentContracts)): ?>
            <tr>
              <td colspan="5" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
                Belum ada riwayat pengajuan pengadaan. Mulai dengan membuat RFQ baru.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($recentContracts as $ct): ?>
              <tr>
                <td>
                  <strong><?= e($ct['contract_number']) ?></strong><br>
                  <small style="color: var(--text-muted);">Skema <?= e($ct['contract_type']) ?></small>
                </td>
                <td>
                  <?= e($ct['product_name']) ?><br>
                  <small style="color: var(--text-secondary);">Grade: <?= e($ct['selected_grade']) ?></small>
                </td>
                <td><strong><?= number_format((float) $ct['total_qty'], 0, ',', '.') ?> <?= e($ct['unit']) ?></strong></td>
                <td><?= formatRupiah($ct['locked_buyer_unit_price']) ?></td>
                <td><span class="badge badge-info"><?= e($ct['status']) ?></span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Tagihan Menunggu Pembayaran</h2>
      <a href="<?= e(BASE_URL . '/buyer/invoices.php') ?>" class="btn btn-secondary btn-sm">Kelola Tagihan</a>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>No. Invoice</th>
            <th>Nominal</th>
            <th>Jatuh Tempo</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($unpaidInvoices)): ?>
            <tr>
              <td colspan="4" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
                Tidak ada tagihan tertunggak saat ini.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($unpaidInvoices as $inv): ?>
              <tr>
                <td>
                  <strong><?= e($inv['invoice_number']) ?></strong><br>
                  <small style="color: var(--text-muted);"><?= e($inv['invoice_type']) ?></small>
                </td>
                <td><strong><?= formatRupiah($inv['gross_amount']) ?></strong></td>
                <td><?= e($inv['due_date']) ?></td>
                <td>
                  <span class="badge <?= $inv['payment_status'] === 'VERIFICATION_PENDING' ? 'badge-warning' : 'badge-danger' ?>">
                    <?= e($inv['payment_status']) ?>
                  </span>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>