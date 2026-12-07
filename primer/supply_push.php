<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Ajukan Kapasitas Suplai Mandiri (Supply-Push)';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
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
                throw new RuntimeException('Volume penawaran melebihi stok tersedia pada batch (' . $batch['available_qty'] . ').');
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
        pib.batch_code
    FROM supply_push_offers spo
    INNER JOIN products_catalog p ON spo.product_id = p.id
    INNER JOIN primer_inventory_batches pib ON spo.batch_id = pib.id
    WHERE spo.primer_id = :pid
    ORDER BY spo.created_at DESC
");
$offersStmt->execute([':pid' => $primerId]);
$offers = $offersStmt->fetchAll();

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
    <h2 class="card-title">Ajukan Stok Panen / Produksi ke Pasar Sekunder</h2>
    <button type="button" class="btn btn-primary btn-sm" onclick="Kopsera.openModal('modalNewOffer')" <?= empty($batches) ? 'disabled' : '' ?>>
      + Buat Penawaran Suplai
    </button>
  </div>
  <?php if (empty($batches)): ?>
    <div class="alert alert-warning" style="margin-bottom: 0;">
      Anda belum memiliki <strong>Batch Stok Anggota</strong> yang tersedia. Silakan catat stok panen/produksi terlebih dahulu di menu <a href="<?= e(BASE_URL . '/primer/inventory_batches.php') ?>">Stok Anggota &amp; Batch</a>.
    </div>
  <?php else: ?>
    <p style="font-size: 0.85rem; color: var(--text-secondary);">
      Gunakan fitur <strong>Supply-Push</strong> untuk menawarkan hasil panen atau produksi berlebih milik anggota agar Koperasi Sekunder dapat mencarikan kontrak Buyer B2B.
    </p>
  <?php endif; ?>
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Riwayat Penawaran Suplai Mandiri Koperasi Anda</h2>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Kode &amp; Batch Sumber</th>
          <th>Komoditas &amp; Grade</th>
          <th>Sisa / Total Tawaran</th>
          <th>Harga Harapan Primer</th>
          <th>Siap Kirim</th>
          <th>Status</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($offers)): ?>
          <tr>
            <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada penawaran suplai mandiri yang diajukan.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($offers as $of): ?>
            <tr>
              <td>
                <strong><?= e($of['offer_code']) ?></strong><br>
                <small style="color: var(--text-muted);">Batch: <?= e($of['batch_code']) ?></small>
              </td>
              <td>
                <strong><?= e($of['product_name']) ?></strong><br>
                <small>Grade: <?= e($of['grade_label']) ?></small>
              </td>
              <td>
                <strong><?= number_format((float) $of['remaining_qty'], 0, ',', '.') ?> <?= e($of['unit']) ?></strong><br>
                <small style="color: var(--text-muted);">dari <?= number_format((float) $of['offered_qty'], 0, ',', '.') ?></small>
              </td>
              <td><?= formatRupiah($of['asking_unit_price']) ?> / <?= e($of['unit']) ?></td>
              <td><?= e($of['ready_date']) ?></td>
              <td><span class="badge badge-info"><?= e($of['status']) ?></span></td>
              <td>
                <?php if (in_array($of['status'], ['SUBMITTED', 'VERIFIED_OPEN'], true)): ?>
                  <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Batalkan penawaran suplai ini dan kembalikan stok ke batch?');">
                    <?= csrfField() ?>
                    <input type="hidden" name="form_action" value="cancel_offer">
                    <input type="hidden" name="offer_id" value="<?= (int) $of['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm">Batalkan</button>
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

<!-- Modal Buat Penawaran Suplai -->
<div id="modalNewOffer" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title">Ajukan Kapasitas Suplai Mandiri</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalNewOffer">Tutup</button>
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
              data-hpp="<?= (float) $b['hpp_unit_price'] ?>">
              <?= e($b['batch_code'] . ' — ' . $b['product_name'] . ' (Grade ' . $b['grade_label'] . ', Stok: ' . $b['available_qty'] . ' ' . $b['unit'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Volume Ditawarkan</label>
          <input type="number" name="offered_qty" id="ofr_qty" class="form-control" min="0.01" step="0.01" required>
        </div>
        <div class="form-group">
          <label class="form-label">Harga Harapan Bersih Primer (Rp)</label>
          <input type="number" name="asking_unit_price" id="ofr_price" class="form-control" min="1" step="1" required>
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
        <button type="button" class="btn btn-secondary" data-close-modal="modalNewOffer">Batal</button>
        <button type="submit" class="btn btn-primary">Kirim Penawaran</button>
      </div>
    </form>
  </div>
</div>

<script>
  function syncOfferBatchDefaults() {
    const sel = document.getElementById('ofr_batch_select');
    if (!sel || sel.options.length === 0) return;
    const opt = sel.options[sel.selectedIndex];
    const avail = parseFloat(opt.getAttribute('data-avail')) || 0;
    const hpp = parseFloat(opt.getAttribute('data-hpp')) || 0;

    const qtyInput = document.getElementById('ofr_qty');
    qtyInput.max = avail;
    qtyInput.value = avail;

    const priceInput = document.getElementById('ofr_price');
    if (hpp > 0) priceInput.value = hpp;
  }
  document.addEventListener('DOMContentLoaded', syncOfferBatchDefaults);
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>