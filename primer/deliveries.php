<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Konfirmasi Kesiapan H-2 & Pengiriman';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'h2_checkin') {
            $allocId = (int) ($_POST['allocation_id'] ?? 0);

            $proofPath = null;
            if (!empty($_FILES['h2_proof']['name'])) {
                $proofPath = validateAndStoreUpload($_FILES['h2_proof'], 'h2_proofs', ['jpg', 'jpeg', 'png', 'webp', 'pdf']);
            }

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT * FROM demand_allocations
                WHERE id = :id AND primer_id = :pid
                FOR UPDATE
            ");
            $stmt->execute([':id' => $allocId, ':pid' => $primerId]);
            $alloc = $stmt->fetch();

            if (!$alloc) {
                throw new RuntimeException('Data alokasi pengiriman tidak ditemukan.');
            }
            if ($alloc['status'] !== 'APPROVED_BY_SEKUNDER') {
                throw new RuntimeException('Konfirmasi H-2 hanya dapat dilakukan setelah alokasi disetujui Koperasi Sekunder.');
            }
            if ($alloc['h2_checkin_status'] === 'CONFIRMED') {
                throw new RuntimeException('Konfirmasi kesiapan H-2 untuk lot ini sudah tercatat.');
            }

            $upd = $db->prepare("
                UPDATE demand_allocations
                SET h2_checkin_status = 'CONFIRMED',
                    h2_checkin_at = NOW(),
                    h2_proof_photo = COALESCE(:photo, h2_proof_photo)
                WHERE id = :id
            ");
            $upd->execute([
                ':photo' => $proofPath,
                ':id'    => $allocId,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $allocId,
                'PRIMER_H2_CHECKIN_CONFIRMED',
                ['h2_checkin_status' => $alloc['h2_checkin_status']],
                ['h2_checkin_status' => 'CONFIRMED', 'allocation_lot_code' => $alloc['allocation_lot_code']],
                'Konfirmasi kesiapan barang H-2 oleh Koperasi Primer.'
            );

            $db->commit();
            $flashSuccess = 'Check-In kesiapan H-2 untuk lot ' . $alloc['allocation_lot_code'] . ' berhasil dikonfirmasi.';
        } elseif ($action === 'dispatch_shipment') {
            $allocId = (int) ($_POST['allocation_id'] ?? 0);
            $dispatchNote = trim($_POST['dispatch_note'] ?? '');

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT * FROM demand_allocations
                WHERE id = :id AND primer_id = :pid
                FOR UPDATE
            ");
            $stmt->execute([':id' => $allocId, ':pid' => $primerId]);
            $alloc = $stmt->fetch();

            if (!$alloc) {
                throw new RuntimeException('Data alokasi tidak ditemukan.');
            }
            if ($alloc['status'] !== 'APPROVED_BY_SEKUNDER' || $alloc['h2_checkin_status'] !== 'CONFIRMED') {
                throw new RuntimeException('Pastikan alokasi sudah disetujui Sekunder dan Check-In H-2 telah dikonfirmasi sebelum mengirim.');
            }

            // Jika tertaut dengan batch stok, pindahkan dari reserved_qty ke dispatched_qty
            if (!empty($alloc['batch_id'])) {
                $bStmt = $db->prepare("
                    SELECT id, available_qty, reserved_qty
                    FROM primer_inventory_batches
                    WHERE id = :bid AND primer_id = :pid
                    FOR UPDATE
                ");
                $bStmt->execute([
                    ':bid' => (int) $alloc['batch_id'],
                    ':pid' => $primerId,
                ]);
                $batch = $bStmt->fetch();
                if ($batch) {
                    $qty = (float) $alloc['committed_qty'];
                    $newReserved = max(0.0, round((float) $batch['reserved_qty'] - $qty, 2));
                    $newStatus = ((float) $batch['available_qty'] <= 0 && $newReserved <= 0) ? 'DEPLETED' : 'AVAILABLE';

                    $db->prepare("
                        UPDATE primer_inventory_batches
                        SET reserved_qty = :res,
                            dispatched_qty = dispatched_qty + :disp,
                            status = :st
                        WHERE id = :bid
                    ")->execute([
                        ':res'  => $newReserved,
                        ':disp' => $qty,
                        ':st'   => $newStatus,
                        ':bid'  => (int) $batch['id'],
                    ]);
                }
            }

            $db->prepare("UPDATE demand_allocations SET status = 'DISPATCHED' WHERE id = :id")
               ->execute([':id' => $allocId]);

            $db->prepare("
                UPDATE demand_tickets
                SET status = 'IN_DELIVERY'
                WHERE id = :tid
                  AND status IN ('PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER')
            ")->execute([':tid' => (int) $alloc['ticket_id']]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $allocId,
                'PRIMER_DISPATCH_SHIPMENT',
                ['status' => $alloc['status']],
                ['status' => 'DISPATCHED', 'note' => $dispatchNote],
                $dispatchNote !== '' ? $dispatchNote : 'Armada pengiriman diberangkatkan oleh Koperasi Primer.'
            );

            $db->commit();
            $flashSuccess = 'Status lot ' . $alloc['allocation_lot_code'] . ' diperbarui menjadi DISPATCHED (Dalam Perjalanan).';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$allocStmt = $db->prepare("
    SELECT
        da.*,
        dt.ticket_code,
        dt.delivery_date,
        dt.delivery_mode,
        dt.primer_unit_price,
        c.contract_number,
        c.selected_grade,
        b.masked_code AS buyer_masked_code,
        p.name AS product_name,
        p.unit,
        pib.batch_code
    FROM demand_allocations da
    INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    LEFT JOIN primer_inventory_batches pib ON da.batch_id = pib.id
    WHERE da.primer_id = :pid
    ORDER BY FIELD(da.status, 'APPROVED_BY_SEKUNDER', 'LOCKED_BY_PRIMER', 'STANDBY_QUEUE', 'DISPATCHED', 'DELIVERED', 'VETOED', 'REASSIGNED', 'DEFAULTED'), dt.delivery_date ASC
");
$allocStmt->execute([':pid' => $primerId]);
$allocations = $allocStmt->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="alert alert-info">
  <strong>Aturan Logistik &amp; White-Label:</strong> Konfirmasi kesiapan barang wajib dilakukan paling lambat <strong>H-2 (48 jam sebelum jadwal kirim)</strong>. Untuk jalur <code>DIRECT_DROP_WHITELABEL</code>, armada wajib menggunakan dokumen Surat Jalan atas nama <strong>Koperasi Sekunder Kopsera Garut</strong>.
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Daftar Alokasi Pengiriman &amp; Check-In H-2</h2>
    <span class="badge badge-neutral">Total: <?= count($allocations) ?> Lot</span>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Kode Lot &amp; Tiket</th>
          <th>Komoditas &amp; Batch</th>
          <th>Volume Komitmen</th>
          <th>Jadwal &amp; Jalur Kirim</th>
          <th>Check-In H-2</th>
          <th>Status Lot</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($allocations)): ?>
          <tr>
            <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada alokasi pengiriman untuk koperasi Anda.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($allocations as $al): ?>
            <tr>
              <td>
                <strong><?= e($al['allocation_lot_code']) ?></strong><br>
                <small style="color: var(--text-muted);"><?= e($al['ticket_code']) ?> &bull; <?= e($al['buyer_masked_code']) ?></small>
              </td>
              <td>
                <strong><?= e($al['product_name']) ?></strong> (Grade <?= e($al['selected_grade']) ?>)<br>
                <small style="color: var(--text-muted);">Batch: <?= e($al['batch_code'] ?? 'Non-Batch') ?></small>
              </td>
              <td>
                <strong><?= number_format((float) $al['committed_qty'], 2, ',', '.') ?> <?= e($al['unit']) ?></strong>
              </td>
              <td>
                <strong><?= e($al['delivery_date']) ?></strong><br>
                <span class="badge <?= $al['delivery_mode'] === 'DIRECT_DROP_WHITELABEL' ? 'badge-warning' : 'badge-neutral' ?>">
                  <?= e($al['delivery_mode']) ?>
                </span>
              </td>
              <td>
                <?php if ($al['h2_checkin_status'] === 'CONFIRMED'): ?>
                  <span class="badge badge-success">CONFIRMED</span><br>
                  <small style="color: var(--text-muted);"><?= e($al['h2_checkin_at']) ?></small>
                  <?php if (!empty($al['h2_proof_photo'])): ?>
                    <br><a href="<?= e(BASE_URL . '/' . $al['h2_proof_photo']) ?>" target="_blank" rel="noopener">Foto H-2</a>
                  <?php endif; ?>
                <?php elseif ($al['h2_checkin_status'] === 'DEFAULTED'): ?>
                  <span class="badge badge-danger">DEFAULTED</span>
                <?php else: ?>
                  <span class="badge badge-warning">PENDING</span>
                <?php endif; ?>
              </td>
              <td><span class="badge badge-info"><?= e($al['status']) ?></span></td>
              <td>
                <?php if ($al['status'] === 'LOCKED_BY_PRIMER'): ?>
                  <small style="color: var(--text-muted);">Menunggu Persetujuan Sekunder</small>
                <?php elseif ($al['status'] === 'APPROVED_BY_SEKUNDER' && $al['h2_checkin_status'] === 'PENDING'): ?>
                  <button
                    type="button"
                    class="btn btn-primary btn-sm"
                    onclick='openH2Modal(<?= (int) $al["id"] ?>, <?= json_encode($al["allocation_lot_code"]) ?>)'>
                    Konfirmasi H-2
                  </button>
                <?php elseif ($al['status'] === 'APPROVED_BY_SEKUNDER' && $al['h2_checkin_status'] === 'CONFIRMED'): ?>
                  <button
                    type="button"
                    class="btn btn-primary btn-sm"
                    onclick='openDispatchModal(<?= (int) $al["id"] ?>, <?= json_encode($al["allocation_lot_code"]) ?>, <?= json_encode($al["delivery_mode"]) ?>)'>
                    Kirim Armada
                  </button>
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

<!-- Modal Konfirmasi H-2 -->
<div id="modalH2Checkin" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="h2ModalTitle">Konfirmasi Kesiapan H-2</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalH2Checkin">Tutup</button>
    </div>
    <form method="POST" action="" enctype="multipart/form-data">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="h2_checkin">
      <input type="hidden" name="allocation_id" id="h2_alloc_id">

      <div class="form-group">
        <label class="form-label">Foto Bukti Kesiapan Panen / Sortasi Barang (Opsional, JPG/PNG/PDF)</label>
        <input type="file" name="h2_proof" class="form-control" accept=".jpg,.jpeg,.png,.webp,.pdf">
        <span class="form-hint">Memperkuat bukti kesiapan sebelum armada diberangkatkan.</span>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalH2Checkin">Batal</button>
        <button type="submit" class="btn btn-primary">Konfirmasi Barang Siap Kirim</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Berangkatkan Armada -->
<div id="modalDispatch" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="dispModalTitle">Catat Keberangkatan Armada</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalDispatch">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="dispatch_shipment">
      <input type="hidden" name="allocation_id" id="disp_alloc_id">

      <div id="whitelabelWarn" class="alert alert-warning" style="display: none;">
        <strong>Perhatian Direct Drop White-Label:</strong> Wajib menggunakan kop Surat Jalan resmi <strong>Kopsera Garut</strong> dan dilarang mencantumkan kontak langsung koperasi primer ke penerima.
      </div>

      <div class="form-group">
        <label class="form-label">Catatan Armada / Nomor Polisi / Nama Sopir</label>
        <input type="text" name="dispatch_note" class="form-control" required placeholder="Contoh: Truk Engkel Z 8412 DQ — Sopir Kang Dedi, berangkat pukul 05.30 WIB">
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalDispatch">Batal</button>
        <button type="submit" class="btn btn-primary">Tandai Dalam Pengiriman</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openH2Modal(id, lotCode) {
    document.getElementById('h2ModalTitle').textContent = 'Check-In H-2: ' + lotCode;
    document.getElementById('h2_alloc_id').value = id;
    Kopsera.openModal('modalH2Checkin');
  }

  function openDispatchModal(id, lotCode, mode) {
    document.getElementById('dispModalTitle').textContent = 'Pengiriman Lot: ' + lotCode;
    document.getElementById('disp_alloc_id').value = id;
    document.getElementById('whitelabelWarn').style.display = (mode === 'DIRECT_DROP_WHITELABEL') ? 'block' : 'none';
    Kopsera.openModal('modalDispatch');
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>