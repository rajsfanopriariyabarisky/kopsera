<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Stok Anggota & Batch HPP (FIFO)';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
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

            $flashSuccess = 'Batch stok anggota ' . $batchCode . ' berhasil dicatat.';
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
        }
    } catch (Throwable $e) {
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
    <h2 class="card-title">Pencatatan Stok Panen / Produksi Anggota (Ketelusuran FIFO)</h2>
    <button type="button" class="btn btn-primary btn-sm" onclick="Kopsera.openModal('modalAddBatch')" <?= empty($capProducts) ? 'disabled' : '' ?>>
      + Catat Batch Baru
    </button>
  </div>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Kode Batch &amp; Sumber Anggota</th>
          <th>Komoditas &amp; Grade</th>
          <th>Tgl Panen / Daluwarsa</th>
          <th>HPP Dasar</th>
          <th>Tersedia / Reservasi / Terkirim</th>
          <th>Status</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($batches)): ?>
          <tr>
            <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada batch stok anggota yang dicatat.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($batches as $b): ?>
            <tr>
              <td>
                <strong><?= e($b['batch_code']) ?></strong><br>
                <small style="color: var(--text-secondary);"><?= e($b['source_member_name']) ?></small>
              </td>
              <td>
                <strong><?= e($b['product_name']) ?></strong><br>
                <small>Grade: <?= e($b['grade_label']) ?></small>
              </td>
              <td>
                Produksi: <?= e($b['production_date']) ?><br>
                <small style="color: var(--text-muted);">Exp: <?= e($b['expiry_date'] ?? '-') ?></small>
              </td>
              <td><?= formatRupiah($b['hpp_unit_price']) ?> / <?= e($b['unit']) ?></td>
              <td>
                Tersedia: <strong style="color: var(--brand-primary);"><?= number_format((float) $b['available_qty'], 0, ',', '.') ?></strong><br>
                <small style="color: var(--text-muted);">
                  Reservasi: <?= number_format((float) $b['reserved_qty'], 0, ',', '.') ?> |
                  Terkirim: <?= number_format((float) $b['dispatched_qty'], 0, ',', '.') ?> <?= e($b['unit']) ?>
                </small>
              </td>
              <td>
                <span class="badge <?= $b['status'] === 'AVAILABLE' ? 'badge-success' : 'badge-neutral' ?>">
                  <?= e($b['status']) ?>
                </span>
              </td>
              <td>
                <?php if ($b['status'] === 'AVAILABLE' && (float) $b['reserved_qty'] <= 0): ?>
                  <form method="POST" action="" style="display: inline;">
                    <?= csrfField() ?>
                    <input type="hidden" name="form_action" value="update_batch_status">
                    <input type="hidden" name="batch_id" value="<?= (int) $b['id'] ?>">
                    <input type="hidden" name="status" value="DEPLETED">
                    <button type="submit" class="btn btn-secondary btn-sm">Tandai Habis</button>
                  </form>
                <?php else: ?>
                  <span style="color: var(--text-muted); font-size: 0.8rem;">&mdash;</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Tambah Batch Stok -->
<div id="modalAddBatch" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title">Catat Batch Panen / Produksi Anggota</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalAddBatch">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="create_batch">

      <div class="form-group">
        <label class="form-label">Komoditas / Produk Olahan</label>
        <select name="product_id" class="form-control" required>
          <?php foreach ($capProducts as $cp): ?>
            <option value="<?= (int) $cp['id'] ?>"><?= e($cp['name'] . ' (' . $cp['unit'] . ')') ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Grade / Varian Mutu</label>
          <input type="text" name="grade_label" class="form-control" required placeholder="Contoh: Grade A / AL">
        </div>
        <div class="form-group">
          <label class="form-label">Nama Petani / Peternak / Unit Olah</label>
          <input type="text" name="source_member_name" class="form-control" required placeholder="Contoh: Kel. Tani Mukti Blok C">
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Volume Tersedia</label>
          <input type="number" name="available_qty" class="form-control" min="0.01" step="0.01" required>
        </div>
        <div class="form-group">
          <label class="form-label">HPP Dasar Anggota (Rp / Satuan)</label>
          <input type="number" name="hpp_unit_price" class="form-control" min="1" step="1" required>
        </div>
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
        <button type="button" class="btn btn-secondary" data-close-modal="modalAddBatch">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Batch</button>
      </div>
    </form>
  </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>