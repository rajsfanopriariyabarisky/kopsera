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
    LIMIT 50
")->fetchAll();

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

  /* Tombol, Card & Toolbar */
  .btn-primary {
    background: var(--kp-forest-800);
    border-color: var(--kp-forest-800);
    color: #ffffff;
    font-weight: 700;
    border-radius: 10px;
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
  }

  .btn-secondary:hover:not(:disabled) {
    background: #ecf4ee;
    border-color: var(--kp-forest-800);
  }

  .badge {
    white-space: nowrap;
    flex-shrink: 0;
  }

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

  .header-actions {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    flex-wrap: wrap;
  }

  .catalog-search-input {
    min-width: 240px;
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .catalog-search-input:focus {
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
    vertical-align: middle;
    line-height: 1.48;
  }

  .sku-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.2rem 0.62rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.72rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
    margin-bottom: 0.28rem;
  }

  .col-item {
    min-width: 210px;
  }

  .col-grade {
    min-width: 190px;
  }

  .col-nowrap {
    white-space: nowrap;
  }

  /* Pagination Bar (1, 2, 3, dst.) */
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
    font-weight: 500;
  }

  .kp-pagination-info strong {
    color: var(--kp-forest-900);
  }

  .kp-pagination-controls {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    flex-wrap: wrap;
  }

  .kp-page-btn {
    min-width: 33px;
    height: 33px;
    padding: 0 0.65rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.79rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.16s ease;
  }

  .kp-page-btn:hover:not(:disabled) {
    border-color: var(--kp-forest-800);
    background: #ecf4ee;
    color: var(--kp-forest-900);
  }

  .kp-page-btn.active {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 3px 8px rgba(15, 29, 20, 0.18);
  }

  .kp-page-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
  }

  @media (max-width: 640px) {
    .header-actions,
    .catalog-search-input,
    .header-actions .btn {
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

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Master Komoditas Mentah &amp; Produk Olahan Koperasi Primer</h2>
      <p class="card-subtitle">Pengaturan SKU, acuan harga panel komoditas, serta pemantauan Circuit Breaker API</p>
    </div>
    <div class="header-actions">
      <input type="text" id="catalogSearchInput" class="catalog-search-input" placeholder="Cari SKU, nama komoditas, atau grade...">
      <button type="button" class="btn btn-primary btn-sm" onclick="openCatalogModal('modalAddProduct')">+ Tambah Item Katalog</button>
    </div>
  </div>
  <div class="table-wrap">
    <table id="catalogTable">
      <thead>
        <tr>
          <th>SKU &amp; Nama Item</th>
          <th>Kategori</th>
          <th>Satuan &amp; Grade</th>
          <th>Primer Pemasok</th>
          <th>Harga Acuan API / Baseline</th>
          <th>Status Circuit Breaker</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($products)): ?>
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada komoditas atau produk olahan yang terdaftar di katalog.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($products as $pr): ?>
            <?php
              $isRaw = ($pr['category_type'] === 'RAW_COMMODITY');
              $hoursOld = $pr['hours_since_update'] !== null ? (int) $pr['hours_since_update'] : 999;
              $isStale = $isRaw && ($hoursOld >= API_STALE_HOURS);
              $searchText = strtolower(($pr['sku'] ?? '') . ' ' . ($pr['name'] ?? '') . ' ' . ($pr['grade_options'] ?? ''));
            ?>
            <tr data-search="<?= e($searchText) ?>">
              <td class="col-item">
                <span class="sku-pill"><?= e($pr['sku']) ?></span><br>
                <strong style="color: var(--kp-forest-900);"><?= e($pr['name']) ?></strong>
              </td>
              <td class="col-nowrap">
                <span class="badge <?= $isRaw ? 'badge-neutral' : 'badge-info' ?>">
                  <?= $isRaw ? 'Bahan Mentah (API)' : 'Produk Olahan Primer' ?>
                </span>
              </td>
              <td class="col-grade">
                Satuan: <strong><?= e($pr['unit']) ?></strong><br>
                <small style="color: var(--kp-text-sub);"><?= e($pr['grade_options']) ?></small>
              </td>
              <td class="col-nowrap"><strong><?= (int) $pr['supplier_count'] ?></strong> Koperasi Primer</td>
              <td class="col-nowrap">
                <?php if ($pr['last_api_price'] !== null): ?>
                  <strong style="color: var(--kp-forest-900);"><?= formatRupiah($pr['last_api_price']) ?> / <?= e($pr['unit']) ?></strong><br>
                  <small style="color: var(--kp-text-muted);">Update: <?= e($pr['last_api_updated_at']) ?></small>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted);">Mengacu HPP / Harga Primer</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <?php if (!$isRaw): ?>
                  <span class="badge badge-neutral">Non-API (HPP Primer)</span>
                <?php elseif ($isStale): ?>
                  <span class="badge badge-danger">STALE (&gt; <?= API_STALE_HOURS ?> Jam)</span>
                <?php else: ?>
                  <span class="badge badge-success">FRESH (<?= $hoursOld ?>j lalu)</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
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
          <tr id="catalogNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada item katalog yang sesuai dengan kata kunci pencarian Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="catalogPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="catalogPaginationInfo" class="kp-pagination-info"></div>
      <div id="catalogPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Riwayat Log Pembaruan Harga Komoditas</h2>
      <p class="card-subtitle">Catatan kronologis perubahan harga acuan panel pangan dan override operator</p>
    </div>
  </div>
  <div class="table-wrap">
    <table id="priceLogsTable">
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
          <tr data-empty-row="true">
            <td colspan="4" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Belum ada riwayat perubahan harga tercatat.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($priceLogs as $log): ?>
            <tr>
              <td class="col-nowrap"><?= e($log['recorded_at']) ?></td>
              <td><strong style="color: var(--kp-forest-900);"><?= e($log['product_name']) ?></strong></td>
              <td class="col-nowrap"><strong style="color: var(--kp-forest-800);"><?= formatRupiah($log['price']) ?> / <?= e($log['unit']) ?></strong></td>
              <td><?= e($log['source_name']) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="priceLogsPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="priceLogsPaginationInfo" class="kp-pagination-info"></div>
      <div id="priceLogsPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- Modal Override Harga Acuan -->
