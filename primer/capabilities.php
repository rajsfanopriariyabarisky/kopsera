<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Profil & Kapabilitas Usaha Primer';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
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
        }
    } catch (Throwable $e) {
        $flashError = $e->getMessage();
    }
}

$coopStmt = $db->prepare("SELECT * FROM cooperatives WHERE id = :pid LIMIT 1");
$coopStmt->execute([':pid' => $primerId]);
$coop = $coopStmt->fetch();

$capsStmt = $db->prepare("
    SELECT
        ppc.*,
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

$catalogItems = $db->query("SELECT id, sku, name, unit FROM products_catalog WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Profil Badan Hukum &amp; Kontak Operasional Koperasi</h2>
    <span class="badge badge-success"><?= e($coop['coop_code']) ?></span>
  </div>
  <form method="POST" action="">
    <?= csrfField() ?>
    <input type="hidden" name="form_action" value="update_profile">

    <div class="form-grid">
      <div class="form-group">
        <label class="form-label">Nama Resmi Koperasi</label>
        <input type="text" class="form-control" value="<?= e($coop['name']) ?>" readonly style="background: var(--bg-subtle);">
      </div>
      <div class="form-group">
        <label class="form-label">Nomor AHU &amp; NIB</label>
        <input type="text" class="form-control" value="<?= e($coop['legal_doc_number'] . ' | NIB: ' . $coop['nib']) ?>" readonly style="background: var(--bg-subtle);">
      </div>
    </div>

    <div class="form-grid">
      <div class="form-group">
        <label class="form-label">Jumlah Anggota Petani / Peternak</label>
        <input type="number" name="member_count" class="form-control" min="1" value="<?= (int) $coop['member_count'] ?>" required>
      </div>
      <div class="form-group">
        <label class="form-label">Nomor Telepon / WhatsApp Pengurus</label>
        <input type="text" name="contact_phones" class="form-control" value="<?= e($coop['contact_phones']) ?>" required>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Alamat Gudang &amp; Kantor Koperasi</label>
      <textarea name="address" class="form-control" rows="2" required><?= e($coop['address']) ?></textarea>
    </div>

    <div class="form-grid">
      <div class="form-group">
        <label class="form-label">Website (Opsional)</label>
        <input type="text" name="website" class="form-control" value="<?= e($coop['website'] ?? '') ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Media Sosial (Opsional)</label>
        <input type="text" name="social_media" class="form-control" value="<?= e($coop['social_media'] ?? '') ?>">
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Narasi Profil Singkat Koperasi</label>
      <textarea name="profile_narrative" class="form-control" rows="2"><?= e($coop['profile_narrative'] ?? '') ?></textarea>
    </div>

    <button type="submit" class="btn btn-primary">Simpan Perubahan Profil</button>
  </form>
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Kapabilitas Komoditas &amp; Produk Olahan Terdaftar</h2>
    <button type="button" class="btn btn-primary btn-sm" onclick="Kopsera.openModal('modalAddCap')">+ Tambah Kapabilitas</button>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Komoditas / Produk</th>
          <th>Grade &amp; Merek</th>
          <th>Kapasitas &amp; MOQ</th>
          <th>Legalitas / Masa Simpan</th>
          <th>Rentang HPP Dasar</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($capabilities as $c): ?>
          <tr>
            <td>
              <strong><?= e($c['product_name']) ?></strong><br>
              <span class="badge <?= $c['category_type'] === 'RAW_COMMODITY' ? 'badge-neutral' : 'badge-info' ?>">
                <?= $c['category_type'] === 'RAW_COMMODITY' ? 'Bahan Mentah' : 'Produk Olahan' ?>
              </span>
            </td>
            <td>
              Grade: <strong><?= e($c['grade_available']) ?></strong><br>
              <small style="color: var(--text-muted);">Merek: <?= e($c['brand_name'] ?? '-') ?></small>
            </td>
            <td>
              <strong><?= e($c['supply_capacity_text']) ?></strong><br>
              <small style="color: var(--text-muted);">MOQ: <?= e($c['min_order_note'] ?? '-') ?></small>
            </td>
            <td>
              <?= e($c['permits_certifications'] ?? '-') ?><br>
              <small style="color: var(--text-muted);">Simpan: <?= e($c['shelf_life_info'] ?? '-') ?></small>
            </td>
            <td>
              <strong><?= formatRupiah($c['base_price_min']) ?></strong>
              <?php if ((float) $c['base_price_max'] > (float) $c['base_price_min']): ?>
                &ndash; <strong><?= formatRupiah($c['base_price_max']) ?></strong>
              <?php endif; ?>
              / <?= e($c['unit']) ?><br>
              <small style="color: var(--text-muted);"><?= e($c['pricing_mode']) ?></small>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Tambah Kapabilitas -->
<div id="modalAddCap" class="modal-backdrop">
  <div class="modal-box" style="max-width: 600px;">
    <div class="modal-header">
      <h3 class="card-title">Tambah Kapabilitas Produk Koperasi</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalAddCap">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="add_capability">

      <div class="form-group">
        <label class="form-label">Item Master Katalog</label>
        <select name="product_id" class="form-control" required>
          <?php foreach ($catalogItems as $ci): ?>
            <option value="<?= (int) $ci['id'] ?>"><?= e($ci['sku'] . ' — ' . $ci['name'] . ' (' . $ci['unit'] . ')') ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Merek / Label Unit Usaha</label>
          <input type="text" name="brand_name" class="form-control" placeholder="Nama merek produk">
        </div>
        <div class="form-group">
          <label class="form-label">Grade / Varian Tersedia</label>
          <input type="text" name="grade_available" class="form-control" required placeholder="Contoh: Grade A, Grade B">
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Kapasitas Pasokan</label>
          <input type="text" name="supply_capacity_text" class="form-control" required placeholder="Contoh: 10 ton / bulan">
        </div>
        <div class="form-group">
          <label class="form-label">Estimasi Numerik / Bulan</label>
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
          <label class="form-label">Harga Dasar Minimum / HPP (Rp)</label>
          <input type="number" name="base_price_min" class="form-control" min="1" step="1" required>
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Harga Dasar Maksimum (Rp, Opsional)</label>
          <input type="number" name="base_price_max" class="form-control" min="0" step="1">
        </div>
        <div class="form-group">
          <label class="form-label">Sertifikasi / Perizinan</label>
          <input type="text" name="permits_certifications" class="form-control" placeholder="Halal, PIRT, BPOM, SKKH">
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Masa Simpan</label>
          <input type="text" name="shelf_life_info" class="form-control" placeholder="Contoh: Segar / 6 bulan">
        </div>
        <div class="form-group">
          <label class="form-label">Catatan Minimum Order (MOQ)</label>
          <input type="text" name="min_order_note" class="form-control" placeholder="Contoh: Minimum 500 kg">
        </div>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalAddCap">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Kapabilitas</button>
      </div>
    </form>
  </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>