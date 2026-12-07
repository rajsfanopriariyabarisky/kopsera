<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Moderasi & Distribusi Suplai Primer';

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'verify_offer') {
            $offerId = (int) ($_POST['offer_id'] ?? 0);
            $newStatus = $_POST['new_status'] ?? 'VERIFIED_OPEN';
            $reason = trim($_POST['audit_reason'] ?? '');

            if (!in_array($newStatus, ['VERIFIED_OPEN', 'CANCELLED'], true)) {
                throw new RuntimeException('Status moderasi suplai tidak valid.');
            }
            if ($reason === '') {
                throw new RuntimeException('Catatan moderasi wajib diisi untuk audit log.');
            }

            $db->beginTransaction();

            $stmt = $db->prepare("SELECT * FROM supply_push_offers WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $offerId]);
            $offer = $stmt->fetch();

            if (!$offer) {
                throw new RuntimeException('Data pengajuan suplai tidak ditemukan.');
            }

            // Jika dibatalkan/ditolak, kembalikan sisa stok batch yang ter-reservasi
            if ($newStatus === 'CANCELLED' && (float) $offer['remaining_qty'] > 0) {
                $rem = (float) $offer['remaining_qty'];
                $db->prepare("
                    UPDATE primer_inventory_batches
                    SET available_qty = available_qty + :q1,
                        reserved_qty = GREATEST(0, reserved_qty - :q2),
                        status = 'AVAILABLE'
                    WHERE id = :bid
                ")->execute([
                    ':q1'  => $rem,
                    ':q2'  => $rem,
                    ':bid' => (int) $offer['batch_id'],
                ]);
            }

            $upd = $db->prepare("
                UPDATE supply_push_offers
                SET status = :st,
                    remaining_qty = IF(:st_chk = 'CANCELLED', 0, remaining_qty)
                WHERE id = :id
            ");
            $upd->execute([
                ':st'     => $newStatus,
                ':st_chk' => $newStatus,
                ':id'     => $offerId,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'supply_push_offers',
                $offerId,
                'MODERATE_SUPPLY_PUSH_OFFER',
                ['status' => $offer['status']],
                ['status' => $newStatus],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Status pengajuan suplai ' . $offer['offer_code'] . ' diperbarui menjadi ' . $newStatus . '.';
        } elseif ($action === 'match_offer_to_ticket') {
            $offerId = (int) ($_POST['offer_id'] ?? 0);
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $allocQty = round((float) ($_POST['alloc_qty'] ?? 0), 2);
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($allocQty <= 0) {
                throw new RuntimeException('Volume distribusi harus lebih besar dari 0.');
            }
            if ($reason === '') {
                throw new RuntimeException('Alasan pencocokan suplai wajib diisi.');
            }

            $db->beginTransaction();

            $oStmt = $db->prepare("SELECT * FROM supply_push_offers WHERE id = :id FOR UPDATE");
            $oStmt->execute([':id' => $offerId]);
            $offer = $oStmt->fetch();

            if (!$offer || !in_array($offer['status'], ['SUBMITTED', 'VERIFIED_OPEN', 'PARTIALLY_ASSIGNED'], true)) {
                throw new RuntimeException('Pengajuan suplai tidak tersedia untuk didistribusikan.');
            }
            if ($allocQty > (float) $offer['remaining_qty']) {
                throw new RuntimeException('Volume distribusi melebihi sisa kapasitas suplai Primer.');
            }

            $tStmt = $db->prepare("
                SELECT dt.*, c.product_id
                FROM demand_tickets dt
                INNER JOIN contracts c ON dt.contract_id = c.id
                WHERE dt.id = :tid
                FOR UPDATE
            ");
            $tStmt->execute([':tid' => $ticketId]);
            $ticket = $tStmt->fetch();

            if (!$ticket || !in_array($ticket['status'], ['OPEN', 'PARTIALLY_ALLOCATED'], true)) {
                throw new RuntimeException('Tiket permintaan tidak valid atau kuotanya sudah penuh.');
            }
            if ((int) $ticket['product_id'] !== (int) $offer['product_id']) {
                throw new RuntimeException('Komoditas/produk pada tiket tidak cocok dengan pengajuan suplai Primer.');
            }
            if ($allocQty > (float) $ticket['remaining_qty']) {
                throw new RuntimeException('Volume distribusi melebihi sisa kebutuhan pada tiket tujuan.');
            }

            $lotCode = 'LOT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insAlloc = $db->prepare("
                INSERT INTO demand_allocations (
                    allocation_lot_code, ticket_id, primer_id, batch_id, supply_offer_id,
                    committed_qty, h2_checkin_status, status
                ) VALUES (
                    :lot, :tid, :pid, :bid, :oid,
                    :qty, 'PENDING', 'APPROVED_BY_SEKUNDER'
                )
            ");
            $insAlloc->execute([
                ':lot' => $lotCode,
                ':tid' => $ticketId,
                ':pid' => (int) $offer['primer_id'],
                ':bid' => (int) $offer['batch_id'],
                ':oid' => $offerId,
                ':qty' => $allocQty,
            ]);

            $newOfferRem = round((float) $offer['remaining_qty'] - $allocQty, 2);
            $newOfferSt = ($newOfferRem <= 0) ? 'FULLY_ASSIGNED' : 'PARTIALLY_ASSIGNED';
            $updOffer = $db->prepare("UPDATE supply_push_offers SET remaining_qty = :rem, status = :st WHERE id = :id");
            $updOffer->execute([':rem' => $newOfferRem, ':st' => $newOfferSt, ':id' => $offerId]);

            $newTicketRem = round((float) $ticket['remaining_qty'] - $allocQty, 2);
            $newTicketSt = ($newTicketRem <= 0) ? 'FULLY_ALLOCATED' : 'PARTIALLY_ALLOCATED';
            $updTicket = $db->prepare("UPDATE demand_tickets SET remaining_qty = :rem, status = :st WHERE id = :id");
            $updTicket->execute([':rem' => $newTicketRem, ':st' => $newTicketSt, ':id' => $ticketId]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'supply_push_offers',
                $offerId,
                'MATCH_SUPPLY_OFFER_TO_TICKET',
                ['offer_remaining' => $offer['remaining_qty']],
                [
                    'allocation_lot_code' => $lotCode,
                    'ticket_code'         => $ticket['ticket_code'],
                    'committed_qty'       => $allocQty,
                    'offer_remaining'     => $newOfferRem,
                ],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Suplai ' . $offer['offer_code'] . ' berhasil dipasangkan ke tiket ' . $ticket['ticket_code'] . ' (' . $lotCode . ').';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$offers = $db->query("
    SELECT
        spo.*,
        coop.coop_code,
        coop.name AS primer_name,
        p.name AS product_name,
        p.unit,
        pib.batch_code
    FROM supply_push_offers spo
    INNER JOIN cooperatives coop ON spo.primer_id = coop.id
    INNER JOIN products_catalog p ON spo.product_id = p.id
    INNER JOIN primer_inventory_batches pib ON spo.batch_id = pib.id
    ORDER BY FIELD(spo.status, 'SUBMITTED', 'VERIFIED_OPEN', 'PARTIALLY_ASSIGNED', 'FULLY_ASSIGNED', 'CANCELLED'), spo.ready_date ASC
")->fetchAll();

$openTickets = $db->query("
    SELECT
        dt.id,
        dt.ticket_code,
        dt.delivery_date,
        dt.remaining_qty,
        dt.primer_unit_price,
        c.product_id,
        b.company_name AS buyer_name,
        p.name AS product_name,
        p.unit
    FROM demand_tickets dt
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE dt.status IN ('OPEN', 'PARTIALLY_ALLOCATED')
      AND dt.remaining_qty > 0
    ORDER BY dt.delivery_date ASC
")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .offer-notes {
    font-size: 0.8rem;
    color: var(--text-secondary);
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
    <h2 class="card-title">Pengajuan Kapasitas Suplai Mandiri (Supply-Push Koperasi Primer)</h2>
    <span class="badge badge-neutral">Total: <?= count($offers) ?> Pengajuan</span>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Kode &amp; Koperasi Primer</th>
          <th>Komoditas / Produk</th>
          <th>Tersedia / Diajukan</th>
          <th>Harga Harapan Primer</th>
          <th>Tanggal Siap Panen/Kirim</th>
          <th>Status</th>
          <th>Aksi Sekunder</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($offers)): ?>
          <tr>
            <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada pengajuan suplai mandiri dari Koperasi Primer.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($offers as $of): ?>
            <?php
              $canMatch = in_array($of['status'], ['SUBMITTED', 'VERIFIED_OPEN', 'PARTIALLY_ASSIGNED'], true) && (float) $of['remaining_qty'] > 0;
            ?>
            <tr>
              <td>
                <strong><?= e($of['offer_code']) ?></strong> (Batch: <?= e($of['batch_code']) ?>)<br>
                <?= e($of['primer_name']) ?> (<?= e($of['coop_code']) ?>)
              </td>
              <td>
                <strong><?= e($of['product_name']) ?></strong> (Grade: <?= e($of['grade_label']) ?>)<br>
                <span class="offer-notes"><?= e($of['notes'] ?? '-') ?></span>
              </td>
              <td>
                <strong><?= number_format((float) $of['remaining_qty'], 0, ',', '.') ?> <?= e($of['unit']) ?></strong><br>
                <small style="color: var(--text-muted);">dari <?= number_format((float) $of['offered_qty'], 0, ',', '.') ?> <?= e($of['unit']) ?></small>
              </td>
              <td><?= formatRupiah($of['asking_unit_price']) ?> / <?= e($of['unit']) ?></td>
              <td><?= e($of['ready_date']) ?></td>
              <td><span class="badge badge-info"><?= e($of['status']) ?></span></td>
              <td>
                <div style="display: flex; gap: 0.35rem; flex-wrap: wrap;">
                  <?php if ($canMatch): ?>
                    <button
                      type="button"
                      class="btn btn-primary btn-sm"
                      onclick='openMatchOfferModal(<?= json_encode([
                          "offer_id"      => (int) $of["id"],
                          "offer_code"    => $of["offer_code"],
                          "product_id"    => (int) $of["product_id"],
                          "product_name"  => $of["product_name"],
                          "remaining_qty" => (float) $of["remaining_qty"],
                          "unit"          => $of["unit"],
                      ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                      Pasangkan ke Tiket
                    </button>
                  <?php endif; ?>
                  <?php if ($of['status'] === 'SUBMITTED'): ?>
                    <button
                      type="button"
                      class="btn btn-secondary btn-sm"
                      onclick='openVerifyOfferModal(<?= (int) $of["id"] ?>, <?= json_encode($of["offer_code"]) ?>)'>
                      Moderasi
                    </button>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Moderasi Status Offer -->
<div id="modalVerifyOffer" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="verifyOfferTitle">Moderasi Pengajuan Suplai</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalVerifyOffer">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="verify_offer">
      <input type="hidden" name="offer_id" id="ver_offer_id">

      <div class="form-group">
        <label class="form-label">Keputusan Moderasi</label>
        <select name="new_status" class="form-control" required>
          <option value="VERIFIED_OPEN">VERIFIED_OPEN (Valid &amp; Siap Ditawarkan ke Buyer)</option>
          <option value="CANCELLED">CANCELLED (Tolak / Batalkan Pengajuan Suplai)</option>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label">Catatan Pemeriksaan (Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Sampel mutu dan kesiapan panen Primer telah diverifikasi"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalVerifyOffer">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Status</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Pasangkan Suplai Primer ke Demand Ticket -->
<div id="modalMatchOffer" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="matchOfferTitle">Distribusikan Suplai ke Tiket Buyer</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalMatchOffer">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="match_offer_to_ticket">
      <input type="hidden" name="offer_id" id="match_offer_id">

      <div class="form-group">
        <label class="form-label">Pilih Tiket Permintaan Buyer yang Sesuai</label>
        <select name="ticket_id" id="match_ticket_select" class="form-control" required></select>
        <span class="form-hint" id="match_ticket_hint">Hanya menampilkan tiket aktif dengan komoditas yang sama.</span>
      </div>

      <div class="form-group">
        <label class="form-label" id="match_qty_label">Volume Dialokasikan</label>
        <input type="number" name="alloc_qty" id="match_alloc_qty" class="form-control" min="0.01" step="0.01" required>
      </div>

      <div class="form-group">
        <label class="form-label">Alasan Pencocokan Suplai (Wajib Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Alokasi stok kentang siap panen dari Primer untuk memenuhi kontrak Buyer"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalMatchOffer">Batal</button>
        <button type="submit" class="btn btn-primary">Alokasikan Sekarang</button>
      </div>
    </form>
  </div>
</div>

<script>
  const OPEN_TICKETS_DATA = <?= json_encode($openTickets, JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

  function openVerifyOfferModal(id, code) {
    document.getElementById('verifyOfferTitle').textContent = 'Moderasi Suplai ' + code;
    document.getElementById('ver_offer_id').value = id;
    Kopsera.openModal('modalVerifyOffer');
  }

  function openMatchOfferModal(data) {
    document.getElementById('matchOfferTitle').textContent = 'Distribusikan ' + data.offer_code + ' (' + data.product_name + ')';
    document.getElementById('match_offer_id').value = data.offer_id;
    document.getElementById('match_qty_label').textContent = 'Volume Dialokasikan (' + data.unit + ', Tersedia: ' + data.remaining_qty + ')';

    const select = document.getElementById('match_ticket_select');
    select.innerHTML = '';

    const matching = OPEN_TICKETS_DATA.filter(t => Number(t.product_id) === Number(data.product_id));
    if (matching.length === 0) {
      const opt = document.createElement('option');
      opt.value = '';
      opt.textContent = 'Tidak ada tiket Buyer terbuka untuk komoditas ini';
      select.appendChild(opt);
    } else {
      matching.forEach(t => {
        const opt = document.createElement('option');
        opt.value = t.id;
        opt.textContent = t.ticket_code + ' — ' + t.buyer_name + ' (Sisa: ' + t.remaining_qty + ' ' + t.unit + ', Kirim: ' + t.delivery_date + ')';
        select.appendChild(opt);
      });
    }

    const qtyInput = document.getElementById('match_alloc_qty');
    qtyInput.max = data.remaining_qty;
    qtyInput.value = data.remaining_qty;

    Kopsera.openModal('modalMatchOffer');
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>