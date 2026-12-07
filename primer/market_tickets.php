<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Bursa Tiket Permintaan & Diskusi Teknis';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'claim_quota') {
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $claimQty = round((float) ($_POST['claim_qty'] ?? 0), 2);
            $batchId = (int) ($_POST['batch_id'] ?? 0);

            if ($claimQty <= 0) {
                throw new RuntimeException('Jumlah kuota yang diklaim harus lebih besar dari 0.');
            }

            $db->beginTransaction();

            // 1. Kunci baris Koperasi Primer untuk cek status & skor reputasi
            $coopStmt = $db->prepare("
                SELECT id, name, reliability_score, verification_status
                FROM cooperatives
                WHERE id = :pid AND type = 'PRIMER'
                FOR UPDATE
            ");
            $coopStmt->execute([':pid' => $primerId]);
            $coop = $coopStmt->fetch();

            if (!$coop || $coop['verification_status'] !== 'VERIFIED') {
                throw new RuntimeException('Status Koperasi Primer Anda belum terverifikasi untuk mengklaim tiket.');
            }

            // 2. Kunci baris Demand Ticket
            $tStmt = $db->prepare("
                SELECT dt.*, c.product_id, c.status AS contract_status
                FROM demand_tickets dt
                INNER JOIN contracts c ON dt.contract_id = c.id
                WHERE dt.id = :tid
                FOR UPDATE
            ");
            $tStmt->execute([':tid' => $ticketId]);
            $ticket = $tStmt->fetch();

            if (!$ticket || !in_array($ticket['status'], ['OPEN', 'PARTIALLY_ALLOCATED'], true)) {
                throw new RuntimeException('Tiket permintaan sudah ditutup atau kuotanya telah terpenuhi.');
            }
            if (!in_array($ticket['contract_status'], ['WAITING_DP', 'ACTIVE', 'PRICE_LOCKED'], true)) {
                throw new RuntimeException('Kontrak untuk tiket ini belum aktif.');
            }
            if ($claimQty > (float) $ticket['remaining_qty']) {
                throw new RuntimeException('Jumlah klaim melebihi sisa kuota tiket (' . $ticket['remaining_qty'] . ').');
            }

            // 3. Pastikan Primer memiliki kapabilitas aktif untuk produk ini
            $capStmt = $db->prepare("
                SELECT id FROM primer_product_capabilities
                WHERE primer_id = :pid AND product_id = :prod_id AND is_active = 1
                LIMIT 1
            ");
            $capStmt->execute([
                ':pid'     => $primerId,
                ':prod_id' => (int) $ticket['product_id'],
            ]);
            if (!$capStmt->fetch()) {
                throw new RuntimeException('Komoditas/produk ini belum terdaftar pada kapabilitas aktif koperasi Anda.');
            }

            // 4. Penalti pembatasan kuota 20% jika skor reputasi < 75
            if ((float) $coop['reliability_score'] < 75.0) {
                $existingStmt = $db->prepare("
                    SELECT COALESCE(SUM(committed_qty), 0)
                    FROM demand_allocations
                    WHERE ticket_id = :tid
                      AND primer_id = :pid
                      AND status NOT IN ('VETOED', 'REASSIGNED', 'DEFAULTED')
                ");
                $existingStmt->execute([':tid' => $ticketId, ':pid' => $primerId]);
                $alreadyClaimed = (float) $existingStmt->fetchColumn();
                $maxAllowed = round((float) $ticket['total_qty'] * 0.20, 2);

                if (($alreadyClaimed + $claimQty) > $maxAllowed) {
                    throw new RuntimeException(
                        'Skor reputasi di bawah 75 membatasi maksimal 20% kuota tiket (' . number_format($maxAllowed, 2, ',', '.') . ').'
                    );
                }
            }

            // 5. Jika memilih Batch Stok anggota, kunci dan reservasi stoknya
            $linkedBatchId = null;
            if ($batchId > 0) {
                $bStmt = $db->prepare("
                    SELECT id, batch_code, available_qty, reserved_qty
                    FROM primer_inventory_batches
                    WHERE id = :bid AND primer_id = :pid AND product_id = :prod_id AND status = 'AVAILABLE'
                    FOR UPDATE
                ");
                $bStmt->execute([
                    ':bid'     => $batchId,
                    ':pid'     => $primerId,
                    ':prod_id' => (int) $ticket['product_id'],
                ]);
                $batch = $bStmt->fetch();
                if (!$batch) {
                    throw new RuntimeException('Batch stok anggota yang dipilih tidak ditemukan atau tidak sesuai produk.');
                }
                if ($claimQty > (float) $batch['available_qty']) {
                    throw new RuntimeException('Stok tersedia pada batch ' . $batch['batch_code'] . ' tidak mencukupi.');
                }

                $db->prepare("
                    UPDATE primer_inventory_batches
                    SET available_qty = available_qty - :q1,
                        reserved_qty = reserved_qty + :q2
                    WHERE id = :bid
                ")->execute([
                    ':q1'  => $claimQty,
                    ':q2'  => $claimQty,
                    ':bid' => $batchId,
                ]);
                $linkedBatchId = $batchId;
            }

            // 6. Simpan ke demand_allocations
            $lotCode = 'LOT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insAlloc = $db->prepare("
                INSERT INTO demand_allocations (
                    allocation_lot_code, ticket_id, primer_id, batch_id,
                    committed_qty, h2_checkin_status, status
                ) VALUES (
                    :lot, :tid, :pid, :bid,
                    :qty, 'PENDING', 'LOCKED_BY_PRIMER'
                )
            ");
            $insAlloc->execute([
                ':lot' => $lotCode,
                ':tid' => $ticketId,
                ':pid' => $primerId,
                ':bid' => $linkedBatchId,
                ':qty' => $claimQty,
            ]);
            $newAllocId = (int) $db->lastInsertId();

            // 7. Kurangi remaining_qty pada demand_tickets
            $newRemaining = round((float) $ticket['remaining_qty'] - $claimQty, 2);
            $newTicketStatus = ($newRemaining <= 0) ? 'FULLY_ALLOCATED' : 'PARTIALLY_ALLOCATED';

            $db->prepare("
                UPDATE demand_tickets
                SET remaining_qty = :rem,
                    status = :st
                WHERE id = :tid
            ")->execute([
                ':rem' => $newRemaining,
                ':st'  => $newTicketStatus,
                ':tid' => $ticketId,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $newAllocId,
                'PRIMER_CLAIM_TICKET_QUOTA',
                ['ticket_remaining_qty' => $ticket['remaining_qty']],
                [
                    'allocation_lot_code'  => $lotCode,
                    'ticket_code'          => $ticket['ticket_code'],
                    'committed_qty'        => $claimQty,
                    'batch_id'             => $linkedBatchId,
                    'ticket_remaining_qty' => $newRemaining,
                ],
                'Klaim kuota mandiri oleh Koperasi Primer pada bursa tiket permintaan.'
            );

            $db->commit();
            $flashSuccess = 'Klaim kuota berhasil dicatat dengan kode lot ' . $lotCode . '. Menunggu persetujuan Koperasi Sekunder.';
        } elseif ($action === 'post_discussion') {
            $ticketId = (int) ($_POST['ticket_id'] ?? 0);
            $message = trim($_POST['message'] ?? '');
            if ($message === '') {
                throw new RuntimeException('Pesan diskusi teknis tidak boleh kosong.');
            }

            $insDisc = $db->prepare("
                INSERT INTO ticket_discussions (ticket_id, sender_user_id, sender_coop_id, message)
                VALUES (:tid, :uid, :cid, :msg)
            ");
            $insDisc->execute([
                ':tid' => $ticketId,
                ':uid' => (int) $currentUser['id'],
                ':cid' => $primerId,
                ':msg' => $message,
            ]);
            $flashSuccess = 'Pertanyaan / catatan teknis berhasil dikirim ke moderator Sekunder.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

// Ambil Tiket Permintaan Terbuka (Identitas Buyer Disamarkan via masked_code)
$ticketsStmt = $db->prepare("
    SELECT
        dt.*,
        c.contract_number,
        c.contract_type,
        c.selected_grade,
        c.product_id,
        c.status AS contract_status,
        b.masked_code AS buyer_masked_code,
        b.business_sector,
        p.name AS product_name,
        p.unit,
        (
            SELECT COALESCE(SUM(da.committed_qty), 0)
            FROM demand_allocations da
            WHERE da.ticket_id = dt.id
              AND da.primer_id = :pid_sub
              AND da.status NOT IN ('VETOED', 'REASSIGNED', 'DEFAULTED')
        ) AS my_committed_qty
    FROM demand_tickets dt
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    INNER JOIN primer_product_capabilities ppc
        ON ppc.product_id = c.product_id
       AND ppc.primer_id = :pid_cap
       AND ppc.is_active = 1
    WHERE dt.status IN ('OPEN', 'PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER')
      AND c.status IN ('WAITING_DP', 'ACTIVE', 'PRICE_LOCKED')
    ORDER BY FIELD(dt.status, 'OPEN', 'PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER'), dt.delivery_date ASC
");
$ticketsStmt->execute([
    ':pid_sub' => $primerId,
    ':pid_cap' => $primerId,
]);
$tickets = $ticketsStmt->fetchAll();

// Ambil Batch Stok Tersedia milik Primer untuk Dropdown Klaim
$batchesStmt = $db->prepare("
    SELECT id, product_id, batch_code, grade_label, source_member_name, available_qty
    FROM primer_inventory_batches
    WHERE primer_id = :pid AND status = 'AVAILABLE' AND available_qty > 0
    ORDER BY production_date ASC
");
$batchesStmt->execute([':pid' => $primerId]);
$availableBatches = $batchesStmt->fetchAll();

// Ambil Diskusi Teknis untuk Tiket yang Tampil
$discByTicket = [];
if (!empty($tickets)) {
    $tIds = array_map(static fn($r) => (int) $r['id'], $tickets);
    $ph = implode(',', array_fill(0, count($tIds), '?'));
    $dStmt = $db->prepare("
        SELECT
            td.*,
            u.full_name,
            u.role AS sender_role,
            coop.name AS coop_name
        FROM ticket_discussions td
        INNER JOIN users u ON td.sender_user_id = u.id
        INNER JOIN cooperatives coop ON td.sender_coop_id = coop.id
        WHERE td.ticket_id IN ($ph)
          AND td.is_retracted = 0
        ORDER BY td.created_at ASC
    ");
    $dStmt->execute($tIds);
    foreach ($dStmt->fetchAll() as $dRow) {
        $discByTicket[(int) $dRow['ticket_id']][] = $dRow;
    }
}

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .mkt-card {
    background: var(--bg-surface);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-md);
    padding: 1.25rem;
    margin-bottom: 1.25rem;
    box-shadow: var(--shadow-xs);
  }
  .mkt-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1rem;
    flex-wrap: wrap;
    padding-bottom: 0.85rem;
    border-bottom: 1px solid var(--border-color);
  }
  .mkt-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
    gap: 0.75rem;
    margin: 0.85rem 0;
    padding: 0.8rem;
    background: var(--bg-subtle);
    border-radius: var(--radius-sm);
    font-size: 0.83rem;
  }
  .disc-wrap {
    margin-top: 0.9rem;
    padding: 0.85rem;
    background: #f8fafc;
    border: 1px solid var(--border-color);
    border-radius: var(--radius-sm);
  }
  .disc-row {
    padding: 0.45rem 0;
    border-bottom: 1px dashed var(--border-color);
    font-size: 0.82rem;
  }
  .disc-row:last-of-type {
    border-bottom: none;
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="alert alert-info">
  <strong>Perlindungan Rantai Pasok Kopsera:</strong> Identitas perusahaan Buyer ditampilkan menggunakan <strong>Kode Anonim</strong>. Seluruh pengiriman dan penagihan dikoordinasikan satu pintu melalui Koperasi Sekunder Kabupaten Garut.
</div>

<?php if (empty($tickets)): ?>
  <div class="card" style="text-align: center; color: var(--text-muted); padding: 2rem;">
    Saat ini belum ada tiket permintaan terbuka yang sesuai dengan kapabilitas produk koperasi Anda.
  </div>
<?php else: ?>
  <?php foreach ($tickets as $tk): ?>
    <?php
      $tid = (int) $tk['id'];
      $remQty = (float) $tk['remaining_qty'];
      $canClaim = in_array($tk['status'], ['OPEN', 'PARTIALLY_ALLOCATED'], true) && $remQty > 0;
      $discs = $discByTicket[$tid] ?? [];
    ?>
    <div class="mkt-card">
      <div class="mkt-top">
        <div>
          <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.3rem;">
            <strong><?= e($tk['ticket_code']) ?></strong>
            <span class="badge badge-info"><?= e($tk['status']) ?></span>
            <span class="badge badge-neutral"><?= e($tk['buyer_masked_code']) ?> (<?= e($tk['business_sector']) ?>)</span>
            <span class="badge badge-neutral">Termin #<?= (int) $tk['termin_number'] ?></span>
          </div>
          <div style="font-size: 0.95rem; font-weight: 700;">
            <?= e($tk['product_name']) ?> &mdash; Mutu/Grade: <?= e($tk['selected_grade']) ?>
          </div>
        </div>
        <div>
          <?php if ($canClaim): ?>
            <button
              type="button"
              class="btn btn-primary btn-sm"
              onclick='openClaimModal(<?= json_encode([
                  "ticket_id"    => $tid,
                  "ticket_code"  => $tk["ticket_code"],
                  "product_id"   => (int) $tk["product_id"],
                  "product_name" => $tk["product_name"],
                  "rem_qty"      => $remQty,
                  "unit"         => $tk["unit"],
                  "unit_price"   => (float) $tk["primer_unit_price"],
              ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
              Klaim Kuota Suplai
            </button>
          <?php else: ?>
            <span class="badge badge-success">Kuota Terpenuhi</span>
          <?php endif; ?>
        </div>
      </div>

      <div class="mkt-grid">
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Jadwal Kirim</span>
          <strong><?= e($tk['delivery_date']) ?></strong>
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Sisa Kuota Tersedia</span>
          <strong style="color: var(--brand-primary);"><?= number_format($remQty, 0, ',', '.') ?> <?= e($tk['unit']) ?></strong>
          <small style="color: var(--text-muted);">dari <?= number_format((float) $tk['total_qty'], 0, ',', '.') ?></small>
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Harga Bersih Diterima Primer</span>
          <strong><?= formatRupiah($tk['primer_unit_price']) ?> / <?= e($tk['unit']) ?></strong>
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Komitmen Koperasi Anda</span>
          <strong><?= number_format((float) $tk['my_committed_qty'], 0, ',', '.') ?> <?= e($tk['unit']) ?></strong>
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Jalur Logistik</span>
          <strong><?= e($tk['delivery_mode']) ?></strong>
        </div>
      </div>

      <div class="disc-wrap">
        <div style="font-size: 0.8rem; font-weight: 600; margin-bottom: 0.4rem;">Forum Klarifikasi Teknis (Primer &mdash; Sekunder):</div>
        <?php if (empty($discs)): ?>
          <div style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 0.5rem;">Belum ada diskusi teknis pada tiket ini.</div>
        <?php else: ?>
          <?php foreach ($discs as $d): ?>
            <div class="disc-row">
              <strong><?= e($d['full_name']) ?></strong> (<?= e($d['coop_name']) ?>)
              <span class="badge badge-neutral"><?= e($d['sender_role']) ?></span>
              <small style="color: var(--text-muted);"><?= e($d['created_at']) ?></small>
              <div style="margin-top: 0.2rem;"><?= e($d['message']) ?></div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
        <form method="POST" action="" style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
          <?= csrfField() ?>
          <input type="hidden" name="form_action" value="post_discussion">
          <input type="hidden" name="ticket_id" value="<?= $tid ?>">
          <input type="text" name="message" class="form-control" placeholder="Tanyakan detail ukuran/kemasan/jadwal ke Koperasi Sekunder..." required>
          <button type="submit" class="btn btn-secondary btn-sm">Kirim</button>
        </form>
      </div>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<!-- Modal Klaim Kuota Tiket -->
<div id="modalClaimQuota" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="claimModalTitle">Klaim Kuota Suplai</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalClaimQuota">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="claim_quota">
      <input type="hidden" name="ticket_id" id="clm_ticket_id">

      <div class="form-group">
        <label class="form-label" id="clm_qty_label">Jumlah Kuota yang Disanggupi</label>
        <input type="number" name="claim_qty" id="clm_qty" class="form-control" min="0.01" step="0.01" oninput="updateClaimEstimate()" required>
        <span class="form-hint" id="clm_est_hint">Estimasi nilai bersih: Rp 0</span>
      </div>

      <div class="form-group">
        <label class="form-label">Tautkan Batch Stok Anggota (Opsional — Reservasi FIFO)</label>
        <select name="batch_id" id="clm_batch_select" class="form-control"></select>
        <span class="form-hint">Jika dipilih, stok pada batch anggota otomatis di-reservasi sebesar kuota klaim.</span>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalClaimQuota">Batal</button>
        <button type="submit" class="btn btn-primary">Kunci Komitmen Kuota</button>
      </div>
    </form>
  </div>
</div>

<script>
  const PRIMER_BATCHES = <?= json_encode($availableBatches, JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  let activeClaimData = null;

  function updateClaimEstimate() {
    if (!activeClaimData) return;
    const qty = parseFloat(document.getElementById('clm_qty').value) || 0;
    const est = qty * activeClaimData.unit_price;
    document.getElementById('clm_est_hint').textContent =
      'Estimasi pendapatan bersih sebelum susut QC: ' + Kopsera.formatRupiah(est);
  }

  function openClaimModal(data) {
    activeClaimData = data;
    document.getElementById('claimModalTitle').textContent = 'Klaim Kuota: ' + data.ticket_code + ' (' + data.product_name + ')';
    document.getElementById('clm_ticket_id').value = data.ticket_id;
    document.getElementById('clm_qty_label').textContent = 'Jumlah Sanggup Suplai (' + data.unit + ', Maks: ' + data.rem_qty + ')';

    const qtyInput = document.getElementById('clm_qty');
    qtyInput.max = data.rem_qty;
    qtyInput.value = data.rem_qty;

    const bSel = document.getElementById('clm_batch_select');
    bSel.innerHTML = '<option value="0">-- Tanpa Reservasi Batch Spesifik (Siapkan Menjelang H-2) --</option>';
    PRIMER_BATCHES.filter(b => Number(b.product_id) === Number(data.product_id)).forEach(b => {
      const opt = document.createElement('option');
      opt.value = b.id;
      opt.textContent = b.batch_code + ' — ' + b.source_member_name + ' (Grade ' + b.grade_label + ', Tersedia: ' + b.available_qty + ' ' + data.unit + ')';
      bSel.appendChild(opt);
    });

    updateClaimEstimate();
    Kopsera.openModal('modalClaimQuota');
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>