<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Stok Anggota & Batch HPP (FIFO)';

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
        if ($action === 'create_batch') {
            $productId = (int) ($_POST['product_id'] ?? 0);
            $gradeLabel = trim($_POST['grade_label'] ?? '');
            $memberName = trim($_POST['source_member_name'] ?? '');
            $hppPrice = round((float) ($_POST['hpp_unit_price'] ?? 0), 2);
            $prodDate = trim($_POST['production_date'] ?? '');
            $expDate = trim($_POST['expiry_date'] ?? '');
            $initQty = round((float) ($_POST['available_qty'] ?? 0), 2);

            if ($productId <= 0 || $gradeLabel === '' || $memberName === '' || $hppPrice <= 0 || $prodDate === '' || $initQty <= 0) {
                throw new RuntimeException('Komoditas, grade, nama anggota/kelompok, HPP, tanggal panen/produksi, dan jumlah stok wajib diisi.');
            }
            if ($expDate !== '' && $expDate < $prodDate) {
                throw new RuntimeException('Tanggal kedaluwarsa tidak boleh lebih awal daripada tanggal panen/produksi.');
            }

            // Pastikan komoditas termasuk dalam kapabilitas aktif koperasi
            $capCheck = $db->prepare("
                SELECT id FROM primer_product_capabilities
                WHERE primer_id = :pid AND product_id = :prod_id AND is_active = 1
                LIMIT 1
            ");
            $capCheck->execute([
                ':pid'     => $primerId,
                ':prod_id' => $productId,
            ]);
            if (!$capCheck->fetch()) {
                throw new RuntimeException('Komoditas belum terdaftar atau belum aktif pada Profil Kapabilitas koperasi Anda.');
            }

            $batchCode = 'BTH-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $ins = $db->prepare("
                INSERT INTO primer_inventory_batches (
                    primer_id, product_id, batch_code, grade_label, source_member_name,
                    hpp_unit_price, production_date, expiry_date, available_qty, status
                ) VALUES (
                    :pid, :prod_id, :bcode, :grade, :member,
                    :hpp, :pdate, :edate, :qty, 'AVAILABLE'
                )
            ");
            $ins->execute([
                ':pid'     => $primerId,
                ':prod_id' => $productId,
                ':bcode'   => $batchCode,
                ':grade'   => $gradeLabel,
                ':member'  => $memberName,
                ':hpp'     => $hppPrice,
                ':pdate'   => $prodDate,
                ':edate'   => $expDate !== '' ? $expDate : null,
                ':qty'     => $initQty,
            ]);

            $flashSuccess = 'Batch stok anggota ' . $batchCode . ' berhasil dicatat ke sistem FIFO.';
        } elseif ($action === 'update_batch_status') {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $newStatus = $_POST['status'] ?? 'AVAILABLE';

            if (!in_array($newStatus, ['AVAILABLE', 'DEPLETED', 'EXPIRED'], true)) {
                throw new RuntimeException('Status batch tidak valid.');
            }

            $chk = $db->prepare("SELECT reserved_qty FROM primer_inventory_batches WHERE id = :id AND primer_id = :pid LIMIT 1");
            $chk->execute([':id' => $batchId, ':pid' => $primerId]);
            $row = $chk->fetch();
            if (!$row) {
                throw new RuntimeException('Batch tidak ditemukan.');
            }
            if ($newStatus !== 'AVAILABLE' && (float) $row['reserved_qty'] > 0) {
                throw new RuntimeException('Batch masih memiliki kuota ter-reservasi sehingga statusnya belum dapat diubah.');
            }

            $db->prepare("UPDATE primer_inventory_batches SET status = :st WHERE id = :id AND primer_id = :pid")
               ->execute([':st' => $newStatus, ':id' => $batchId, ':pid' => $primerId]);

            $flashSuccess = 'Status batch berhasil diperbarui menjadi ' . $newStatus . '.';
        } elseif ($action === 'record_internal_qc') {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $inspectedQty = round((float) ($_POST['inspected_qty'] ?? 0), 2);
            $acceptedQty = round((float) ($_POST['accepted_qty'] ?? 0), 2);
            $rejectedQty = round((float) ($_POST['rejected_qty'] ?? 0), 2);
            $gradeVerified = trim($_POST['grade_verified'] ?? '');
            $notes = trim($_POST['notes'] ?? '');

            if ($batchId <= 0 || $inspectedQty <= 0 || $acceptedQty < 0 || $rejectedQty < 0 || $gradeVerified === '') {
                throw new RuntimeException('Batch, volume inspeksi, Grade, dan hasil penerimaan wajib diisi.');
            }
            if (round($acceptedQty + $rejectedQty, 2) !== $inspectedQty) {
                throw new RuntimeException('Jumlah diterima dan ditolak harus sama dengan volume inspeksi.');
            }

            $db->beginTransaction();
            $batchStmt = $db->prepare("
                SELECT * FROM primer_inventory_batches
                WHERE id = :id AND primer_id = :pid
                FOR UPDATE
            ");
            $batchStmt->execute([':id' => $batchId, ':pid' => $primerId]);
            $batch = $batchStmt->fetch();
            if (!$batch) {
                throw new RuntimeException('Batch tidak ditemukan atau bukan milik koperasi Anda.');
            }
            if ($inspectedQty > (float) $batch['available_qty'] + (float) $batch['reserved_qty']) {
                throw new RuntimeException('Volume inspeksi melebihi stok batch.');
            }

            $proofPath = null;
            if (!empty($_FILES['qc_photo']['name'])) {
                $proofPath = validateAndStoreUpload($_FILES['qc_photo'], 'qc_proofs', ['jpg', 'png', 'webp', 'pdf']);
            }

            $qcStatus = $rejectedQty <= 0 ? 'PASSED' : ($acceptedQty <= 0 ? 'REJECTED' : 'PARTIAL');
            $insQc = $db->prepare("
                INSERT INTO primer_internal_qc (
                    primer_id, batch_id, qc_status, inspected_qty, accepted_qty, rejected_qty,
                    grade_verified, notes, proof_photo, inspected_by, inspected_at
                ) VALUES (
                    :pid, :bid, :status, :inspected, :accepted, :rejected,
                    :grade, :notes, :photo, :uid, NOW()
                )
            ");
            $insQc->execute([
                ':pid' => $primerId,
                ':bid' => $batchId,
                ':status' => $qcStatus,
                ':inspected' => $inspectedQty,
                ':accepted' => $acceptedQty,
                ':rejected' => $rejectedQty,
                ':grade' => $gradeVerified,
                ':notes' => $notes !== '' ? $notes : null,
                ':photo' => $proofPath,
                ':uid' => (int) $currentUser['id'],
            ]);

            if ($rejectedQty > 0) {
                $db->prepare("
                    UPDATE primer_inventory_batches
                    SET available_qty = GREATEST(0, available_qty - :qty),
                        status = CASE WHEN GREATEST(0, available_qty - :qty2) <= 0 AND reserved_qty <= 0 THEN 'DEPLETED' ELSE status END
                    WHERE id = :bid
                ")->execute([
                    ':qty' => $rejectedQty,
                    ':qty2' => $rejectedQty,
                    ':bid' => $batchId,
                ]);
            }
            $db->commit();
            $flashSuccess = 'QC internal batch berhasil dicatat dengan status ' . $qcStatus . '.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$capProductsStmt = $db->prepare("
    SELECT DISTINCT pc.id, pc.name, pc.unit, pc.grade_options
    FROM primer_product_capabilities ppc
    INNER JOIN products_catalog pc ON ppc.product_id = pc.id
    WHERE ppc.primer_id = :pid AND ppc.is_active = 1
    ORDER BY pc.name ASC
");
$capProductsStmt->execute([':pid' => $primerId]);
$capProducts = $capProductsStmt->fetchAll();

$batchesStmt = $db->prepare("
    SELECT
        pib.*,
        pc.name AS product_name,
        pc.unit
    FROM primer_inventory_batches pib
    INNER JOIN products_catalog pc ON pib.product_id = pc.id
    WHERE pib.primer_id = :pid
    ORDER BY FIELD(pib.status, 'AVAILABLE', 'DEPLETED', 'EXPIRED'), pib.production_date ASC
");
$batchesStmt->execute([':pid' => $primerId]);
$batches = $batchesStmt->fetchAll();

// Hitung Ringkasan KPI Stok Anggota
$activeBatchCount = 0;
$totalAvailableQty = 0.0;
$totalReservedQty = 0.0;
$totalDispatchedQty = 0.0;
$totalAvailableValuation = 0.0;
$nearExpiryCount = 0;
$todayStr = date('Y-m-d');
$sevenDaysLaterStr = date('Y-m-d', strtotime('+7 days'));

foreach ($batches as $bStat) {
    $avail = (float) ($bStat['available_qty'] ?? 0);
    $res = (float) ($bStat['reserved_qty'] ?? 0);
    $disp = (float) ($bStat['dispatched_qty'] ?? 0);
    $hpp = (float) ($bStat['hpp_unit_price'] ?? 0);

    $totalDispatchedQty += $disp;

    if (($bStat['status'] ?? '') === 'AVAILABLE') {
        $activeBatchCount++;
        $totalAvailableQty += $avail;
        $totalReservedQty += $res;
        $totalAvailableValuation += ($avail * $hpp);

        $exp = (string) ($bStat['expiry_date'] ?? '');
        if ($exp !== '' && $exp <= $sevenDaysLaterStr && $avail > 0) {
            $nearExpiryCount++;
        }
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

  .badge {
    white-space: nowrap;
    flex-shrink: 0;
  }

  /* KPI Strip */
  .inv-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .inv-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .inv-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .inv-kpi-card.is-lime::after {
    background: var(--kp-lime);
  }

  .inv-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .inv-kpi-val {
    font-size: 1.26rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .inv-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
  }

  /* Info Banner */
  .fifo-guide-strip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.85rem 1.15rem;
    border-radius: 14px;
    margin-bottom: 1.2rem;
    background: #f1f7f3;
    border: 1px solid #cde0d3;
    border-left: 4px solid var(--kp-forest-800);
    font-size: 0.83rem;
    color: var(--kp-text-sub);
    line-height: 1.48;
  }

  /* Card & Toolbar */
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

  .inv-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.55rem;
    flex-wrap: wrap;
  }

  .inv-search-input,
  .inv-filter-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .inv-search-input {
    min-width: 230px;
  }

  .inv-search-input:focus,
  .inv-filter-select:focus {
    outline: none;
    background: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 0 0 3px rgba(22, 43, 30, 0.1);
  }

  /* Tabel Anti-Potong & Visual Stok */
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

  .batch-pill {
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

  .col-batch {
    min-width: 205px;
  }

  .col-item {
    min-width: 175px;
  }

  .col-qty {
    min-width: 225px;
  }

  .stock-meter {
    display: flex;
    height: 7px;
    width: 100%;
    border-radius: 999px;
    background: #e5ece7;
    overflow: hidden;
    margin: 0.4rem 0 0.3rem;
  }

  .stock-seg-avail { background: #162b1e; }
  .stock-seg-res   { background: #9bc949; }
  .stock-seg-disp  { background: #94a3b8; }

  .exp-tag {
    display: inline-block;
    font-size: 0.71rem;
    font-weight: 700;
    padding: 0.12rem 0.45rem;
    border-radius: 6px;
    margin-top: 0.2rem;
  }

  .exp-tag.is-warn {
    background: #fef3c7;
    color: #92400e;
  }

  .exp-tag.is-expired {
    background: #fee2e2;
    color: #991b1b;
  }

  .modal-calc-box {
    padding: 0.8rem 0.95rem;
    border-radius: 10px;
    background: #f4f8f5;
    border: 1px solid #d5e4d9;
    margin-bottom: 1rem;
    font-size: 0.82rem;
    color: var(--kp-text-sub);
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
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

  @media (max-width: 640px) {
    .inv-toolbar-right,
    .inv-search-input,
    .inv-filter-select {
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

<?php if (empty($capProducts)): ?>
  <div class="alert alert-warning">
    <strong>Kapabilitas Komoditas Belum Terdaftar:</strong> Silakan tambahkan komoditas usaha koperasi Anda terlebih dahulu di halaman <a href="<?= e(BASE_URL . '/primer/capabilities.php') ?>" style="font-weight: 700; text-decoration: underline;">Profil &amp; Kapabilitas</a> sebelum mencatat batch stok anggota.
  </div>
<?php endif; ?>

<!-- 1. KPI Strip Inventori FIFO -->
<div class="inv-kpi-grid">
  <div class="inv-kpi-card">
    <div class="inv-kpi-label">Batch Aktif (AVAILABLE)</div>
    <div class="inv-kpi-val"><?= number_format($activeBatchCount, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">dari <?= count($batches) ?> Batch</small></div>
    <div class="inv-kpi-sub">
      <?= $nearExpiryCount > 0
          ? '<strong style="color:#b45309;">' . $nearExpiryCount . ' batch</strong> mendekati masa simpan'
          : 'Urutan pengeluaran otomatis FIFO' ?>
    </div>
  </div>

  <div class="inv-kpi-card is-lime">
    <div class="inv-kpi-label">Stok Siap Alokasi</div>
    <div class="inv-kpi-val"><?= number_format($totalAvailableQty, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Unit</small></div>
    <div class="inv-kpi-sub">Bebas diklaim ke tiket atau Supply-Push</div>
  </div>

  <div class="inv-kpi-card">
    <div class="inv-kpi-label">Stok Ter-reservasi</div>
    <div class="inv-kpi-val"><?= number_format($totalReservedQty, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Unit</small></div>
    <div class="inv-kpi-sub">Terkirim kumulatif: <strong><?= number_format($totalDispatchedQty, 0, ',', '.') ?></strong> unit</div>
  </div>

  <div class="inv-kpi-card is-lime">
    <div class="inv-kpi-label">Valuasi HPP Stok Tersedia</div>
    <div class="inv-kpi-val"><?= formatRupiah($totalAvailableValuation) ?></div>
    <div class="inv-kpi-sub">Nilai modal dasar hasil panen anggota</div>
  </div>
</div>

<!-- 2. Panduan Ketelusuran FIFO -->
<div class="fifo-guide-strip">
  <div>
    <strong>Ketelusuran Sumber &amp; FIFO:</strong> Setiap batch mencatat identitas petani/kelompok tani penghasil dan HPP dasar. Saat Anda mengklaim kuota di <strong>Bursa Tiket</strong> atau membuat <strong>Supply-Push</strong>, stok otomatis berpindah dari <em>Tersedia</em> ke <em>Reservasi</em>.
  </div>
  <a href="<?= e(BASE_URL . '/primer/supply_push.php') ?>" class="btn btn-secondary btn-sm">Tawarkan Stok (Supply-Push) &rarr;</a>
</div>

<!-- 3. Tabel Pencatatan Batch -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Daftar Batch Panen &amp; Produksi Anggota</h2>
      <p class="card-subtitle">Diurutkan dari tanggal panen terlama (First-In First-Out) agar perputaran stok terjaga</p>
    </div>
    <div class="inv-toolbar-right">
      <input type="text" id="batchSearchInput" class="inv-search-input" placeholder="Cari kode batch, petani, komoditas...">
      <select id="batchProductFilter" class="inv-filter-select">
        <option value="">Semua Komoditas</option>
        <?php foreach ($capProducts as $cpOpt): ?>
          <option value="<?= (int) $cpOpt['id'] ?>"><?= e((string) $cpOpt['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <select id="batchStatusFilter" class="inv-filter-select">
        <option value="">Semua Status</option>
        <option value="AVAILABLE">AVAILABLE</option>
        <option value="DEPLETED">DEPLETED</option>
        <option value="EXPIRED">EXPIRED</option>
      </select>
      <button type="button" class="btn btn-primary btn-sm" onclick="openAddBatchModal()" <?= empty($capProducts) ? 'disabled' : '' ?>>
        + Catat Batch Baru
      </button>
    </div>
  </div>

  <div class="table-wrap">
    <table id="batchesTable">
      <thead>
        <tr>
          <th>Kode Batch &amp; Sumber Anggota</th>
          <th>Komoditas &amp; Grade</th>
          <th>Tgl Panen / Masa Simpan</th>
          <th>HPP Dasar</th>
          <th>Distribusi Stok (Tersedia / Reservasi / Kirim)</th>
          <th>Status</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($batches)): ?>
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada batch stok anggota yang dicatat. Klik <strong>+ Catat Batch Baru</strong> untuk memulai pencatatan panen/produksi.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($batches as $b): ?>
            <?php
              $avail = (float) ($b['available_qty'] ?? 0);
              $res = (float) ($b['reserved_qty'] ?? 0);
              $disp = (float) ($b['dispatched_qty'] ?? 0);
              $totalVol = max(0.01, $avail + $res + $disp);

              $pctAvail = round(($avail / $totalVol) * 100, 1);
              $pctRes   = round(($res / $totalVol) * 100, 1);
              $pctDisp  = max(0, round(100 - $pctAvail - $pctRes, 1));

              $expDate = (string) ($b['expiry_date'] ?? '');
              $isExpiredDate = ($expDate !== '' && $expDate < $todayStr);
              $isNearExpiry  = ($expDate !== '' && !$isExpiredDate && $expDate <= $sevenDaysLaterStr);

              $searchBlob = strtolower(
                  ($b['batch_code'] ?? '') . ' ' .
                  ($b['source_member_name'] ?? '') . ' ' .
                  ($b['product_name'] ?? '') . ' ' .
                  ($b['grade_label'] ?? '')
              );
            ?>
            <tr
              data-search="<?= e($searchBlob) ?>"
              data-product="<?= (int) ($b['product_id'] ?? 0) ?>"
              data-status="<?= e((string) ($b['status'] ?? '')) ?>">
              <td class="col-batch">
                <span class="batch-pill"><?= e((string) ($b['batch_code'] ?? '-')) ?></span><br>
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($b['source_member_name'] ?? '-')) ?></strong>
              </td>
              <td class="col-item">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($b['product_name'] ?? '-')) ?></strong><br>
                <span class="badge badge-neutral" style="margin-top: 0.25rem;">Grade <?= e((string) ($b['grade_label'] ?? '-')) ?></span>
              </td>
              <td class="col-nowrap">
                Panen: <strong><?= e((string) ($b['production_date'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-muted);">Exp: <?= e($expDate !== '' ? $expDate : '-') ?></small>
                <?php if ($isExpiredDate && ($b['status'] ?? '') === 'AVAILABLE'): ?>
                  <br><span class="exp-tag is-expired">Lewat Masa Simpan</span>
                <?php elseif ($isNearExpiry && ($b['status'] ?? '') === 'AVAILABLE'): ?>
                  <br><span class="exp-tag is-warn">Segera Kirim (&le;7 Hari)</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-800);"><?= formatRupiah($b['hpp_unit_price']) ?></strong>
                <small style="color: var(--kp-text-muted);">/ <?= e((string) ($b['unit'] ?? '-')) ?></small>
              </td>
              <td class="col-qty">
                <div style="display: flex; justify-content: space-between; font-size: 0.81rem;">
                  <span>Tersedia: <strong style="color: var(--kp-forest-900);"><?= number_format($avail, 0, ',', '.') ?> <?= e((string) ($b['unit'] ?? '')) ?></strong></span>
                  <span style="color: var(--kp-text-muted);"><?= number_format($pctAvail, 0) ?>%</span>
                </div>
                <div class="stock-meter" title="Tersedia <?= $pctAvail ?>% | Reservasi <?= $pctRes ?>% | Terkirim <?= $pctDisp ?>%">
                  <div class="stock-seg-avail" style="width: <?= $pctAvail ?>%;"></div>
                  <div class="stock-seg-res" style="width: <?= $pctRes ?>%;"></div>
                  <div class="stock-seg-disp" style="width: <?= $pctDisp ?>%;"></div>
                </div>
                <small style="color: var(--kp-text-muted);">
                  Reservasi: <strong><?= number_format($res, 0, ',', '.') ?></strong> &bull;
                  Terkirim: <strong><?= number_format($disp, 0, ',', '.') ?></strong> <?= e((string) ($b['unit'] ?? '')) ?>
                </small>
              </td>
              <td class="col-nowrap">
                <?php
                  $st = (string) ($b['status'] ?? 'AVAILABLE');
                  $stBadge = $st === 'AVAILABLE' ? 'badge-success' : ($st === 'EXPIRED' ? 'badge-danger' : 'badge-neutral');
                ?>
                <span class="badge <?= $stBadge ?>"><?= e($st) ?></span>
              </td>
              <td class="col-nowrap">
                <?php if ($st === 'AVAILABLE' && $res <= 0): ?>
                  <div style="display: flex; flex-direction: column; gap: 0.35rem;">
                    <form method="POST" action="" onsubmit="return confirm('Tandai batch <?= e((string) ($b['batch_code'] ?? '')) ?> sudah habis (DEPLETED)?');">
                      <?= csrfField() ?>
                      <input type="hidden" name="form_action" value="update_batch_status">
                      <input type="hidden" name="batch_id" value="<?= (int) ($b['id'] ?? 0) ?>">
                      <input type="hidden" name="status" value="DEPLETED">
                      <button type="submit" class="btn btn-secondary btn-sm" style="width: 100%;">Tandai Habis</button>
                    </form>
                    <?php if ($isExpiredDate): ?>
                      <form method="POST" action="" onsubmit="return confirm('Tandai batch ini sebagai kedaluwarsa (EXPIRED)?');">
                        <?= csrfField() ?>
                        <input type="hidden" name="form_action" value="update_batch_status">
                        <input type="hidden" name="batch_id" value="<?= (int) ($b['id'] ?? 0) ?>">
                        <input type="hidden" name="status" value="EXPIRED">
                        <button type="submit" class="btn btn-danger btn-sm" style="width: 100%;">Tandai Expired</button>
                      </form>
                    <?php endif; ?>
                  </div>
                <?php elseif ($res > 0): ?>
                  <small style="color: var(--kp-text-muted);">Terkunci Reservasi</small>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted); font-size: 0.8rem;">&mdash;</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="batchNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada batch stok yang sesuai dengan pencarian atau filter yang dipilih.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="batchPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="batchPaginationInfo" class="kp-pagination-info"></div>
      <div id="batchPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- Modal Tambah Batch Stok -->
<div id="modalAddBatch" class="modal-backdrop">
  <div class="modal-box" style="max-width: 560px;">
    <div class="modal-header">
      <h3 class="card-title">Catat Batch Panen / Produksi Anggota</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeAddBatchModal()">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="create_batch">

      <div class="form-group">
        <label class="form-label">Komoditas / Produk Olahan</label>
        <select name="product_id" id="bth_product_select" class="form-control" onchange="syncBatchFormMeta()" required>
          <?php foreach ($capProducts as $cp): ?>
            <option
              value="<?= (int) $cp['id'] ?>"
              data-unit="<?= e((string) ($cp['unit'] ?? 'unit')) ?>"
              data-grades="<?= e((string) ($cp['grade_options'] ?? '')) ?>">
              <?= e((string) $cp['name'] . ' (' . (string) $cp['unit'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
        <span class="form-hint" id="bth_grade_hint">Opsi grade standar katalog akan tampil di sini.</span>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Grade / Varian Mutu</label>
          <input type="text" name="grade_label" class="form-control" required placeholder="Contoh: Grade A / Super">
        </div>
        <div class="form-group">
          <label class="form-label">Nama Petani / Peternak / Unit Olah</label>
          <input type="text" name="source_member_name" class="form-control" required placeholder="Contoh: Kel. Tani Mukti Blok C">
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" id="bth_qty_label">Volume Tersedia</label>
          <input type="number" name="available_qty" id="bth_qty_input" class="form-control" min="0.01" step="0.01" oninput="updateBatchValuation()" required placeholder="Contoh: 1500">
        </div>
        <div class="form-group">
          <label class="form-label" id="bth_hpp_label">HPP Dasar Anggota (Rp)</label>
          <input type="number" name="hpp_unit_price" id="bth_hpp_input" class="form-control" min="1" step="1" oninput="updateBatchValuation()" required placeholder="Contoh: 12000">
        </div>
      </div>

      <div class="modal-calc-box">
        <span>Total Nilai HPP Batch Ini:</span>
        <strong id="bth_total_val" style="color: var(--kp-forest-900); font-size: 0.92rem;">Rp 0</strong>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Tanggal Panen / Produksi</label>
          <input type="date" name="production_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
        </div>
        <div class="form-group">
          <label class="form-label">Tanggal Kedaluwarsa (Opsional)</label>
          <input type="date" name="expiry_date" class="form-control">
        </div>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeAddBatchModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Batch</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openAddBatchModal() {
    syncBatchFormMeta();
    updateBatchValuation();
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalAddBatch');
    } else {
      document.getElementById('modalAddBatch').classList.add('open');
    }
  }

  function closeAddBatchModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalAddBatch');
    } else {
      document.getElementById('modalAddBatch').classList.remove('open');
    }
  }

  function syncBatchFormMeta() {
    const sel = document.getElementById('bth_product_select');
    if (!sel || sel.options.length === 0) return;
    const opt = sel.options[sel.selectedIndex];
    const unit = opt.getAttribute('data-unit') || 'satuan';
    const grades = opt.getAttribute('data-grades') || '';

    const qtyLbl = document.getElementById('bth_qty_label');
    const hppLbl = document.getElementById('bth_hpp_label');
    const gradeHint = document.getElementById('bth_grade_hint');

    if (qtyLbl) qtyLbl.textContent = 'Volume Tersedia (' + unit + ')';
    if (hppLbl) hppLbl.textContent = 'HPP Dasar Anggota (Rp / ' + unit + ')';
    if (gradeHint) {
      gradeHint.textContent = grades !== ''
        ? 'Standar grade katalog: ' + grades
        : 'Masukkan grade mutu sesuai hasil sortasi koperasi.';
    }
  }

  function updateBatchValuation() {
    const qty = parseFloat(document.getElementById('bth_qty_input')?.value || '0') || 0;
    const hpp = parseFloat(document.getElementById('bth_hpp_input')?.value || '0') || 0;
    const total = qty * hpp;
    const el = document.getElementById('bth_total_val');
    if (!el) return;

    if (typeof Kopsera !== 'undefined' && Kopsera.formatRupiah) {
      el.textContent = Kopsera.formatRupiah(total);
    } else {
      el.textContent = 'Rp ' + Math.round(total).toLocaleString('id-ID');
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    syncBatchFormMeta();

    const table = document.getElementById('batchesTable');
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById('batchNoMatchRow');
    const searchInput = document.getElementById('batchSearchInput');
    const prodFilter = document.getElementById('batchProductFilter');
    const statusFilter = document.getElementById('batchStatusFilter');
    const bar = document.getElementById('batchPaginationBar');
    const info = document.getElementById('batchPaginationInfo');
    const controls = document.getElementById('batchPaginationControls');

    if (allRows.length === 0) return;

    const PER_PAGE = 8;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyFilter() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const prod = prodFilter ? prodFilter.value : '';
      const st = statusFilter ? statusFilter.value : '';

      filteredRows = allRows.filter(function (row) {
        const matchText = q === '' || (row.getAttribute('data-search') || '').includes(q);
        const matchProd = prod === '' || (row.getAttribute('data-product') || '') === prod;
        const matchSt   = st === '' || (row.getAttribute('data-status') || '') === st;
        return matchText && matchProd && matchSt;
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
        '</strong> batch (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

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
    if (prodFilter) prodFilter.addEventListener('change', applyFilter);
    if (statusFilter) statusFilter.addEventListener('change', applyFilter);
    renderPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>