<div id="modalOverridePrice" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="overrideModalTitle">Update Harga Acuan Komoditas</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeCatalogModal('modalOverridePrice')">Tutup</button>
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
        <button type="button" class="btn btn-secondary" onclick="closeCatalogModal('modalOverridePrice')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan &amp; Reset Circuit Breaker</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Tambah Item Katalog -->
<div id="modalAddProduct" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title">Tambah Item ke Master Katalog</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeCatalogModal('modalAddProduct')">Tutup</button>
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
        <button type="button" class="btn btn-secondary" onclick="closeCatalogModal('modalAddProduct')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Item</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openCatalogModal(id) {
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal(id);
    } else {
      document.getElementById(id).classList.add('open');
    }
  }

  function closeCatalogModal(id) {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal(id);
    } else {
      document.getElementById(id).classList.remove('open');
    }
  }

  function openOverrideModal(data) {
    document.getElementById('overrideModalTitle').textContent = 'Update Harga: ' + data.name;
    document.getElementById('ovr_product_id').value = data.id;
    document.getElementById('ovr_price_label').textContent = 'Harga Acuan Baru (Rp per ' + data.unit + ')';
    document.getElementById('ovr_price').value = data.price > 0 ? data.price : '';
    document.getElementById('ovr_reason').value = '';
    openCatalogModal('modalOverridePrice');
  }

  function setupTablePagination(config) {
    const table = document.getElementById(config.tableId);
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = config.noMatchRowId ? document.getElementById(config.noMatchRowId) : null;
    const searchInput = config.searchInputId ? document.getElementById(config.searchInputId) : null;
    const bar = document.getElementById(config.barId);
    const info = document.getElementById(config.infoId);
    const controls = document.getElementById(config.controlsId);

    if (allRows.length === 0) return;

    const perPage = config.perPage || 5;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function renderPage(page) {
      const total = filteredRows.length;
      const totalPages = Math.max(1, Math.ceil(total / perPage));
      currentPage = Math.min(Math.max(1, page), totalPages);

      allRows.forEach(function (row) {
        row.style.display = 'none';
      });

      if (total === 0) {
        if (noMatchRow) noMatchRow.style.display = '';
        bar.style.display = 'none';
        return;
      }

      if (noMatchRow) noMatchRow.style.display = 'none';
      const start = (currentPage - 1) * perPage;
      const end = start + perPage;

      filteredRows.slice(start, end).forEach(function (row) {
        row.style.display = '';
      });

      if (total <= perPage) {
        bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> ' + config.itemLabel + ' (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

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
        numBtn.addEventListener('click', function () {
          renderPage(i);
        });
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

    if (searchInput) {
      searchInput.addEventListener('input', function () {
        const q = searchInput.value.trim().toLowerCase();
        filteredRows = q === ''
          ? allRows.slice()
          : allRows.filter(function (row) {
              return (row.getAttribute('data-search') || '').includes(q);
            });
        renderPage(1);
      });
    }

    renderPage(1);
  }

  document.addEventListener('DOMContentLoaded', function () {
    setupTablePagination({
      tableId: 'catalogTable',
      noMatchRowId: 'catalogNoMatchRow',
      searchInputId: 'catalogSearchInput',
      barId: 'catalogPaginationBar',
      infoId: 'catalogPaginationInfo',
      controlsId: 'catalogPaginationControls',
      perPage: 5,
      itemLabel: 'item katalog'
    });

    setupTablePagination({
      tableId: 'priceLogsTable',
      barId: 'priceLogsPaginationBar',
      infoId: 'priceLogsPaginationInfo',
      controlsId: 'priceLogsPaginationControls',
      perPage: 5,
      itemLabel: 'riwayat harga'
    });
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>