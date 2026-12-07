<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Master Katalog & Harga API Komoditas';

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'override_api_price') {
            $productId = (int) ($_POST['product_id'] ?? 0);
            $newPrice = (float) ($_POST['new_price'] ?? 0);
            $sourceLabel = trim($_POST['source_name'] ?? 'Manual Override Operator Sekunder');
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($newPrice <= 0) {
                throw new RuntimeException('Harga acuan komoditas harus lebih besar dari 0.');
            }
            if ($reason === '') {
                throw new RuntimeException('Alasan penetapan/override harga wajib diisi.');
            }

            $stmtOld = $db->prepare("SELECT * FROM products_catalog WHERE id = :id LIMIT 1");
            $stmtOld->execute([':id' => $productId]);
            $prod = $stmtOld->fetch();
            if (!$prod) {
                throw new RuntimeException('Produk katalog tidak ditemukan.');
            }

            $db->beginTransaction();

            $upd = $db->prepare("
                UPDATE products_catalog
                SET last_api_price = :price,
                    last_api_updated_at = NOW()
                WHERE id = :id
            ");
            $upd->execute([':price' => $newPrice, ':id' => $productId]);

            $insLog = $db->prepare("
                INSERT INTO commodity_price_logs (product_id, source_name, price)
                VALUES (:pid, :src, :price)
            ");
            $insLog->execute([
                ':pid'   => $productId,
                ':src'   => $sourceLabel,
                ':price' => $newPrice,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'products_catalog',
                $productId,
                'OVERRIDE_COMMODITY_REFERENCE_PRICE',
                ['last_api_price' => $prod['last_api_price']],
                ['last_api_price' => $newPrice, 'source' => $sourceLabel],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Harga acuan ' . $prod['name'] . ' berhasil diperbarui menjadi ' . formatRupiah($newPrice) . '.';
        } elseif ($action === 'add_product') {
            $sku = strtoupper(trim($_POST['sku'] ?? ''));
            $name = trim($_POST['name'] ?? '');
            $categoryType = $_POST['category_type'] ?? 'PROCESSED_GOOD';
            $unit = trim($_POST['unit'] ?? 'kg');
            $gradeOptions = trim($_POST['grade_options'] ?? '');
            $apiCode = trim($_POST['external_api_code'] ?? '');
            $initPrice = (float) ($_POST['initial_price'] ?? 0);

            if ($sku === '' || $name === '' || $unit === '' || $gradeOptions === '') {
                throw new RuntimeException('SKU, nama item, satuan, dan opsi grade wajib diisi.');
            }
            if (!in_array($categoryType, ['RAW_COMMODITY', 'PROCESSED_GOOD'], true)) {
                throw new RuntimeException('Kategori produk tidak valid.');
            }

            $db->beginTransaction();

            $ins = $db->prepare("
                INSERT INTO products_catalog (
                    sku, name, category_type, unit, grade_options, external_api_code, last_api_price, last_api_updated_at
                ) VALUES (
                    :sku, :name, :cat, :unit, :grades, :api_code, :price, IF(:has_price > 0, NOW(), NULL)
                )
            ");
            $ins->execute([
                ':sku'       => $sku,
                ':name'      => $name,
                ':cat'       => $categoryType,
                ':unit'      => $unit,
                ':grades'    => $gradeOptions,
                ':api_code'  => ($categoryType === 'RAW_COMMODITY' && $apiCode !== '') ? $apiCode : null,
                ':price'     => $initPrice > 0 ? $initPrice : null,
                ':has_price' => $initPrice > 0 ? 1 : 0,
            ]);
            $newProdId = (int) $db->lastInsertId();

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'products_catalog',
                $newProdId,
                'CREATE_CATALOG_ITEM',
                null,
                ['sku' => $sku, 'name' => $name, 'category_type' => $categoryType],
                'Penambahan item baru ke master katalog Kopsera Garut.'
            );

            $db->commit();
            $flashSuccess = 'Item baru (' . $name . ') berhasil ditambahkan ke katalog.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$products = $db->query("
    SELECT
        pc.*,
        TIMESTAMPDIFF(HOUR, pc.last_api_updated_at, NOW()) AS hours_since_update,
        COUNT(DISTINCT ppc.primer_id) AS supplier_count
    FROM products_catalog pc
    LEFT JOIN primer_product_capabilities ppc ON ppc.product_id = pc.id AND ppc.is_active = 1
    GROUP BY pc.id
    ORDER BY pc.category_type ASC, pc.id ASC
")->fetchAll();

$priceLogs = $db->query("
    SELECT cpl.*, pc.name AS product_name, pc.unit
    FROM commodity_price_logs cpl
    INNER JOIN products_catalog pc ON cpl.product_id = pc.id
    ORDER BY cpl.recorded_at DESC
    LIMIT 10
")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .header-actions {
    display: flex;
    gap: 0.5rem;
    flex-wrap: wrap;
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Master Komoditas Mentah & Produk Olahan Koperasi Primer</h2>
    <div class="header-actions">
      <button type="button" class="btn btn-primary btn-sm" onclick="Kopsera.openModal('modalAddProduct')">+ Tambah Item Katalog</button>
    </div>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>SKU & Nama Item</th>
          <th>Kategori</th>
          <th>Satuan & Grade</th>
          <th>Primer Pemasok</th>
          <th>Harga Acuan API / Baseline</th>
          <th>Status Circuit Breaker</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($products as $pr): ?>
          <?php
            $isRaw = ($pr['category_type'] === 'RAW_COMMODITY');
            $hoursOld = $pr['hours_since_update'] !== null ? (int) $pr['hours_since_update'] : 999;
            $isStale = $isRaw && ($hoursOld >= API_STALE_HOURS);
          ?>
          <tr>
            <td>
              <strong><?= e($pr['sku']) ?></strong><br>
              <?= e($pr['name']) ?>
            </td>
            <td>
              <span class="badge <?= $isRaw ? 'badge-neutral' : 'badge-info' ?>">
                <?= $isRaw ? 'Bahan Mentah (API)' : 'Produk Olahan Primer' ?>
              </span>
            </td>
            <td>
              Satuan: <strong><?= e($pr['unit']) ?></strong><br>
              <small style="color: var(--text-secondary);"><?= e($pr['grade_options']) ?></small>
            </td>
            <td><?= (int) $pr['supplier_count'] ?> Koperasi Primer</td>
            <td>
              <?php if ($pr['last_api_price'] !== null): ?>
                <strong><?= formatRupiah($pr['last_api_price']) ?> / <?= e($pr['unit']) ?></strong><br>
                <small style="color: var(--text-muted);">Update: <?= e($pr['last_api_updated_at']) ?></small>
              <?php else: ?>
                <span style="color: var(--text-muted);">Mengacu HPP / Harga Primer</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if (!$isRaw): ?>
                <span class="badge badge-neutral">Non-API (HPP Primer)</span>
              <?php elseif ($isStale): ?>
                <span class="badge badge-danger">STALE (&gt; <?= API_STALE_HOURS ?> Jam)</span>
              <?php else: ?>
                <span class="badge badge-success">FRESH (<?= $hoursOld ?>j lalu)</span>
              <?php endif; ?>
            </td>
            <td>
              <button
                type="button"
                class="btn btn-secondary btn-sm"
                onclick='openOverrideModal(<?= json_encode([
                    "id"    => (int) $pr["id"],
                    "name"  => $pr["name"],
                    "unit"  => $pr["unit"],
                    "price" => (float) ($pr["last_api_price"] ?? 0),
                ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                Set / Override Harga
              </button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Riwayat Log Pembaruan Harga Komoditas</h2>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Waktu Tercatat</th>
          <th>Komoditas</th>
          <th>Harga Acuan</th>
          <th>Sumber Pembaruan</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($priceLogs)): ?>
          <tr>
            <td colspan="4" style="text-align: center; color: var(--text-muted);">Belum ada riwayat perubahan harga tercatat.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($priceLogs as $log): ?>
            <tr>
              <td><?= e($log['recorded_at']) ?></td>
              <td><?= e($log['product_name']) ?></td>
              <td><strong><?= formatRupiah($log['price']) ?> / <?= e($log['unit']) ?></strong></td>
              <td><?= e($log['source_name']) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Override Harga Acuan -->
<div id="modalOverridePrice" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="overrideModalTitle">Update Harga Acuan Komoditas</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalOverridePrice">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="override_api_price">
      <input type="hidden" name="product_id" id="ovr_product_id">

      <div class="form-group">
        <label class="form-label" id="ovr_price_label" for="ovr_price">Harga Acuan Baru (Rp)</label>
        <input type="number" name="new_price" id="ovr_price" class="form-control" min="1" step="1" required>
        <span class="form-hint">Perubahan ini hanya memengaruhi kontrak baru, tidak mengubah kontrak yang sudah di-Price Lock.</span>
      </div>

      <div class="form-group">
        <label class="form-label" for="ovr_source">Sumber Referensi Harga</label>
        <input type="text" name="source_name" id="ovr_source" class="form-control" value="Panel Harga Bapanas / Pasar Induk Garut" required>
      </div>

      <div class="form-group">
        <label class="form-label" for="ovr_reason">Catatan / Alasan Pembaruan (Audit Log)</label>
        <textarea name="audit_reason" id="ovr_reason" class="form-control" rows="2" required placeholder="Contoh: Sinkronisasi harga grosir kentang Garut pagi ini"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalOverridePrice">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan & Reset Circuit Breaker</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Tambah Item Katalog -->
<div id="modalAddProduct" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title">Tambah Item ke Master Katalog</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalAddProduct">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="add_product">

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Kode SKU</label>
          <input type="text" name="sku" class="form-control" required placeholder="Contoh: PRC-MNY-01">
        </div>
        <div class="form-group">
          <label class="form-label">Kategori Produk</label>
          <select name="category_type" class="form-control" required>
            <option value="RAW_COMMODITY">RAW_COMMODITY (Bahan Mentah / API)</option>
            <option value="PROCESSED_GOOD">PROCESSED_GOOD (Produk Olahan Primer)</option>
          </select>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Nama Komoditas / Produk Olahan</label>
        <input type="text" name="name" class="form-control" required placeholder="Contoh: Minyak Lemak Domba Garut Murni">
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Satuan Ukur</label>
          <input type="text" name="unit" class="form-control" required placeholder="kg / ekor / kemasan / liter">
        </div>
        <div class="form-group">
          <label class="form-label">Kode API Komoditas (Opsional)</label>
          <input type="text" name="external_api_code" class="form-control" placeholder="Kosongkan jika produk olahan">
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Pilihan Grade / Varian Kemasan</label>
        <input type="text" name="grade_options" class="form-control" required placeholder="Contoh: Grade A, Grade B, Kemasan Jerigen 5L">
      </div>

      <div class="form-group">
        <label class="form-label">Harga Acuan Awal (Rp, Opsional)</label>
        <input type="number" name="initial_price" class="form-control" min="0" step="1" value="0">
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalAddProduct">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Item</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openOverrideModal(data) {
    document.getElementById('overrideModalTitle').textContent = 'Update Harga: ' + data.name;
    document.getElementById('ovr_product_id').value = data.id;
    document.getElementById('ovr_price_label').textContent = 'Harga Acuan Baru (Rp per ' + data.unit + ')';
    document.getElementById('ovr_price').value = data.price > 0 ? data.price : '';
    document.getElementById('ovr_reason').value = '';
    Kopsera.openModal('modalOverridePrice');
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>