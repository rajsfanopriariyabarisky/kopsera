<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Ajukan Kapasitas Suplai Mandiri (Supply-Push)';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
if ($primerId <= 0) {
    throw new RuntimeException('Akun pengguna tidak terhubung dengan Koperasi Primer.');
}

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'create_offer') {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $offeredQty = round((float) ($_POST['offered_qty'] ?? 0), 2);
            $askingPrice = round((float) ($_POST['asking_unit_price'] ?? 0), 2);
            $readyDate = trim($_POST['ready_date'] ?? '');
            $notes = trim($_POST['notes'] ?? '');

            if ($batchId <= 0 || $offeredQty <= 0 || $askingPrice <= 0 || $readyDate === '') {
                throw new RuntimeException('Batch stok, volume penawaran, harga harapan, dan tanggal siap kirim wajib diisi.');
            }

            $db->beginTransaction();

            $bStmt = $db->prepare("
                SELECT * FROM primer_inventory_batches
                WHERE id = :bid AND primer_id = :pid AND status = 'AVAILABLE'
                FOR UPDATE
            ");
            $bStmt->execute([':bid' => $batchId, ':pid' => $primerId]);
            $batch = $bStmt->fetch();

            if (!$batch) {
                throw new RuntimeException('Batch stok anggota tidak ditemukan atau tidak tersedia.');
            }
            if ($offeredQty > (float) $batch['available_qty']) {
                throw new RuntimeException('Volume penawaran melebihi stok tersedia pada batch (' . number_format((float) $batch['available_qty'], 2, ',', '.') . ').');
            }

            // Kunci stok batch ke reserved_qty
            $db->prepare("
                UPDATE primer_inventory_batches
                SET available_qty = available_qty - :q1,
                    reserved_qty = reserved_qty + :q2
                WHERE id = :bid
            ")->execute([
                ':q1'  => $offeredQty,
                ':q2'  => $offeredQty,
                ':bid' => $batchId,
            ]);

            $offerCode = 'OFR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $ins = $db->prepare("
                INSERT INTO supply_push_offers (
                    offer_code, primer_id, batch_id, product_id, grade_label,
                    offered_qty, remaining_qty, asking_unit_price, ready_date, notes, status
                ) VALUES (
                    :ocode, :pid, :bid, :prod_id, :grade,
                    :oqty, :rqty, :price, :rdate, :notes, 'SUBMITTED'
                )
            ");
            $ins->execute([
                ':ocode'   => $offerCode,
                ':pid'     => $primerId,
                ':bid'     => $batchId,
                ':prod_id' => (int) $batch['product_id'],
                ':grade'   => $batch['grade_label'],
                ':oqty'    => $offeredQty,
                ':rqty'    => $offeredQty,
                ':price'   => $askingPrice,
                ':rdate'   => $readyDate,
                ':notes'   => $notes !== '' ? $notes : null,
            ]);
            $newOfferId = (int) $db->lastInsertId();

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'supply_push_offers',
                $newOfferId,
                'PRIMER_SUBMIT_SUPPLY_PUSH',
                null,
                [
                    'offer_code'        => $offerCode,
                    'batch_code'        => $batch['batch_code'],
                    'offered_qty'       => $offeredQty,
                    'asking_unit_price' => $askingPrice,
                ],
                'Pengajuan kapasitas suplai mandiri (Supply-Push) dari Koperasi Primer.'
            );

            $db->commit();
            $flashSuccess = 'Penawaran suplai ' . $offerCode . ' berhasil dikirim ke Koperasi Sekunder untuk dipasangkan dengan Buyer.';
        } elseif ($action === 'cancel_offer') {
            $offerId = (int) ($_POST['offer_id'] ?? 0);
            if ($offerId <= 0) {
                throw new RuntimeException('Data penawaran suplai tidak valid.');
            }

            $db->beginTransaction();

            $oStmt = $db->prepare("
                SELECT * FROM supply_push_offers
                WHERE id = :oid AND primer_id = :pid
                FOR UPDATE
            ");
            $oStmt->execute([':oid' => $offerId, ':pid' => $primerId]);
            $offer = $oStmt->fetch();

            if (!$offer || !in_array($offer['status'], ['SUBMITTED', 'VERIFIED_OPEN'], true)) {
                throw new RuntimeException('Penawaran suplai tidak dapat dibatalkan karena sudah dialokasikan atau sudah dibatalkan.');
            }

            $rem = (float) $offer['remaining_qty'];
            if ($rem > 0) {
                $db->prepare("
                    UPDATE primer_inventory_batches
                    SET available_qty = available_qty + :q1,
                        reserved_qty = GREATEST(0, reserved_qty - :q2)
                    WHERE id = :bid
                ")->execute([
                    ':q1'  => $rem,
                    ':q2'  => $rem,
                    ':bid' => (int) $offer['batch_id'],
                ]);
            }

            $db->prepare("UPDATE supply_push_offers SET remaining_qty = 0, status = 'CANCELLED' WHERE id = :oid")
               ->execute([':oid' => $offerId]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'supply_push_offers',
                $offerId,
                'PRIMER_CANCEL_SUPPLY_PUSH',
                ['status' => $offer['status']],
                ['status' => 'CANCELLED', 'restored_qty' => $rem],
                'Pembatalan sisa penawaran suplai mandiri oleh Koperasi Primer.'
            );

            $db->commit();
            $flashSuccess = 'Penawaran suplai ' . $offer['offer_code'] . ' dibatalkan dan sisa stok dikembalikan ke batch.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$batchesStmt = $db->prepare("
    SELECT
        pib.*,
        p.name AS product_name,
        p.unit
    FROM primer_inventory_batches pib
    INNER JOIN products_catalog p ON pib.product_id = p.id
    WHERE pib.primer_id = :pid AND pib.status = 'AVAILABLE' AND pib.available_qty > 0
    ORDER BY pib.production_date ASC
");
$batchesStmt->execute([':pid' => $primerId]);
$batches = $batchesStmt->fetchAll();

$offersStmt = $db->prepare("
    SELECT
        spo.*,
        p.name AS product_name,
        p.unit,
        pib.batch_code,
        pib.source_member_name
    FROM supply_push_offers spo
    INNER JOIN products_catalog p ON spo.product_id = p.id
    INNER JOIN primer_inventory_batches pib ON spo.batch_id = pib.id
    WHERE spo.primer_id = :pid
    ORDER BY spo.created_at DESC
");
$offersStmt->execute([':pid' => $primerId]);
$offers = $offersStmt->fetchAll();

// Hitung Ringkasan KPI Supply-Push
$activeOfferCount = 0;
$totalRemainingOfferQty = 0.0;
$totalAbsorbedQty = 0.0;
$totalActiveOfferValue = 0.0;
$totalReadyBatchQty = 0.0;

foreach ($batches as $bItem) {
    $totalReadyBatchQty += (float) ($bItem['available_qty'] ?? 0);
}

foreach ($offers as $oItem) {
    $st = (string) ($oItem['status'] ?? '');
    $offQty = (float) ($oItem['offered_qty'] ?? 0);
    $remQty = (float) ($oItem['remaining_qty'] ?? 0);
    $price = (float) ($oItem['asking_unit_price'] ?? 0);

    if (in_array($st, ['SUBMITTED', 'VERIFIED_OPEN'], true)) {
        $activeOfferCount++;
        $totalRemainingOfferQty += $remQty;
        $totalActiveOfferValue += ($remQty * $price);
    }
    if ($st !== 'CANCELLED') {
        $totalAbsorbedQty += max(0.0, round($offQty - $remQty, 2));
    }
}

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  :root {
    --kp-forest-950: #0a140e;
    --kp-forest-900: #0f1d14;
    --kp-forest-800: #162b1e;
    --kp-forest-700: #1f3d2b;
    --kp-lime: #b8dc72;
    --kp-lime-bright: #ccf085;
    --kp-lime-soft: rgba(184, 220, 114, 0.16);
    --kp-canvas: #f5f7f5;
    --kp-surface: #ffffff;
    --kp-subtle: #f4f7f5;
    --kp-border: #e1e8e3;
    --kp-border-strong: #c8d4cc;
    --kp-text-main: #101b14;
    --kp-text-sub: #47584d;
    --kp-text-muted: #6f8075;
  }

  /* Sinkronisasi Shell & Sidebar Dark Green + Clean White */
  body {
    background-color: var(--kp-canvas);
    color: var(--kp-text-main);
  }

  .sidebar {
    background: linear-gradient(180deg, var(--kp-forest-900) 0%, var(--kp-forest-950) 100%);
    border-right: 1px solid rgba(255, 255, 255, 0.08);
    color: #f4f7f4;
  }

  .sidebar-brand {
    background: rgba(255, 255, 255, 0.02);
    border-bottom-color: rgba(255, 255, 255, 0.08);
  }

  .brand-mark {
    background: linear-gradient(135deg, var(--kp-lime) 0%, #7cb832 100%);
    color: var(--kp-forest-950);
    box-shadow: 0 4px 12px rgba(184, 220, 114, 0.25);
  }

  .brand-title { color: #ffffff; }
  .brand-sub { color: #96ab9d; }

  .sidebar-role-box {
    background: rgba(184, 220, 114, 0.09);
    border-color: rgba(184, 220, 114, 0.24);
  }

  .sidebar-role-tag {
    background: var(--kp-lime);
    color: var(--kp-forest-950);
  }

  .sidebar-entity-name { color: #f3f7f4; }
  .nav-section-label { color: #7d9485; }

  .nav-link {
    color: #c5d4c9;
    border-left: 3px solid transparent;
  }

  .nav-link:hover {
    background: rgba(255, 255, 255, 0.07);
    color: #ffffff;
  }

  .nav-link.active {
    background: var(--kp-lime-soft);
    color: var(--kp-lime);
    border-left-color: var(--kp-lime);
    box-shadow: none;
  }

  .sidebar-footer {
    background: rgba(0, 0, 0, 0.18);
    border-top-color: rgba(255, 255, 255, 0.08);
  }

  .sidebar-footer .btn,
  .sidebar-footer a {
    background: rgba(255, 255, 255, 0.07);
    border-color: rgba(255, 255, 255, 0.16);
    color: #ffffff;
  }

  .sidebar-footer .btn:hover,
  .sidebar-footer a:hover {
    background: rgba(220, 38, 38, 0.22);
    border-color: rgba(248, 113, 113, 0.45);
    color: #fecaca;
  }

  .topbar {
    background: rgba(255, 255, 255, 0.96);
    border-bottom-color: var(--kp-border);
  }

  .page-heading {
    color: var(--kp-forest-900);
    font-weight: 800;
  }

  .user-pill {
    background: #f1f5f2;
    border-color: var(--kp-border);
    color: var(--kp-forest-900);
    white-space: nowrap;
  }

  /* Tombol & Badge Anti-Potong */
  .btn-primary {
    background: var(--kp-forest-800);
    border-color: var(--kp-forest-800);
    color: #ffffff;
    font-weight: 700;
    border-radius: 10px;
    white-space: nowrap;
  }

  .btn-primary:hover:not(:disabled) {
    background: var(--kp-forest-900);
  }

  .btn-secondary {
    background: #ffffff;
    border-color: var(--kp-border-strong);
    color: var(--kp-forest-900);
    font-weight: 700;
    border-radius: 10px;
    white-space: nowrap;
  }

  .btn-secondary:hover:not(:disabled) {
    background: #ecf4ee;
    border-color: var(--kp-forest-800);
  }

  .btn-danger {
    border-radius: 10px;
    font-weight: 700;
    white-space: nowrap;
  }

  .badge {
    white-space: nowrap;
    flex-shrink: 0;
  }

  /* KPI Strip */
  .sp-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .sp-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .sp-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .sp-kpi-card.is-lime::after {
    background: var(--kp-lime);
  }

  .sp-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .sp-kpi-val {
    font-size: 1.26rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .sp-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
  }

  /* Card & Panduan Alur Supply-Push */
  .card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.35rem 1.45rem;
    margin-bottom: 1.35rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
  }

  .card-title {
    color: var(--kp-forest-900);
    font-weight: 800;
  }

  .card-subtitle {
    font-size: 0.8rem;
    color: var(--kp-text-muted);
    margin-top: 0.18rem;
  }

  .sp-steps-row {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.85rem;
    margin-top: 0.95rem;
  }

  .sp-step-item {
    display: flex;
    align-items: flex-start;
    gap: 0.7rem;
    padding: 0.85rem 0.95rem;
    border-radius: 12px;
    background: #f6f9f7;
    border: 1px solid #e2ebe5;
  }

  .sp-step-badge {
    width: 26px;
    height: 26px;
    border-radius: 8px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.75rem;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }

  .sp-step-title {
    font-size: 0.83rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    margin-bottom: 0.15rem;
  }

  .sp-step-desc {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    line-height: 1.45;
  }

  /* Toolbar Filter */
  .sp-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.55rem;
    flex-wrap: wrap;
  }

  .sp-search-input,
  .sp-filter-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .sp-search-input {
    min-width: 235px;
  }

  .sp-search-input:focus,
  .sp-filter-select:focus {
    outline: none;
    background: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 0 0 3px rgba(22, 43, 30, 0.1);
  }

  /* Tabel Anti-Potong */
  .table-wrap {
    border: 1px solid var(--kp-border);
    border-radius: 12px;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
  }

  .table-wrap thead {
    background: #f7faf8;
  }

  .table-wrap th {
    color: var(--kp-forest-800);
    font-weight: 800;
    font-size: 0.72rem;
    letter-spacing: 0.05em;
    white-space: nowrap;
    padding: 0.85rem 1rem;
  }

  .table-wrap td {
    padding: 0.9rem 1rem;
    vertical-align: top;
    line-height: 1.48;
  }

  .offer-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.16rem 0.58rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.7rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
    margin-bottom: 0.25rem;
  }

  .col-nowrap {
    white-space: nowrap;
  }

  .col-offer {
    min-width: 205px;
  }

  .col-item {
    min-width: 195px;
  }

  .col-vol {
    min-width: 190px;
  }

  .offer-meter {
    height: 6px;
    width: 100%;
    border-radius: 999px;
    background: #e4ece7;
    overflow: hidden;
    margin: 0.35rem 0 0.25rem;
  }

  .offer-meter-fill {
    height: 100%;
    background: #162b1e;
    border-radius: 999px;
  }

  /* Modal Calc Panel */
  .offer-calc-panel {
    padding: 0.85rem 1rem;
    border-radius: 12px;
    background: #f2f8f4;
    border: 1px solid #cde0d3;
    margin-bottom: 1rem;
    font-size: 0.82rem;
    color: var(--kp-text-sub);
  }

  .offer-calc-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.5rem;
    padding: 0.2rem 0;
  }

  /* Pagination Bar */
  .kp-pagination-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.85rem;
    flex-wrap: wrap;
    padding: 0.78rem 1rem;
    background: #f8faf8;
    border-top: 1px solid var(--kp-border);
  }

  .kp-pagination-info {
    font-size: 0.79rem;
    color: var(--kp-text-muted);
  }

  .kp-pagination-controls {
    display: flex;
    align-items: center;
    gap: 0.35rem;
  }

  .kp-page-btn {
    min-width: 32px;
    height: 32px;
    padding: 0 0.62rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.78rem;
    font-weight: 700;
    cursor: pointer;
  }

  .kp-page-btn.active {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
  }

  .kp-page-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
  }

  @media (max-width: 900px) {
    .sp-steps-row {
      grid-template-columns: 1fr;
    }
  }

  @media (max-width: 640px) {
    .sp-toolbar-right,
    .sp-search-input,
    .sp-filter-select {
      width: 100%;
    }
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<!-- 1. KPI Strip Supply-Push -->
<div class="sp-kpi-grid">
  <div class="sp-kpi-card is-lime">
    <div class="sp-kpi-label">Penawaran Aktif</div>
    <div class="sp-kpi-val"><?= number_format($activeOfferCount, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Penawaran</small></div>
    <div class="sp-kpi-sub">Sisa volume ditawarkan: <strong><?= number_format($totalRemainingOfferQty, 0, ',', '.') ?></strong> unit</div>
  </div>

  <div class="sp-kpi-card">
    <div class="sp-kpi-label">Volume Terserap Buyer</div>
    <div class="sp-kpi-val"><?= number_format($totalAbsorbedQty, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Unit</small></div>
    <div class="sp-kpi-sub">Dipasangkan oleh Koperasi Sekunder</div>
  </div>

  <div class="sp-kpi-card is-lime">
    <div class="sp-kpi-label">Valuasi Tawaran Aktif</div>
    <div class="sp-kpi-val"><?= formatRupiah($totalActiveOfferValue) ?></div>
    <div class="sp-kpi-sub">Berdasarkan harga harapan bersih Primer</div>
  </div>

  <div class="sp-kpi-card">
    <div class="sp-kpi-label">Stok Batch Siap Tawar</div>
    <div class="sp-kpi-val"><?= count($batches) ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Batch (<?= number_format($totalReadyBatchQty, 0, ',', '.') ?> Unit)</small></div>
    <div class="sp-kpi-sub">Tersedia di gudang anggota koperasi</div>
  </div>
</div>

<!-- 2. Panel Aksi & Alur Supply-Push -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Ajukan Stok Panen / Produksi ke Pasar Sekunder</h2>
      <p class="card-subtitle">Tawarkan hasil panen berlebih anggota agar Koperasi Sekunder mencarikan kontrak Buyer B2B yang sesuai</p>
    </div>
    <button type="button" class="btn btn-primary btn-sm" onclick="openNewOfferModal()" <?= empty($batches) ? 'disabled' : '' ?>>
      + Buat Penawaran Suplai
    </button>
  </div>

  <?php if (empty($batches)): ?>
    <div class="alert alert-warning" style="margin-bottom: 0;">
      Anda belum memiliki <strong>Batch Stok Anggota</strong> yang tersedia. Silakan catat stok panen/produksi terlebih dahulu di menu <a href="<?= e(BASE_URL . '/primer/inventory_batches.php') ?>" style="font-weight: 700; text-decoration: underline;">Stok Anggota &amp; Batch</a>.
    </div>
  <?php else: ?>
    <div class="sp-steps-row">
      <div class="sp-step-item">
        <span class="sp-step-badge">1</span>
        <div>
          <div class="sp-step-title">Pilih Batch &amp; Harga Harapan</div>
          <div class="sp-step-desc">Volume yang diajukan otomatis dikunci ke reservasi agar tidak bentrok dengan klaim tiket.</div>
        </div>
      </div>
      <div class="sp-step-item">
        <span class="sp-step-badge">2</span>
        <div>
          <div class="sp-step-title">Verifikasi &amp; Matching Sekunder</div>
          <div class="sp-step-desc">Tim Sekunder memverifikasi stok dan mencocokkannya dengan kebutuhan kontrak Buyer B2B.</div>
        </div>
      </div>
      <div class="sp-step-item">
        <span class="sp-step-badge">3</span>
        <div>
          <div class="sp-step-title">Fleksibel Dibatalkan</div>
          <div class="sp-step-desc">Selama sisa kuota belum dialokasikan ke kontrak, Anda dapat membatalkan dan mengembalikan stok ke batch.</div>
        </div>
      </div>
    </div>
  <?php endif; ?>
</div>

<!-- 3. Riwayat Penawaran Suplai Mandiri -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Riwayat Penawaran Suplai Mandiri Koperasi Anda</h2>
      <p class="card-subtitle">Pantau status verifikasi, volume yang sudah diserap kontrak, dan sisa kuota penawaran</p>
    </div>
    <div class="sp-toolbar-right">
      <input type="text" id="spSearchInput" class="sp-search-input" placeholder="Cari kode offer, batch, komoditas, atau catatan...">
      <select id="spStatusFilter" class="sp-filter-select">
        <option value="">Semua Status</option>
        <option value="SUBMITTED">SUBMITTED</option>
        <option value="VERIFIED_OPEN">VERIFIED_OPEN</option>
        <option value="PARTIALLY_MATCHED">PARTIALLY_MATCHED</option>
        <option value="FULLY_MATCHED">FULLY_MATCHED</option>
        <option value="CANCELLED">CANCELLED</option>
      </select>
    </div>
  </div>

  <div class="table-wrap">
    <table id="supplyOffersTable">
      <thead>
        <tr>
          <th>Kode &amp; Batch Sumber</th>
          <th>Komoditas, Grade &amp; Catatan</th>
          <th>Sisa / Total Tawaran</th>
          <th>Harga Harapan Primer</th>
          <th>Siap Kirim</th>
          <th>Status</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($offers)): ?>
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada penawaran suplai mandiri yang diajukan. Klik <strong>+ Buat Penawaran Suplai</strong> di atas untuk menawarkan stok panen anggota.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($offers as $of): ?>
            <?php
              $st = (string) ($of['status'] ?? 'SUBMITTED');
              $offQty = max(0.01, (float) ($of['offered_qty'] ?? 0));
              $remQty = (float) ($of['remaining_qty'] ?? 0);
              $usedQty = max(0.0, round($offQty - $remQty, 2));
              $remPct = min(100, round(($remQty / $offQty) * 100, 1));

              $badgeCls = match ($st) {
                  'FULLY_MATCHED', 'VERIFIED_OPEN' => 'badge-success',
                  'PARTIALLY_MATCHED', 'SUBMITTED' => 'badge-info',
                  'CANCELLED'                      => 'badge-neutral',
                  default                          => 'badge-warning',
              };

              $searchBlob = strtolower(
                  ($of['offer_code'] ?? '') . ' ' .
                  ($of['batch_code'] ?? '') . ' ' .
                  ($of['source_member_name'] ?? '') . ' ' .
                  ($of['product_name'] ?? '') . ' ' .
                  ($of['grade_label'] ?? '') . ' ' .
                  ($of['notes'] ?? '')
              );
            ?>
            <tr
              data-search="<?= e($searchBlob) ?>"
              data-status="<?= e($st) ?>">
              <td class="col-offer">
                <span class="offer-pill"><?= e((string) ($of['offer_code'] ?? '-')) ?></span><br>
                <small style="color: var(--kp-text-sub);">Batch: <strong><?= e((string) ($of['batch_code'] ?? '-')) ?></strong></small><br>
                <small style="color: var(--kp-text-muted);"><?= e((string) ($of['source_member_name'] ?? '-')) ?></small>
              </td>
              <td class="col-item">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($of['product_name'] ?? '-')) ?></strong>
                <span class="badge badge-neutral" style="margin-left: 0.25rem;">Grade <?= e((string) ($of['grade_label'] ?? '-')) ?></span>
                <?php if (!empty($of['notes'])): ?>
                  <div style="font-size: 0.78rem; color: var(--kp-text-muted); margin-top: 0.3rem;">
                    <?= e((string) $of['notes']) ?>
                  </div>
                <?php endif; ?>
              </td>
              <td class="col-vol">
                <div style="display: flex; justify-content: space-between; font-size: 0.81rem;">
                  <span>Sisa: <strong style="color: var(--kp-forest-900);"><?= number_format($remQty, 0, ',', '.') ?> <?= e((string) ($of['unit'] ?? '')) ?></strong></span>
                  <span style="color: var(--kp-text-muted);">dari <?= number_format($offQty, 0, ',', '.') ?></span>
                </div>
                <div class="offer-meter">
                  <div class="offer-meter-fill" style="width: <?= $remPct ?>%;"></div>
                </div>
                <small style="color: var(--kp-text-muted);">
                  Terserap kontrak: <strong><?= number_format($usedQty, 0, ',', '.') ?> <?= e((string) ($of['unit'] ?? '')) ?></strong>
                </small>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-800);"><?= formatRupiah($of['asking_unit_price']) ?></strong>
                <small style="color: var(--kp-text-muted);">/ <?= e((string) ($of['unit'] ?? '-')) ?></small>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($of['ready_date'] ?? '-')) ?></strong>
              </td>
              <td class="col-nowrap">
                <span class="badge <?= $badgeCls ?>"><?= e($st) ?></span>
              </td>
              <td class="col-nowrap">
                <?php if (in_array($st, ['SUBMITTED', 'VERIFIED_OPEN'], true)): ?>
                  <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Batalkan penawaran suplai <?= e((string) ($of['offer_code'] ?? '')) ?> dan kembalikan sisa stok ke batch?');">
                    <?= csrfField() ?>
                    <input type="hidden" name="form_action" value="cancel_offer">
                    <input type="hidden" name="offer_id" value="<?= (int) ($of['id'] ?? 0) ?>">
                    <button type="submit" class="btn btn-danger btn-sm">Batalkan</button>
                  </form>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted); font-size: 0.8rem;">&mdash;</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="spNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada penawaran suplai yang sesuai dengan pencarian atau filter status Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="spPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="spPaginationInfo" class="kp-pagination-info"></div>
      <div id="spPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- Modal Buat Penawaran Suplai -->
