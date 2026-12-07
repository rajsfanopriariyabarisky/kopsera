<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Tiket Permintaan & Moderasi Alokasi';

$sekunderCoopId = (int) ($currentUser['cooperative_id'] ?? (defined('SEKUNDER_COOP_ID') ? SEKUNDER_COOP_ID : 1));
$penaltyPoints = defined('H2_DEFAULT_PENALTY_POINTS') ? (float) H2_DEFAULT_PENALTY_POINTS : 10.0;

$filterContractId = isset($_GET['contract_id']) ? (int) $_GET['contract_id'] : 0;
$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'approve_allocation') {
            $allocId = (int) ($_POST['allocation_id'] ?? 0);
            $reason = trim($_POST['audit_reason'] ?? '');
            if ($reason === '') {
                throw new RuntimeException('Alasan persetujuan alokasi wajib diisi.');
            }

            $stmt = $db->prepare("SELECT * FROM demand_allocations WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $allocId]);
            $alloc = $stmt->fetch();

            if (!$alloc || !in_array($alloc['status'], ['LOCKED_BY_PRIMER', 'STANDBY_QUEUE'], true)) {
                throw new RuntimeException('Alokasi tidak ditemukan atau sudah diproses sebelumnya.');
            }

            $db->beginTransaction();

            $upd = $db->prepare("UPDATE demand_allocations SET status = 'APPROVED_BY_SEKUNDER' WHERE id = :id");
            $upd->execute([':id' => $allocId]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $allocId,
                'APPROVE_PRIMER_QUOTA_CLAIM',
                ['status' => $alloc['status']],
                ['status' => 'APPROVED_BY_SEKUNDER', 'committed_qty' => $alloc['committed_qty']],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Klaim kuota ' . $alloc['allocation_lot_code'] . ' disetujui dan siap masuk tahap H-2 Check-In.';
        } elseif ($action === 'manual_assign_quota') {
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $primerId = (int) ($_POST['primer_id'] ?? 0);
            $assignQty = round((float) ($_POST['assign_qty'] ?? 0), 2);
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($assignQty <= 0) {
                throw new RuntimeException('Jumlah kuota penugasan harus lebih dari 0.');
            }
            if ($reason === '') {
                throw new RuntimeException('Alasan penugasan manual wajib diisi untuk jejak audit.');
            }

            $db->beginTransaction();

            $tStmt = $db->prepare("SELECT * FROM demand_tickets WHERE id = :id FOR UPDATE");
            $tStmt->execute([':id' => $ticketId]);
            $ticket = $tStmt->fetch();

            if (!$ticket) {
                throw new RuntimeException('Tiket permintaan tidak ditemukan.');
            }
            if (in_array($ticket['status'], ['QC_COMPLETED', 'SETTLED', 'CANCELLED'], true)) {
                throw new RuntimeException('Tiket sudah selesai atau dibatalkan.');
            }
            if ($assignQty > (float) $ticket['remaining_qty']) {
                throw new RuntimeException('Jumlah alokasi melebihi sisa kuota tiket (' . $ticket['remaining_qty'] . ').');
            }

            $pStmt = $db->prepare("SELECT id, name FROM cooperatives WHERE id = :pid AND type = 'PRIMER' AND verification_status = 'VERIFIED' LIMIT 1");
            $pStmt->execute([':pid' => $primerId]);
            $primer = $pStmt->fetch();
            if (!$primer) {
                throw new RuntimeException('Koperasi Primer tujuan tidak valid atau belum terverifikasi.');
            }

            $lotCode = 'LOT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insAlloc = $db->prepare("
                INSERT INTO demand_allocations (
                    allocation_lot_code, ticket_id, primer_id, committed_qty, h2_checkin_status, status
                ) VALUES (
                    :lot, :tid, :pid, :qty, 'PENDING', 'APPROVED_BY_SEKUNDER'
                )
            ");
            $insAlloc->execute([
                ':lot' => $lotCode,
                ':tid' => $ticketId,
                ':pid' => $primerId,
                ':qty' => $assignQty,
            ]);
            $newAllocId = (int) $db->lastInsertId();

            $newRemaining = round((float) $ticket['remaining_qty'] - $assignQty, 2);
            $newTicketStatus = ($newRemaining <= 0) ? 'FULLY_ALLOCATED' : 'PARTIALLY_ALLOCATED';

            $updTicket = $db->prepare("
                UPDATE demand_tickets
                SET remaining_qty = :rem,
                    status = :st
                WHERE id = :id
            ");
            $updTicket->execute([
                ':rem' => $newRemaining,
                ':st'  => $newTicketStatus,
                ':id'  => $ticketId,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $newAllocId,
                'MANUAL_ASSIGN_TICKET_QUOTA',
                ['ticket_remaining_qty' => $ticket['remaining_qty']],
                [
                    'allocation_lot_code'  => $lotCode,
                    'primer_name'          => $primer['name'],
                    'committed_qty'        => $assignQty,
                    'ticket_remaining_qty' => $newRemaining,
                ],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Kuota sebesar ' . number_format($assignQty, 2, ',', '.') . ' berhasil dialokasikan ke ' . $primer['name'] . '.';
        } elseif ($action === 'revoke_allocation') {
            $allocId = (int) ($_POST['allocation_id'] ?? 0);
            $applyPenalty = isset($_POST['apply_penalty']) && $_POST['apply_penalty'] === '1';
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($reason === '') {
                throw new RuntimeException('Alasan pembatalan/pengalihan kuota wajib diisi.');
            }

            $db->beginTransaction();

            $aStmt = $db->prepare("SELECT * FROM demand_allocations WHERE id = :id FOR UPDATE");
            $aStmt->execute([':id' => $allocId]);
            $alloc = $aStmt->fetch();

            if (!$alloc || in_array($alloc['status'], ['DELIVERED', 'VETOED', 'REASSIGNED', 'DEFAULTED'], true)) {
                throw new RuntimeException('Alokasi tidak dapat ditarik karena sudah terkirim atau sudah dibatalkan.');
            }

            $tStmt = $db->prepare("SELECT * FROM demand_tickets WHERE id = :tid FOR UPDATE");
            $tStmt->execute([':tid' => (int) $alloc['ticket_id']]);
            $ticket = $tStmt->fetch();

            $newAllocStatus = $applyPenalty ? 'DEFAULTED' : 'VETOED';
            $h2Status = $applyPenalty ? 'DEFAULTED' : $alloc['h2_checkin_status'];

            $updAlloc = $db->prepare("
                UPDATE demand_allocations
                SET status = :st,
                    h2_checkin_status = :h2st
                WHERE id = :id
            ");
            $updAlloc->execute([
                ':st'   => $newAllocStatus,
                ':h2st' => $h2Status,
                ':id'   => $allocId,
            ]);

            // Jika terkait batch stok, kembalikan reserved_qty ke available_qty
            if (!empty($alloc['batch_id']) && $alloc['status'] !== 'DISPATCHED') {
                $qty = (float) $alloc['committed_qty'];
                $db->prepare("
                    UPDATE primer_inventory_batches
                    SET available_qty = available_qty + :q1,
                        reserved_qty = GREATEST(0, reserved_qty - :q2),
                        status = 'AVAILABLE'
                    WHERE id = :bid
                ")->execute([
                    ':q1'  => $qty,
                    ':q2'  => $qty,
                    ':bid' => (int) $alloc['batch_id'],
                ]);
            }

            $restoredRemaining = round((float) $ticket['remaining_qty'] + (float) $alloc['committed_qty'], 2);
            $restoredTicketStatus = ($restoredRemaining >= (float) $ticket['total_qty']) ? 'OPEN' : 'PARTIALLY_ALLOCATED';

            $updTicket = $db->prepare("
                UPDATE demand_tickets
                SET remaining_qty = :rem,
                    status = :st
                WHERE id = :id
            ");
            $updTicket->execute([
                ':rem' => $restoredRemaining,
                ':st'  => $restoredTicketStatus,
                ':id'  => (int) $ticket['id'],
            ]);

            if ($applyPenalty) {
                $penStmt = $db->prepare("
                    UPDATE cooperatives
                    SET reliability_score = GREATEST(0, reliability_score - :pts)
                    WHERE id = :pid
                ");
                $penStmt->execute([
                    ':pts' => $penaltyPoints,
                    ':pid' => (int) $alloc['primer_id'],
                ]);
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $allocId,
                'REVOKE_AND_RETURN_TICKET_QUOTA',
                ['status' => $alloc['status'], 'committed_qty' => $alloc['committed_qty']],
                [
                    'status'          => $newAllocStatus,
                    'penalty_applied' => $applyPenalty,
                    'restored_qty'    => $alloc['committed_qty'],
                ],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Kuota alokasi ' . $alloc['allocation_lot_code'] . ' ditarik kembali ke tiket utama dan siap dialihkan.';
        } elseif ($action === 'post_discussion') {
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $message = trim($_POST['message'] ?? '');
            if ($message === '') {
                throw new RuntimeException('Pesan tanggapan tidak boleh kosong.');
            }

            $insMsg = $db->prepare("
                INSERT INTO ticket_discussions (ticket_id, sender_user_id, sender_coop_id, message)
                VALUES (:tid, :uid, :cid, :msg)
            ");
            $insMsg->execute([
                ':tid' => $ticketId,
                ':uid' => (int) $currentUser['id'],
                ':cid' => $sekunderCoopId,
                ':msg' => $message,
            ]);
            $flashSuccess = 'Tanggapan moderator Sekunder berhasil dikirim ke forum tiket.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$verifiedPrimers = $db->query("
    SELECT id, coop_code, name, district, reliability_score
    FROM cooperatives
    WHERE type = 'PRIMER' AND verification_status = 'VERIFIED'
    ORDER BY reliability_score DESC, name ASC
")->fetchAll();

$sqlTickets = "
    SELECT
        dt.*,
        c.contract_number,
        c.contract_type,
        c.selected_grade,
        c.status AS contract_status,
        b.company_name AS buyer_name,
        b.masked_code AS buyer_masked_code,
        p.name AS product_name,
        p.unit
    FROM demand_tickets dt
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
";
$params = [];
if ($filterContractId > 0) {
    $sqlTickets .= " WHERE dt.contract_id = :cid ";
    $params[':cid'] = $filterContractId;
}
$sqlTickets .= " ORDER BY FIELD(dt.status, 'OPEN', 'PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER', 'IN_DELIVERY', 'QC_COMPLETED', 'SETTLED', 'CANCELLED'), dt.delivery_date ASC";

$stmtTickets = $db->prepare($sqlTickets);
$stmtTickets->execute($params);
$tickets = $stmtTickets->fetchAll();

$allocsByTicket = [];
$discByTicket = [];

if (!empty($tickets)) {
    $ticketIds = array_map(static fn($r) => (int) $r['id'], $tickets);
    $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));

    $aQuery = $db->prepare("
        SELECT
            da.*,
            coop.coop_code,
            coop.name AS primer_name,
            coop.reliability_score
        FROM demand_allocations da
        INNER JOIN cooperatives coop ON da.primer_id = coop.id
        WHERE da.ticket_id IN ($placeholders)
        ORDER BY da.created_at ASC
    ");
    $aQuery->execute($ticketIds);
    foreach ($aQuery->fetchAll() as $aRow) {
        $allocsByTicket[(int) $aRow['ticket_id']][] = $aRow;
    }

    $dQuery = $db->prepare("
        SELECT
            td.*,
            u.full_name,
            u.role AS sender_role,
            coop.name AS coop_name
        FROM ticket_discussions td
        INNER JOIN users u ON td.sender_user_id = u.id
        INNER JOIN cooperatives coop ON td.sender_coop_id = coop.id
        WHERE td.ticket_id IN ($placeholders)
          AND td.is_retracted = 0
        ORDER BY td.created_at ASC
    ");
    $dQuery->execute($ticketIds);
    foreach ($dQuery->fetchAll() as $dRow) {
        $discByTicket[(int) $dRow['ticket_id']][] = $dRow;
    }
}

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .ticket-card {
    background: var(--bg-surface);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-md);
    padding: 1.25rem;
    margin-bottom: 1.25rem;
    box-shadow: var(--shadow-xs);
  }
  .ticket-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1rem;
    flex-wrap: wrap;
    padding-bottom: 0.85rem;
    border-bottom: 1px solid var(--border-color);
  }
  .ticket-stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    gap: 0.75rem;
    margin: 0.85rem 0;
    padding: 0.75rem;
    background: var(--bg-subtle);
    border-radius: var(--radius-sm);
    font-size: 0.83rem;
  }
  .disc-box {
    margin-top: 1rem;
    padding: 0.85rem;
    background: #f8fafc;
    border: 1px solid var(--border-color);
    border-radius: var(--radius-sm);
  }
  .disc-item {
    padding: 0.45rem 0;
    border-bottom: 1px dashed var(--border-color);
    font-size: 0.82rem;
  }
  .disc-item:last-of-type {
    border-bottom: none;
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if ($filterContractId > 0): ?>
  <div class="alert alert-info" style="display: flex; justify-content: space-between; align-items: center;">
    <span>Menampilkan tiket khusus untuk Kontrak ID #<?= $filterContractId ?>.</span>
    <a href="<?= e(BASE_URL . '/sekunder/demand_tickets.php') ?>" class="btn btn-secondary btn-sm">Tampilkan Semua Tiket</a>
  </div>
<?php endif; ?>

<?php if (empty($tickets)): ?>
  <div class="card" style="text-align: center; color: var(--text-muted); padding: 2rem;">
    Belum ada Demand Ticket yang diterbitkan. Kunci harga kontrak di menu <a href="<?= e(BASE_URL . '/sekunder/rfq_contracts.php') ?>">RFQ &amp; Kontrak Buyer</a> terlebih dahulu.
  </div>
<?php else: ?>
  <?php foreach ($tickets as $tk): ?>
    <?php
      $tid = (int) $tk['id'];
      $allocs = $allocsByTicket[$tid] ?? [];
      $discs = $discByTicket[$tid] ?? [];
      $remQty = (float) $tk['remaining_qty'];
    ?>
    <div class="ticket-card">
      <div class="ticket-head">
        <div>
          <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.25rem;">
            <strong><?= e($tk['ticket_code']) ?></strong>
            <span class="badge badge-info"><?= e($tk['status']) ?></span>
            <span class="badge badge-neutral">Termin #<?= (int) $tk['termin_number'] ?></span>
            <span class="badge <?= $tk['contract_status'] === 'WAITING_DP' ? 'badge-warning' : 'badge-success' ?>">
              Kontrak: <?= e($tk['contract_status']) ?>
            </span>
          </div>
          <div style="font-size: 0.92rem; font-weight: 600;">
            <?= e($tk['product_name']) ?> (Grade: <?= e($tk['selected_grade']) ?>) &mdash; Buyer: <?= e($tk['buyer_name']) ?> (<?= e($tk['buyer_masked_code']) ?>)
          </div>
        </div>
        <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
          <?php if ($remQty > 0 && !in_array($tk['status'], ['QC_COMPLETED', 'SETTLED', 'CANCELLED'], true)): ?>
            <button
              type="button"
              class="btn btn-primary btn-sm"
              onclick='openManualAssignModal(<?= json_encode([
                  "ticket_id"   => $tid,
                  "ticket_code" => $tk["ticket_code"],
                  "rem_qty"     => $remQty,
                  "unit"        => $tk["unit"],
              ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
              + Alokasi Manual ke Primer
            </button>
          <?php endif; ?>
        </div>
      </div>

      <div class="ticket-stats">
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Tanggal Pengiriman</span>
          <strong><?= e($tk['delivery_date']) ?></strong>
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Total Target / Sisa Kuota</span>
          <strong><?= number_format((float) $tk['total_qty'], 0, ',', '.') ?> <?= e($tk['unit']) ?></strong>
          (Sisa: <strong style="color: var(--brand-primary);"><?= number_format($remQty, 0, ',', '.') ?> <?= e($tk['unit']) ?></strong>)
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Harga Bersih Primer</span>
          <strong><?= formatRupiah($tk['primer_unit_price']) ?> / <?= e($tk['unit']) ?></strong>
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Jalur Logistik</span>
          <strong><?= e($tk['delivery_mode']) ?></strong>
        </div>
      </div>

      <div style="font-size: 0.82rem; font-weight: 600; margin-bottom: 0.45rem;">Daftar Alokasi Koperasi Primer (<?= count($allocs) ?>):</div>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Kode Lot</th>
              <th>Koperasi Primer</th>
              <th>Kuota</th>
              <th>Sumber</th>
              <th>H-2 Check-In</th>
              <th>Status</th>
              <th>Moderasi</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($allocs)): ?>
              <tr>
                <td colspan="7" style="text-align: center; color: var(--text-muted);">Belum ada Primer yang mengklaim atau ditugaskan pada tiket ini.</td>
              </tr>
            <?php else: ?>
              <?php foreach ($allocs as $al): ?>
                <?php
                  $sourceLabel = !empty($al['supply_offer_id'])
                      ? 'Supply-Push #' . (int) $al['supply_offer_id']
                      : (!empty($al['batch_id']) ? 'Klaim Batch #' . (int) $al['batch_id'] : 'Alokasi Langsung');
                ?>
                <tr>
                  <td><strong><?= e($al['allocation_lot_code']) ?></strong></td>
                  <td>
                    <?= e($al['primer_name']) ?><br>
                    <small style="color: var(--text-muted);">Skor: <?= number_format((float) $al['reliability_score'], 0) ?>/100</small>
                  </td>
                  <td><strong><?= number_format((float) $al['committed_qty'], 0, ',', '.') ?> <?= e($tk['unit']) ?></strong></td>
                  <td><small><?= e($sourceLabel) ?></small></td>
                  <td>
                    <?php if ($al['h2_checkin_status'] === 'CONFIRMED'): ?>
                      <span class="badge badge-success">Siap (<?= e($al['h2_checkin_at'] ?? '-') ?>)</span>
                    <?php elseif ($al['h2_checkin_status'] === 'DEFAULTED'): ?>
                      <span class="badge badge-danger">Default H-2</span>
                    <?php else: ?>
                      <span class="badge badge-neutral">Belum Check-In</span>
                    <?php endif; ?>
                  </td>
                  <td><span class="badge badge-info"><?= e($al['status']) ?></span></td>
                  <td>
                    <div style="display: flex; gap: 0.35rem; flex-wrap: wrap;">
                      <?php if (in_array($al['status'], ['LOCKED_BY_PRIMER', 'STANDBY_QUEUE'], true)): ?>
                        <button
                          type="button"
                          class="btn btn-primary btn-sm"
                          onclick='openApproveAllocModal(<?= (int) $al["id"] ?>, <?= json_encode($al["allocation_lot_code"]) ?>)'>
                          Setujui
                        </button>
                      <?php endif; ?>
                      <?php if (!in_array($al['status'], ['DELIVERED', 'VETOED', 'REASSIGNED', 'DEFAULTED'], true)): ?>
                        <button
                          type="button"
                          class="btn btn-danger btn-sm"
                          onclick='openRevokeAllocModal(<?= (int) $al["id"] ?>, <?= json_encode($al["allocation_lot_code"]) ?>)'>
                          Tarik Kuota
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

      <div class="disc-box">
        <div style="font-size: 0.8rem; font-weight: 600; margin-bottom: 0.4rem;">Forum Klarifikasi Teknis Tiket (Sekunder &mdash; Primer):</div>
        <?php if (empty($discs)): ?>
          <div style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 0.5rem;">Belum ada pertanyaan atau catatan teknis pada tiket ini.</div>
        <?php else: ?>
          <?php foreach ($discs as $d): ?>
            <div class="disc-item">
              <strong><?= e($d['full_name']) ?></strong> (<?= e($d['coop_name']) ?>)
              <span class="badge badge-neutral"><?= e($d['sender_role']) ?></span>
              <small style="color: var(--text-muted);">(<?= e($d['created_at']) ?>)</small>:
              <div style="margin-top: 0.2rem;"><?= e($d['message']) ?></div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
        <form method="POST" action="" style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
          <?= csrfField() ?>
          <input type="hidden" name="form_action" value="post_discussion">
          <input type="hidden" name="ticket_id" value="<?= $tid ?>">
          <input type="text" name="message" class="form-control" placeholder="Tulis arahan teknis / jawaban untuk Koperasi Primer..." required>
          <button type="submit" class="btn btn-secondary btn-sm">Kirim</button>
        </form>
      </div>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<!-- Modal Setujui Klaim Kuota -->
<div id="modalApproveAlloc" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="approveAllocTitle">Setujui Alokasi Kuota Primer</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalApproveAlloc">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="approve_allocation">
      <input type="hidden" name="allocation_id" id="app_alloc_id">
      <div class="form-group">
        <label class="form-label">Catatan Persetujuan (Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Kapasitas stok batch Primer terverifikasi sesuai standar grade"></textarea>
      </div>
      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalApproveAlloc">Batal</button>
        <button type="submit" class="btn btn-primary">Setujui Alokasi</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Alokasi Manual ke Primer -->
<div id="modalManualAssign" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="manualAssignTitle">Alokasi Manual Kuota ke Primer</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalManualAssign">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="manual_assign_quota">
      <input type="hidden" name="ticket_id" id="man_ticket_id">

      <div class="form-group">
        <label class="form-label">Pilih Koperasi Primer Tujuan</label>
        <select name="primer_id" class="form-control" required>
          <?php foreach ($verifiedPrimers as $vp): ?>
            <option value="<?= (int) $vp['id'] ?>">
              <?= e($vp['coop_code'] . ' — ' . $vp['name'] . ' (Kec. ' . $vp['district'] . ', Skor: ' . number_format((float) $vp['reliability_score'], 0) . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label" id="man_qty_label">Jumlah Kuota Dialokasikan</label>
        <input type="number" name="assign_qty" id="man_assign_qty" class="form-control" min="0.01" step="0.01" required>
      </div>

      <div class="form-group">
        <label class="form-label">Alasan Penugasan / Pengalihan Kuota (Wajib Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Pengalihan kuota cadangan ke Koperasi Cikajang untuk mempercepat pemenuhan jadwal kirim"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalManualAssign">Batal</button>
        <button type="submit" class="btn btn-primary">Tetapkan Alokasi</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Tarik / Batalkan Kuota Primer -->
<div id="modalRevokeAlloc" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="revokeAllocTitle">Tarik Kembali Kuota Alokasi</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalRevokeAlloc">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="revoke_allocation">
      <input type="hidden" name="allocation_id" id="rev_alloc_id">

      <div class="form-group">
        <label style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.85rem; cursor: pointer;">
          <input type="checkbox" name="apply_penalty" value="1">
          <span>Terapkan penalti skor reputasi (-<?= number_format($penaltyPoints, 0) ?> poin) karena wanprestasi / gagal siap H-2</span>
        </label>
      </div>

      <div class="form-group">
        <label class="form-label">Alasan Penarikan Kuota (Wajib Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Primer gagal konfirmasi H-2 sehingga kuota ditarik untuk dialihkan ke Primer lain"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalRevokeAlloc">Batal</button>
        <button type="submit" class="btn btn-danger">Tarik &amp; Kembalikan ke Tiket</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openApproveAllocModal(id, code) {
    document.getElementById('approveAllocTitle').textContent = 'Setujui Alokasi ' + code;
    document.getElementById('app_alloc_id').value = id;
    Kopsera.openModal('modalApproveAlloc');
  }

  function openManualAssignModal(data) {
    document.getElementById('manualAssignTitle').textContent = 'Alokasi Manual: ' + data.ticket_code;
    document.getElementById('man_ticket_id').value = data.ticket_id;
    document.getElementById('man_qty_label').textContent = 'Jumlah Kuota (' + data.unit + ', Maks: ' + data.rem_qty + ')';
    const qtyInput = document.getElementById('man_assign_qty');
    qtyInput.max = data.rem_qty;
    qtyInput.value = data.rem_qty;
    Kopsera.openModal('modalManualAssign');
  }

  function openRevokeAllocModal(id, code) {
    document.getElementById('revokeAllocTitle').textContent = 'Tarik Kuota ' + code;
    document.getElementById('rev_alloc_id').value = id;
    Kopsera.openModal('modalRevokeAlloc');
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>