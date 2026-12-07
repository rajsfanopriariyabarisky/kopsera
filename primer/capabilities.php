<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Profil & Kapabilitas Usaha Primer';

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
        if ($action === 'update_profile') {
            $memberCount = max(1, (int) ($_POST['member_count'] ?? 1));
            $phones = trim($_POST['contact_phones'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $website = trim($_POST['website'] ?? '');
            $social = trim($_POST['social_media'] ?? '');
            $narrative = trim($_POST['profile_narrative'] ?? '');

            if ($phones === '' || $address === '') {
                throw new RuntimeException('Nomor kontak dan alamat koperasi wajib diisi.');
            }

            $upd = $db->prepare("
                UPDATE cooperatives
                SET member_count = :members,
                    contact_phones = :phones,
                    address = :addr,
                    website = :web,
                    social_media = :soc,
                    profile_narrative = :narr
                WHERE id = :pid AND type = 'PRIMER'
            ");
            $upd->execute([
                ':members' => $memberCount,
                ':phones'  => $phones,
                ':addr'    => $address,
                ':web'     => $website !== '' ? $website : null,
                ':soc'     => $social !== '' ? $social : null,
                ':narr'    => $narrative !== '' ? $narrative : null,
                ':pid'     => $primerId,
            ]);
            $flashSuccess = 'Profil operasional koperasi berhasil diperbarui.';
        } elseif ($action === 'add_capability') {
            $productId = (int) ($_POST['product_id'] ?? 0);
            $brandName = trim($_POST['brand_name'] ?? '');
            $gradeAvail = trim($_POST['grade_available'] ?? '');
            $permits = trim($_POST['permits_certifications'] ?? '-');
            $shelfLife = trim($_POST['shelf_life_info'] ?? '');
            $capText = trim($_POST['supply_capacity_text'] ?? '');
            $monthlyNum = max(0.0, (float) ($_POST['monthly_capacity_numeric'] ?? 0));
            $moqQty = max(0.0, (float) ($_POST['min_order_qty'] ?? 0));
            $moqNote = trim($_POST['min_order_note'] ?? '');
            $pricingMode = $_POST['pricing_mode'] ?? 'FIXED_BASE';
            $priceMin = round((float) ($_POST['base_price_min'] ?? 0), 2);
            $priceMax = round((float) ($_POST['base_price_max'] ?? $priceMin), 2);

            if ($productId <= 0 || $gradeAvail === '' || $capText === '' || $priceMin <= 0) {
                throw new RuntimeException('Item katalog, grade tersedia, teks kapasitas, dan harga dasar minimum wajib diisi.');
            }
            if (!in_array($pricingMode, ['API_FOLLOW', 'FIXED_BASE', 'NEGOTIABLE_RANGE'], true)) {
                throw new RuntimeException('Mode harga tidak valid.');
            }
            if ($priceMax < $priceMin) {
                $priceMax = $priceMin;
            }

            $ins = $db->prepare("
                INSERT INTO primer_product_capabilities (
                    primer_id, product_id, brand_name, grade_available, permits_certifications,
                    shelf_life_info, supply_capacity_text, monthly_capacity_numeric,
                    min_order_qty, min_order_note, pricing_mode, base_price_min, base_price_max, is_active
                ) VALUES (
                    :pid, :prod_id, :brand, :grade, :permits,
                    :shelf, :cap_txt, :cap_num,
                    :moq_qty, :moq_note, :pmode, :pmin, :pmax, 1
                )
            ");
            $ins->execute([
                ':pid'      => $primerId,
                ':prod_id'  => $productId,
                ':brand'    => $brandName !== '' ? $brandName : null,
                ':grade'    => $gradeAvail,
                ':permits'  => $permits !== '' ? $permits : '-',
                ':shelf'    => $shelfLife !== '' ? $shelfLife : null,
                ':cap_txt'  => $capText,
                ':cap_num'  => $monthlyNum,
                ':moq_qty'  => $moqQty,
                ':moq_note' => $moqNote !== '' ? $moqNote : null,
                ':pmode'    => $pricingMode,
                ':pmin'     => $priceMin,
                ':pmax'     => $priceMax,
            ]);
            $flashSuccess = 'Kapabilitas komoditas/produk baru berhasil ditambahkan.';
        } elseif ($action === 'toggle_capability') {
            $capId = (int) ($_POST['capability_id'] ?? 0);
            $targetActive = ((int) ($_POST['target_active'] ?? 0)) === 1 ? 1 : 0;

            if ($capId <= 0) {
                throw new RuntimeException('Data kapabilitas tidak valid.');
            }

            $tog = $db->prepare("
                UPDATE primer_product_capabilities
                SET is_active = :act
                WHERE id = :cid AND primer_id = :pid
            ");
            $tog->execute([
                ':act' => $targetActive,
                ':cid' => $capId,
                ':pid' => $primerId,
            ]);

            $flashSuccess = $targetActive === 1
                ? 'Kapabilitas komoditas berhasil diaktifkan kembali.'
                : 'Kapabilitas komoditas dinonaktifkan sementara.';
        }
    } catch (Throwable $e) {
        $flashError = $e->getMessage();
    }
}

$coopStmt = $db->prepare("SELECT * FROM cooperatives WHERE id = :pid AND type = 'PRIMER' LIMIT 1");
$coopStmt->execute([':pid' => $primerId]);
$coop = $coopStmt->fetch();
if (!$coop) {
    throw new RuntimeException('Data Koperasi Primer tidak ditemukan.');
}

$capsStmt = $db->prepare("
    SELECT
        ppc.*,
        pc.sku,
        pc.name AS product_name,
        pc.category_type,
        pc.unit
    FROM primer_product_capabilities ppc
    INNER JOIN products_catalog pc ON ppc.product_id = pc.id
    WHERE ppc.primer_id = :pid
    ORDER BY ppc.is_active DESC, pc.name ASC
");
$capsStmt->execute([':pid' => $primerId]);
$capabilities = $capsStmt->fetchAll();

$catalogItems = $db->query("SELECT id, sku, name, unit, category_type FROM products_catalog WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

// Ringkasan KPI Profil & Kapabilitas
$activeCapsCount = 0;
$rawCapsCount = 0;
$processedCapsCount = 0;
$totalMonthlyCapacity = 0.0;

foreach ($capabilities as $capStat) {
    if ((int) ($capStat['is_active'] ?? 0) === 1) {
        $activeCapsCount++;
        $totalMonthlyCapacity += (float) ($capStat['monthly_capacity_numeric'] ?? 0);
    }
    if (($capStat['category_type'] ?? '') === 'RAW_COMMODITY') {
        $rawCapsCount++;
    } else {
        $processedCapsCount++;
    }
}

$hasBank = !empty($coop['bank_account_number']);
$score = (float) ($coop['reliability_score'] ?? 100);
$verStatus = (string) ($coop['verification_status'] ?? 'VERIFIED');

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
  .cap-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .cap-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .cap-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .cap-kpi-card.is-lime::after {
    background: var(--kp-lime);
  }

  .cap-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .cap-kpi-val {
    font-size: 1.24rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .cap-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
  }

  /* Card & Profile Layout */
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

  .legal-banner-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
    gap: 0.85rem;
    padding: 0.95rem 1.05rem;
    background: #f4f8f5;
    border: 1px solid #d5e4d9;
    border-radius: 12px;
    margin-bottom: 1.15rem;
  }

  .legal-meta-item {
    font-size: 0.82rem;
    line-height: 1.45;
  }

  .legal-meta-label {
    display: block;
    font-size: 0.71rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.15rem;
  }

  .legal-meta-val {
    font-weight: 700;
    color: var(--kp-forest-900);
  }

  .form-control[readonly] {
    background: #f4f7f5;
    color: var(--kp-text-sub);
    border-color: var(--kp-border);
    cursor: not-allowed;
  }

  /* Toolbar Tabel Kapabilitas */
  .cap-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
  }

  .cap-search-input,
  .cap-cat-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .cap-search-input {
    min-width: 235px;
  }

  .cap-search-input:focus,
  .cap-cat-select:focus {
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

  .sku-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.16rem 0.56rem;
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

  .col-product {
    min-width: 210px;
  }

  .col-grade {
    min-width: 165px;
  }

  .col-cap {
    min-width: 185px;
  }

  .col-permit {
    min-width: 180px;
  }

  .row-inactive {
    opacity: 0.65;
    background: #fafcfb;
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
    .cap-toolbar-right,
    .cap-search-input,
    .cap-cat-select {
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

<!-- 1. KPI Strip Profil & Kapabilitas -->
<div class="cap-kpi-grid">
  <div class="cap-kpi-card">
    <div class="cap-kpi-label">Basis Anggota Binaan</div>
    <div class="cap-kpi-val"><?= number_format((int) ($coop['member_count'] ?? 0), 0, ',', '.') ?> Anggota</div>
    <div class="cap-kpi-sub">Kecamatan <?= e((string) ($coop['district'] ?? '-')) ?> &bull; Status: <?= e($verStatus) ?></div>
  </div>
  <div class="cap-kpi-card is-lime">
    <div class="cap-kpi-label">Kapabilitas Komoditas Aktif</div>
    <div class="cap-kpi-val"><?= number_format($activeCapsCount, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">dari <?= count($capabilities) ?> Item</small></div>
    <div class="cap-kpi-sub"><?= $rawCapsCount ?> bahan mentah &bull; <?= $processedCapsCount ?> produk olahan</div>
  </div>
  <div class="cap-kpi-card">
    <div class="cap-kpi-label">Estimasi Kapasitas Bulanan</div>
    <div class="cap-kpi-val"><?= number_format($totalMonthlyCapacity, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Unit / Bln</small></div>
    <div class="cap-kpi-sub">Akumulasi kapasitas item aktif koperasi</div>
  </div>
  <div class="cap-kpi-card is-lime">
    <div class="cap-kpi-label">Rekening Kliring BAST</div>
    <div class="cap-kpi-val"><?= $hasBank ? e((string) ($coop['bank_name'] ?? 'Terdaftar')) : 'Belum Diisi' ?></div>
    <div class="cap-kpi-sub">
      <?= $hasBank
          ? e((string) $coop['bank_account_number']) . ' (a.n. ' . e((string) ($coop['bank_account_holder'] ?? '-')) . ')'
          : 'Daftarkan nomor rekening resmi melalui Sekunder' ?>
    </div>
  </div>
</div>

<!-- 2. Profil Badan Hukum & Kontak Operasional -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">1. Profil Badan Hukum &amp; Kontak Operasional Koperasi</h2>
      <p class="card-subtitle">Data legalitas dan rekening dikunci oleh Koperasi Sekunder; perbarui kontak pengurus dan kapasitas anggota di bawah ini</p>
    </div>
    <div style="display: flex; align-items: center; gap: 0.45rem; flex-wrap: wrap;">
      <span class="badge badge-neutral">Skor Reputasi: <?= number_format($score, 0) ?>/100</span>
      <span class="badge badge-success"><?= e((string) ($coop['coop_code'] ?? '-')) ?></span>
    </div>
  </div>

  <div class="legal-banner-grid">
    <div class="legal-meta-item">
      <span class="legal-meta-label">Nama Badan Hukum Koperasi</span>
      <span class="legal-meta-val"><?= e((string) ($coop['name'] ?? '-')) ?></span>
    </div>
    <div class="legal-meta-item">
      <span class="legal-meta-label">Nomor AHU &amp; NIB</span>
      <span class="legal-meta-val"><?= e((string) ($coop['legal_doc_number'] ?? '-')) ?> &bull; NIB: <?= e((string) ($coop['nib'] ?? '-')) ?></span>
    </div>
    <div class="legal-meta-item">
      <span class="legal-meta-label">Rekening Kliring Pencairan</span>
      <span class="legal-meta-val">
        <?php if ($hasBank): ?>
          <?= e((string) ($coop['bank_name'] ?? '-')) ?> &mdash; <?= e((string) $coop['bank_account_number']) ?>
        <?php else: ?>
          <span style="color: #b45309;">Belum terdaftar (Hubungi Admin Sekunder)</span>
        <?php endif; ?>
      </span>
    </div>
  </div>

  <form method="POST" action="">
    <?= csrfField() ?>
    <input type="hidden" name="form_action" value="update_profile">

    <div class="form-grid">
      <div class="form-group">
        <label class="form-label">Jumlah Anggota Petani / Peternak Aktif</label>
        <input type="number" name="member_count" class="form-control" min="1" value="<?= (int) ($coop['member_count'] ?? 1) ?>" required>
        <span class="form-hint">Digunakan Sekunder sebagai indikator kapasitas produksi koperasi.</span>
      </div>
      <div class="form-group">
        <label class="form-label">Nomor Telepon / WhatsApp Pengurus</label>
        <input type="text" name="contact_phones" class="form-control" value="<?= e((string) ($coop['contact_phones'] ?? '')) ?>" required placeholder="Contoh: 0812-xxxx-xxxx">
        <span class="form-hint">Kontak koordinasi penjemputan logistik dan konfirmasi H-2.</span>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Alamat Lengkap Gudang / Titik Kumpul &amp; Kantor Koperasi</label>
      <textarea name="address" class="form-control" rows="2" required><?= e((string) ($coop['address'] ?? '')) ?></textarea>
    </div>

    <div class="form-grid">
      <div class="form-group">
        <label class="form-label">Website Koperasi (Opsional)</label>
        <input type="text" name="website" class="form-control" value="<?= e((string) ($coop['website'] ?? '')) ?>" placeholder="https://...">
      </div>
      <div class="form-group">
        <label class="form-label">Media Sosial (Opsional)</label>
        <input type="text" name="social_media" class="form-control" value="<?= e((string) ($coop['social_media'] ?? '')) ?>" placeholder="@koperasiprimer">
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Narasi Profil &amp; Keunggulan Sentra Produksi</label>
      <textarea name="profile_narrative" class="form-control" rows="2" placeholder="Jelaskan komoditas unggulan, ketinggian lahan, atau fasilitas pascapanen koperasi Anda..."><?= e((string) ($coop['profile_narrative'] ?? '')) ?></textarea>
    </div>

    <div style="display: flex; justify-content: flex-end;">
      <button type="submit" class="btn btn-primary">Simpan Perubahan Profil</button>
    </div>
  </form>
</div>

<!-- 3. Kapabilitas Komoditas & Produk Olahan Terdaftar -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">2. Kapabilitas Komoditas &amp; Produk Olahan Terdaftar</h2>
      <p class="card-subtitle">Tiket permintaan Buyer di bursa hanya muncul untuk komoditas yang aktif terdaftar di tabel ini</p>
    </div>
    <div class="cap-toolbar-right">
      <input type="text" id="capSearchInput" class="cap-search-input" placeholder="Cari komoditas, SKU, grade, atau merek...">
      <select id="capCategoryFilter" class="cap-cat-select">
        <option value="">Semua Kategori</option>
        <option value="RAW_COMMODITY">Bahan Mentah</option>
        <option value="PROCESSED_PRODUCT">Produk Olahan</option>
      </select>
      <button type="button" class="btn btn-primary btn-sm" onclick="openAddCapModal()">+ Tambah Kapabilitas</button>
    </div>
  </div>

  <div class="table-wrap">
    <table id="capabilitiesTable">
      <thead>
        <tr>
          <th>Komoditas / Produk</th>
          <th>Grade &amp; Merek</th>
          <th>Kapasitas &amp; MOQ</th>
          <th>Legalitas / Masa Simpan</th>
          <th>Rentang HPP Dasar</th>
          <th>Status &amp; Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($capabilities)): ?>
          <tr data-empty-row="true">
            <td colspan="6" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada kapabilitas komoditas terdaftar. Klik <strong>+ Tambah Kapabilitas</strong> agar tiket permintaan Buyer muncul di bursa Anda.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($capabilities as $c): ?>
            <?php
              $isActive = ((int) ($c['is_active'] ?? 0)) === 1;
              $catType = (string) ($c['category_type'] ?? 'RAW_COMMODITY');
              $rowSearch = strtolower(
                  ($c['sku'] ?? '') . ' ' .
                  ($c['product_name'] ?? '') . ' ' .
                  ($c['grade_available'] ?? '') . ' ' .
                  ($c['brand_name'] ?? '') . ' ' .
                  ($c['permits_certifications'] ?? '')
              );
            ?>
            <tr
              class="<?= $isActive ? '' : 'row-inactive' ?>"
              data-search="<?= e($rowSearch) ?>"
              data-category="<?= e($catType) ?>">
              <td class="col-product">
                <?php if (!empty($c['sku'])): ?>
                  <span class="sku-pill"><?= e((string) $c['sku']) ?></span><br>
                <?php endif; ?>
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($c['product_name'] ?? '-')) ?></strong><br>
                <span class="badge <?= $catType === 'RAW_COMMODITY' ? 'badge-neutral' : 'badge-info' ?>" style="margin-top: 0.25rem;">
                  <?= $catType === 'RAW_COMMODITY' ? 'Bahan Mentah' : 'Produk Olahan' ?>
                </span>
              </td>
              <td class="col-grade">
                Grade: <strong style="color: var(--kp-forest-900);"><?= e((string) ($c['grade_available'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-muted);">Merek: <?= e((string) ($c['brand_name'] ?? '-')) ?></small>
              </td>
              <td class="col-cap">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($c['supply_capacity_text'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-muted);">MOQ: <?= e((string) ($c['min_order_note'] ?? '-')) ?></small>
              </td>
              <td class="col-permit">
                <strong style="color: var(--kp-text-sub);"><?= e((string) ($c['permits_certifications'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-muted);">Simpan: <?= e((string) ($c['shelf_life_info'] ?? '-')) ?></small>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-800);"><?= formatRupiah($c['base_price_min']) ?></strong>
                <?php if ((float) ($c['base_price_max'] ?? 0) > (float) ($c['base_price_min'] ?? 0)): ?>
                  &ndash; <strong style="color: var(--kp-forest-800);"><?= formatRupiah($c['base_price_max']) ?></strong>
                <?php endif; ?>
                / <?= e((string) ($c['unit'] ?? '-')) ?><br>
                <small style="color: var(--kp-text-muted);"><?= e((string) ($c['pricing_mode'] ?? '-')) ?></small>
              </td>
              <td class="col-nowrap">
                <?php if ($isActive): ?>
                  <span class="badge badge-success">AKTIF</span>
                <?php else: ?>
                  <span class="badge badge-neutral">NONAKTIF</span>
                <?php endif; ?>
                <form method="POST" action="" style="margin-top: 0.4rem;">
                  <?= csrfField() ?>
                  <input type="hidden" name="form_action" value="toggle_capability">
                  <input type="hidden" name="capability_id" value="<?= (int) ($c['id'] ?? 0) ?>">
                  <input type="hidden" name="target_active" value="<?= $isActive ? '0' : '1' ?>">
                  <button type="submit" class="btn btn-secondary btn-sm">
                    <?= $isActive ? 'Nonaktifkan' : 'Aktifkan' ?>
                  </button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="capNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="6" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada kapabilitas komoditas yang sesuai dengan pencarian atau filter kategori Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="capPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="capPaginationInfo" class="kp-pagination-info"></div>
      <div id="capPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- Modal Tambah Kapabilitas -->
<div id="modalAddCap" class="modal-backdrop">
  <div class="modal-box" style="max-width: 620px;">
    <div class="modal-header">
      <h3 class="card-title">Tambah Kapabilitas Produk Koperasi</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeAddCapModal()">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="add_capability">

      <div class="form-group">
        <label class="form-label">Item Master Katalog Kopsera</label>
        <select name="product_id" id="cap_product_select" class="form-control" onchange="syncCapUnitLabel()" required>
          <?php foreach ($catalogItems as $ci): ?>
            <option
              value="<?= (int) $ci['id'] ?>"
              data-unit="<?= e((string) ($ci['unit'] ?? 'unit')) ?>">
              <?= e((string) $ci['sku'] . ' — ' . (string) $ci['name'] . ' (' . (string) $ci['unit'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Merek / Label Unit Usaha (Opsional)</label>
          <input type="text" name="brand_name" class="form-control" placeholder="Contoh: Tani Mukti Garut">
        </div>
        <div class="form-group">
          <label class="form-label">Grade / Varian Tersedia</label>
          <input type="text" name="grade_available" class="form-control" required placeholder="Contoh: Grade A, Grade B / Super">
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Deskripsi Kapasitas Pasokan</label>
          <input type="text" name="supply_capacity_text" class="form-control" required placeholder="Contoh: 10 ton / bulan">
        </div>
        <div class="form-group">
          <label class="form-label" id="cap_monthly_label">Estimasi Numerik per Bulan</label>
          <input type="number" name="monthly_capacity_numeric" class="form-control" min="0" step="1" value="1000">
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Mode Harga Dasar</label>
          <select name="pricing_mode" class="form-control" required>
            <option value="FIXED_BASE">FIXED_BASE (Harga Dasar Tetap)</option>
            <option value="API_FOLLOW">API_FOLLOW (Mengikuti Referensi Pasar)</option>
            <option value="NEGOTIABLE_RANGE">NEGOTIABLE_RANGE (Rentang Negosiasi)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label" id="cap_pmin_label">Harga Dasar Minimum / HPP (Rp)</label>
          <input type="number" name="base_price_min" class="form-control" min="1" step="1" required placeholder="Contoh: 14500">
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Harga Dasar Maksimum (Rp, Opsional)</label>
          <input type="number" name="base_price_max" class="form-control" min="0" step="1" placeholder="Kosongkan jika harga tunggal">
        </div>
        <div class="form-group">
          <label class="form-label">Sertifikasi / Perizinan</label>
          <input type="text" name="permits_certifications" class="form-control" placeholder="Halal, PIRT, BPOM, SKKH, Prima-3">
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Masa Simpan / Kondisi</label>
          <input type="text" name="shelf_life_info" class="form-control" placeholder="Contoh: Segar 7 hari / Beku 6 bulan">
        </div>
        <div class="form-group">
          <label class="form-label">Catatan Minimum Order (MOQ)</label>
          <input type="text" name="min_order_note" class="form-control" placeholder="Contoh: Minimum 500 kg per kirim">
        </div>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeAddCapModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Kapabilitas</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openAddCapModal() {
    syncCapUnitLabel();
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalAddCap');
    } else {
      document.getElementById('modalAddCap').classList.add('open');
    }
  }

  function closeAddCapModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalAddCap');
    } else {
      document.getElementById('modalAddCap').classList.remove('open');
    }
  }

  function syncCapUnitLabel() {
    const sel = document.getElementById('cap_product_select');
    if (!sel || sel.options.length === 0) return;
    const unit = sel.options[sel.selectedIndex].getAttribute('data-unit') || 'satuan';
    const monthlyLbl = document.getElementById('cap_monthly_label');
    const pminLbl = document.getElementById('cap_pmin_label');
    if (monthlyLbl) monthlyLbl.textContent = 'Estimasi Numerik (' + unit + ' / bulan)';
    if (pminLbl) pminLbl.textContent = 'Harga Dasar Min / HPP (Rp / ' + unit + ')';
  }

  document.addEventListener('DOMContentLoaded', function () {
    syncCapUnitLabel();

    const table = document.getElementById('capabilitiesTable');
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById('capNoMatchRow');
    const searchInput = document.getElementById('capSearchInput');
    const catFilter = document.getElementById('capCategoryFilter');
    const bar = document.getElementById('capPaginationBar');
    const info = document.getElementById('capPaginationInfo');
    const controls = document.getElementById('capPaginationControls');

    if (allRows.length === 0) return;

    const PER_PAGE = 6;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyFilter() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const cat = catFilter ? catFilter.value : '';

      filteredRows = allRows.filter(function (row) {
        const matchText = q === '' || (row.getAttribute('data-search') || '').includes(q);
        const matchCat = cat === '' || (row.getAttribute('data-category') || '') === cat;
        return matchText && matchCat;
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
        '</strong> kapabilitas (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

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
    if (catFilter) catFilter.addEventListener('change', applyFilter);
    renderPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>