<div id="modalNewOffer" class="modal-backdrop">
  <div class="modal-box" style="max-width: 560px;">
    <div class="modal-header">
      <h3 class="card-title">Ajukan Kapasitas Suplai Mandiri</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeNewOfferModal()">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="create_offer">

      <div class="form-group">
        <label class="form-label">Pilih Batch Stok Anggota</label>
        <select name="batch_id" id="ofr_batch_select" class="form-control" onchange="syncOfferBatchDefaults()" required>
          <?php foreach ($batches as $b): ?>
            <option
              value="<?= (int) $b['id'] ?>"
              data-avail="<?= (float) $b['available_qty'] ?>"
              data-hpp="<?= (float) $b['hpp_unit_price'] ?>"
              data-unit="<?= e((string) ($b['unit'] ?? 'unit')) ?>"
              data-member="<?= e((string) ($b['source_member_name'] ?? '-')) ?>"
              data-grade="<?= e((string) ($b['grade_label'] ?? '-')) ?>">
              <?= e((string) $b['batch_code'] . ' — ' . (string) $b['product_name'] . ' (Grade ' . (string) $b['grade_label'] . ', Stok: ' . number_format((float) $b['available_qty'], 0, ',', '.') . ' ' . (string) $b['unit'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
        <span class="form-hint" id="ofr_batch_meta">Sumber anggota dan HPP batch akan tampil di sini.</span>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" id="ofr_qty_label">Volume Ditawarkan</label>
          <input type="number" name="offered_qty" id="ofr_qty" class="form-control" min="0.01" step="0.01" oninput="updateOfferEstimate()" required>
        </div>
        <div class="form-group">
          <label class="form-label" id="ofr_price_label">Harga Harapan Bersih Primer (Rp)</label>
          <input type="number" name="asking_unit_price" id="ofr_price" class="form-control" min="1" step="1" oninput="updateOfferEstimate()" required>
        </div>
      </div>

      <div class="offer-calc-panel">
        <div class="offer-calc-row">
          <span>Selisih di Atas HPP Dasar Batch:</span>
          <strong id="ofr_margin_unit" style="color: var(--kp-forest-800);">Rp 0 / unit</strong>
        </div>
        <div class="offer-calc-row" style="border-top: 1px dashed #c8d8cd; margin-top: 0.3rem; padding-top: 0.4rem;">
          <span>Total Nilai Penawaran Suplai:</span>
          <strong id="ofr_total_val" style="color: var(--kp-forest-900); font-size: 0.94rem;">Rp 0</strong>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Tanggal Barang Siap Kirim</label>
        <input type="date" name="ready_date" class="form-control" value="<?= date('Y-m-d', strtotime('+2 days')) ?>" required>
      </div>

      <div class="form-group">
        <label class="form-label">Catatan Spesifikasi / Kemasan</label>
        <textarea name="notes" class="form-control" rows="2" placeholder="Contoh: Kentang AB hasil panen kelompok tani Cisurupan, kemasan karung jaring 50kg"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeNewOfferModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Kirim Penawaran</button>
      </div>
    </form>
  </div>
</div>

<script>
  function formatIdrOffer(val) {
    if (typeof Kopsera !== 'undefined' && Kopsera.formatRupiah) {
      return Kopsera.formatRupiah(val);
    }
    return 'Rp ' + Math.round(val).toLocaleString('id-ID');
  }

  function openNewOfferModal() {
    syncOfferBatchDefaults();
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalNewOffer');
    } else {
      document.getElementById('modalNewOffer').classList.add('open');
    }
  }

  function closeNewOfferModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalNewOffer');
    } else {
      document.getElementById('modalNewOffer').classList.remove('open');
    }
  }

  function syncOfferBatchDefaults() {
    const sel = document.getElementById('ofr_batch_select');
    if (!sel || sel.options.length === 0) return;
    const opt = sel.options[sel.selectedIndex];
    const avail = parseFloat(opt.getAttribute('data-avail')) || 0;
    const hpp = parseFloat(opt.getAttribute('data-hpp')) || 0;
    const unit = opt.getAttribute('data-unit') || 'satuan';
    const member = opt.getAttribute('data-member') || '-';
    const grade = opt.getAttribute('data-grade') || '-';

    const qtyLbl = document.getElementById('ofr_qty_label');
    const priceLbl = document.getElementById('ofr_price_label');
    const metaEl = document.getElementById('ofr_batch_meta');

    if (qtyLbl) qtyLbl.textContent = 'Volume Ditawarkan (' + unit + ', Maks: ' + avail.toLocaleString('id-ID') + ')';
    if (priceLbl) priceLbl.textContent = 'Harga Harapan Primer (Rp / ' + unit + ')';
    if (metaEl) {
      metaEl.textContent = 'Sumber: ' + member + ' • Grade ' + grade + ' • HPP Dasar Batch: ' + formatIdrOffer(hpp) + ' / ' + unit;
    }

    const qtyInput = document.getElementById('ofr_qty');
    qtyInput.max = avail;
    qtyInput.value = avail;

    const priceInput = document.getElementById('ofr_price');
    if (hpp > 0) priceInput.value = hpp;

    updateOfferEstimate();
  }

  function updateOfferEstimate() {
    const sel = document.getElementById('ofr_batch_select');
    const opt = sel && sel.options.length > 0 ? sel.options[sel.selectedIndex] : null;
    const hpp = opt ? (parseFloat(opt.getAttribute('data-hpp')) || 0) : 0;
    const unit = opt ? (opt.getAttribute('data-unit') || 'unit') : 'unit';

    const qty = parseFloat(document.getElementById('ofr_qty')?.value || '0') || 0;
    const price = parseFloat(document.getElementById('ofr_price')?.value || '0') || 0;

    const margin = price - hpp;
    const totalVal = qty * price;

    const marginEl = document.getElementById('ofr_margin_unit');
    const totalEl = document.getElementById('ofr_total_val');

    if (marginEl) {
      const sign = margin > 0 ? '+' : '';
      marginEl.textContent = sign + formatIdrOffer(margin) + ' / ' + unit;
      marginEl.style.color = margin < 0 ? '#dc2626' : '#162b1e';
    }
    if (totalEl) {
      totalEl.textContent = formatIdrOffer(totalVal);
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    syncOfferBatchDefaults();

    const table = document.getElementById('supplyOffersTable');
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById('spNoMatchRow');
    const searchInput = document.getElementById('spSearchInput');
    const statusFilter = document.getElementById('spStatusFilter');
    const bar = document.getElementById('spPaginationBar');
    const info = document.getElementById('spPaginationInfo');
    const controls = document.getElementById('spPaginationControls');

    if (allRows.length === 0) return;

    const PER_PAGE = 8;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyFilter() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const st = statusFilter ? statusFilter.value : '';

      filteredRows = allRows.filter(function (row) {
        const matchText = q === '' || (row.getAttribute('data-search') || '').includes(q);
        const matchSt   = st === '' || (row.getAttribute('data-status') || '') === st;
        return matchText && matchSt;
      });
      renderPage(1);
    }

    function renderPage(page) {
      const total = filteredRows.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      allRows.forEach(function (r) { r.style.display = 'none'; });

      if (total === 0) {
        if (noMatchRow) noMatchRow.style.display = '';
        if (bar) bar.style.display = 'none';
        return;
      }

      if (noMatchRow) noMatchRow.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredRows.slice(start, end).forEach(function (r) { r.style.display = ''; });

      if (total <= PER_PAGE) {
        if (bar) bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> penawaran (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

      controls.innerHTML = '';

      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'kp-page-btn';
      prevBtn.innerHTML = '&lsaquo;';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', function () {
        if (currentPage > 1) renderPage(currentPage - 1);
      });
      controls.appendChild(prevBtn);

      for (let i = 1; i <= totalPages; i++) {
        const numBtn = document.createElement('button');
        numBtn.type = 'button';
        numBtn.className = 'kp-page-btn' + (i === currentPage ? ' active' : '');
        numBtn.textContent = String(i);
        numBtn.addEventListener('click', function () { renderPage(i); });
        controls.appendChild(numBtn);
      }

      const nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'kp-page-btn';
      nextBtn.innerHTML = '&rsaquo;';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', function () {
        if (currentPage < totalPages) renderPage(currentPage + 1);
      });
      controls.appendChild(nextBtn);
    }

    if (searchInput) searchInput.addEventListener('input', applyFilter);
    if (statusFilter) statusFilter.addEventListener('change', applyFilter);
    renderPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>