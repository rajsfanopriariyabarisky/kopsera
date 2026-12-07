<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Verifikasi Invoice & Split-Ledger';

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'verify_invoice_paid') {
            $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($reason === '') {
                throw new RuntimeException('Catatan verifikasi mutasi bank wajib diisi.');
            }

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT i.*, c.buyer_id, c.status AS contract_status, b.tier AS buyer_tier
                FROM invoices i
                INNER JOIN contracts c ON i.contract_id = c.id
                INNER JOIN buyers b ON c.buyer_id = b.id
                WHERE i.id = :id
                FOR UPDATE
            ");
            $stmt->execute([':id' => $invoiceId]);
            $inv = $stmt->fetch();

            if (!$inv) {
                throw new RuntimeException('Data invoice tidak ditemukan.');
            }
            if ($inv['payment_status'] === 'PAID_VERIFIED') {
                throw new RuntimeException('Invoice ini sudah berstatus lunas terverifikasi (PAID_VERIFIED).');
            }

            // 1. Tandai Invoice Lunas Terverifikasi
            $updInv = $db->prepare("
                UPDATE invoices
                SET payment_status = 'PAID_VERIFIED',
                    verified_by = :uid,
                    verified_at = NOW()
                WHERE id = :id
            ");
            $updInv->execute([':uid' => (int) $currentUser['id'], ':id' => $invoiceId]);

            // 2. Jika ini Invoice DOWN_PAYMENT untuk Kontrak WAITING_DP, aktifkan kontrak
            if ($inv['invoice_type'] === 'DOWN_PAYMENT' && $inv['contract_status'] === 'WAITING_DP') {
                $db->prepare("UPDATE contracts SET status = 'ACTIVE' WHERE id = :cid")
                   ->execute([':cid' => (int) $inv['contract_id']]);
            }

            // 3. Jika Buyer Tier 2 TOP melunasi FINAL_SETTLEMENT, pulihkan plafon kreditnya
            if ($inv['buyer_tier'] === 'TIER_2_TOP' && $inv['invoice_type'] === 'FINAL_SETTLEMENT') {
                $db->prepare("
                    UPDATE buyers
                    SET current_exposure = GREATEST(0, current_exposure - :amt)
                    WHERE id = :bid
                ")->execute([
                    ':amt' => (float) $inv['gross_amount'],
                    ':bid' => (int) $inv['buyer_id'],
                ]);
            }

            // 4. Perbarui status Split-Ledger yang terhubung dengan invoice ini
            $ledgersStmt = $db->prepare("
                SELECT sl.id, sl.recipient_type, coop.bank_account_number
                FROM settlement_ledgers sl
                INNER JOIN cooperatives coop ON sl.cooperative_id = coop.id
                WHERE sl.invoice_id = :inv_id
                  AND sl.disbursement_status <> 'TRANSFERRED'
                FOR UPDATE
            ");
            $ledgersStmt->execute([':inv_id' => $invoiceId]);

            $updLedger = $db->prepare("UPDATE settlement_ledgers SET disbursement_status = :st WHERE id = :id");
            foreach ($ledgersStmt->fetchAll() as $lg) {
                if ($lg['recipient_type'] === 'PRIMER_NET') {
                    $nextSt = !empty($lg['bank_account_number']) ? 'PENDING_TRANSFER' : 'PENDING_BANK_DATA';
                } else {
                    $nextSt = 'TRANSFERRED';
                }
                $updLedger->execute([':st' => $nextSt, ':id' => (int) $lg['id']]);
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'invoices',
                $invoiceId,
                'CONFIRM_BUYER_INVOICE_PAID',
                ['payment_status' => $inv['payment_status']],
                ['payment_status' => 'PAID_VERIFIED', 'gross_amount' => $inv['gross_amount']],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Pembayaran Invoice ' . $inv['invoice_number'] . ' diverifikasi lunas. Dana hak Koperasi Primer siap ditransfer.';
        } elseif ($action === 'disburse_primer_ledger') {
            $ledgerId = (int) ($_POST['ledger_id'] ?? 0);
            $transferRef = trim($_POST['transfer_reference'] ?? '');
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($transferRef === '' || $reason === '') {
                throw new RuntimeException('Nomor referensi transfer bank dan catatan audit wajib diisi.');
            }

            $db->beginTransaction();

            $lStmt = $db->prepare("
                SELECT
                    sl.*,
                    coop.name AS primer_name,
                    coop.bank_account_number,
                    inv.payment_status AS invoice_payment_status,
                    da.ticket_id
                FROM settlement_ledgers sl
                INNER JOIN cooperatives coop ON sl.cooperative_id = coop.id
                INNER JOIN invoices inv ON sl.invoice_id = inv.id
                LEFT JOIN demand_allocations da ON sl.allocation_id = da.id
                WHERE sl.id = :id
                FOR UPDATE
            ");
            $lStmt->execute([':id' => $ledgerId]);
            $ledger = $lStmt->fetch();

            if (!$ledger || $ledger['recipient_type'] !== 'PRIMER_NET') {
                throw new RuntimeException('Entri pencairan dana Primer tidak ditemukan.');
            }
            if ($ledger['invoice_payment_status'] !== 'PAID_VERIFIED') {
                throw new RuntimeException('Tagihan Buyer terkait belum berstatus PAID_VERIFIED. Verifikasi pembayaran Buyer terlebih dahulu.');
            }
            if ($ledger['disbursement_status'] === 'TRANSFERRED') {
                throw new RuntimeException('Dana ledger ini sudah berstatus TRANSFERRED.');
            }
            if (empty($ledger['bank_account_number'])) {
                throw new RuntimeException('Rekening bank Koperasi Primer belum dilengkapi. Lengkapi di menu 5 Koperasi Primer.');
            }

            $upd = $db->prepare("
                UPDATE settlement_ledgers
                SET disbursement_status = 'TRANSFERRED',
                    transfer_ref = :ref
                WHERE id = :id
            ");
            $upd->execute([':ref' => $transferRef, ':id' => $ledgerId]);

            // Jika seluruh pencairan Primer pada tiket ini sudah TRANSFERRED, naikkan status tiket ke SETTLED
            if (!empty($ledger['ticket_id'])) {
                $unsettledStmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM settlement_ledgers sl
                    INNER JOIN demand_allocations da ON sl.allocation_id = da.id
                    WHERE da.ticket_id = :tid
                      AND sl.recipient_type = 'PRIMER_NET'
                      AND sl.disbursement_status <> 'TRANSFERRED'
                ");
                $unsettledStmt->execute([':tid' => (int) $ledger['ticket_id']]);
                if ((int) $unsettledStmt->fetchColumn() === 0) {
                    $db->prepare("
                        UPDATE demand_tickets
                        SET status = 'SETTLED'
                        WHERE id = :tid AND status = 'QC_COMPLETED'
                    ")->execute([':tid' => (int) $ledger['ticket_id']]);
                }
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'settlement_ledgers',
                $ledgerId,
                'DISBURSE_NET_PAYOUT_TO_PRIMER',
                ['disbursement_status' => $ledger['disbursement_status']],
                [
                    'disbursement_status' => 'TRANSFERRED',
                    'ledger_code'         => $ledger['ledger_code'],
                    'primer_name'         => $ledger['primer_name'],
                    'net_amount'          => $ledger['net_amount'],
                    'transfer_ref'        => $transferRef,
                ],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Pencairan dana sebesar ' . formatRupiah($ledger['net_amount']) . ' ke ' . $ledger['primer_name'] . ' berhasil dicatat.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$invoices = $db->query("
    SELECT
        i.*,
        c.contract_number,
        b.company_name AS buyer_name,
        dt.ticket_code
    FROM invoices i
    INNER JOIN contracts c ON i.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    LEFT JOIN demand_tickets dt ON i.ticket_id = dt.id
    ORDER BY FIELD(i.payment_status, 'OVERDUE', 'UNPAID', 'PARTIAL', 'PAID_VERIFIED'), i.created_at DESC
")->fetchAll();

$ledgers = $db->query("
    SELECT
        sl.*,
        coop.coop_code,
        coop.name AS primer_name,
        coop.bank_name,
        coop.bank_account_number,
        coop.bank_account_holder,
        da.allocation_lot_code,
        da.committed_qty,
        inv.invoice_number,
        inv.payment_status AS invoice_payment_status
    FROM settlement_ledgers sl
    INNER JOIN cooperatives coop ON sl.cooperative_id = coop.id
    INNER JOIN invoices inv ON sl.invoice_id = inv.id
    LEFT JOIN demand_allocations da ON sl.allocation_id = da.id
    ORDER BY FIELD(sl.disbursement_status, 'PENDING_TRANSFER', 'PENDING_BANK_DATA', 'TRANSFERRED'), sl.created_at DESC
")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .bank-pill {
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
    <h2 class="card-title">1. Verifikasi Pembayaran Tagihan (Invoice) dari Buyer</h2>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Nomor Invoice &amp; Jenis</th>
          <th>Perusahaan Buyer</th>
          <th>Nominal Tagihan</th>
          <th>Jatuh Tempo</th>
          <th>Bukti Bayar</th>
          <th>Status</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($invoices)): ?>
          <tr>
            <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada invoice yang diterbitkan.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($invoices as $inv): ?>
            <tr>
              <td>
                <strong><?= e($inv['invoice_number']) ?></strong><br>
                <span class="badge badge-neutral"><?= e($inv['invoice_type']) ?></span>
              </td>
              <td>
                <strong><?= e($inv['buyer_name']) ?></strong><br>
                <small style="color: var(--text-muted);">
                  Kontrak: <?= e($inv['contract_number']) ?>
                  <?= !empty($inv['ticket_code']) ? ' &bull; Tiket: ' . e($inv['ticket_code']) : '' ?>
                </small>
              </td>
              <td><strong><?= formatRupiah($inv['gross_amount']) ?></strong></td>
              <td><?= e($inv['due_date']) ?></td>
              <td>
                <?php if (!empty($inv['payment_proof'])): ?>
                  <a href="<?= e(BASE_URL . '/' . $inv['payment_proof']) ?>" target="_blank" rel="noopener">Lihat Bukti Transfer</a>
                <?php else: ?>
                  <span style="color: var(--text-muted);">Belum diunggah</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($inv['payment_status'] === 'PAID_VERIFIED'): ?>
                  <span class="badge badge-success">PAID_VERIFIED</span>
                <?php elseif ($inv['payment_status'] === 'PARTIAL'): ?>
                  <span class="badge badge-warning">PARTIAL</span>
                <?php else: ?>
                  <span class="badge badge-danger"><?= e($inv['payment_status']) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($inv['payment_status'] !== 'PAID_VERIFIED'): ?>
                  <button
                    type="button"
                    class="btn btn-primary btn-sm"
                    onclick='openVerifyInvModal(<?= (int) $inv["id"] ?>, <?= json_encode($inv["invoice_number"]) ?>)'>
                    Konfirmasi Lunas
                  </button>
                <?php else: ?>
                  <small style="color: var(--text-muted);">Terverifikasi <?= e($inv['verified_at']) ?></small>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">2. Buku Besar Split-Ledger &amp; Pencairan Dana ke Koperasi Primer</h2>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Kode Ledger &amp; Pos</th>
          <th>Penerima Dana</th>
          <th>Rekening Tujuan</th>
          <th>Referensi Invoice &amp; Lot</th>
          <th>Nominal Bersih</th>
          <th>Status Pencairan</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($ledgers)): ?>
          <tr>
            <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada pembukuan Split-Ledger (terbentuk otomatis setelah BUYER_FINAL_BAST diterbitkan).
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($ledgers as $lg): ?>
            <?php
              $isInvoicePaid = ($lg['invoice_payment_status'] === 'PAID_VERIFIED');
              $hasBankAccount = !empty($lg['bank_account_number']);
            ?>
            <tr>
              <td>
                <strong><?= e($lg['ledger_code']) ?></strong><br>
                <span class="badge <?= $lg['recipient_type'] === 'PRIMER_NET' ? 'badge-info' : 'badge-neutral' ?>">
                  <?= e($lg['recipient_type']) ?>
                </span>
              </td>
              <td><strong><?= e($lg['primer_name']) ?></strong></td>
              <td class="bank-pill">
                <?php if ($hasBankAccount): ?>
                  <?= e($lg['bank_name']) ?> &mdash; <strong><?= e($lg['bank_account_number']) ?></strong><br>
                  a.n. <?= e($lg['bank_account_holder']) ?>
                <?php else: ?>
                  <span style="color: var(--warning-text);">Rekening belum diisi</span>
                <?php endif; ?>
              </td>
              <td class="bank-pill">
                Inv: <strong><?= e($lg['invoice_number']) ?></strong> (<?= e($lg['invoice_payment_status']) ?>)<br>
                Lot: <?= e($lg['allocation_lot_code'] ?? '-') ?>
              </td>
              <td><strong style="color: var(--brand-primary);"><?= formatRupiah($lg['net_amount']) ?></strong></td>
              <td>
                <?php if ($lg['disbursement_status'] === 'TRANSFERRED'): ?>
                  <span class="badge badge-success">TRANSFERRED</span><br>
                  <small style="color: var(--text-muted);">Ref: <?= e($lg['transfer_ref'] ?? '-') ?></small>
                <?php elseif (!$isInvoicePaid): ?>
                  <span class="badge badge-warning">TUNGGU BAYAR BUYER</span>
                <?php elseif (!$hasBankAccount): ?>
                  <span class="badge badge-warning">PENDING_BANK_DATA</span>
                <?php else: ?>
                  <span class="badge badge-info">PENDING_TRANSFER</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($lg['recipient_type'] === 'PRIMER_NET' && $lg['disbursement_status'] !== 'TRANSFERRED'): ?>
                  <?php if (!$isInvoicePaid): ?>
                    <small style="color: var(--text-muted);">Lunasi Invoice Buyer dahulu</small>
                  <?php elseif (!$hasBankAccount): ?>
                    <a href="<?= e(BASE_URL . '/sekunder/primers.php') ?>" class="btn btn-secondary btn-sm">Isi Rekening</a>
                  <?php else: ?>
                    <button
                      type="button"
                      class="btn btn-primary btn-sm"
                      onclick='openDisburseModal(<?= json_encode([
                          "id"          => (int) $lg["id"],
                          "primer_name" => $lg["primer_name"],
                          "amount"      => formatRupiah($lg["net_amount"]),
                      ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                      Catat Transfer Cair
                    </button>
                  <?php endif; ?>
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

<!-- Modal Konfirmasi Invoice Buyer Lunas -->
<div id="modalVerifyInv" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="verifyInvTitle">Konfirmasi Pelunasan Invoice</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeVerifyInvModal()">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="verify_invoice_paid">
      <input type="hidden" name="invoice_id" id="ver_inv_id">
      <div class="form-group">
        <label class="form-label">Nomor Mutasi / Catatan Verifikasi Bank (Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Dana masuk ke rekening escrow Kopsera Garut sesuai mutasi BJB"></textarea>
      </div>
      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeVerifyInvModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Sahkan Lunas</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Catat Pencairan ke Rekening Primer -->
<div id="modalDisburse" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="disburseTitle">Catat Transfer Pencairan ke Primer</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeDisburseModal()">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="disburse_primer_ledger">
      <input type="hidden" name="ledger_id" id="disb_ledger_id">

      <div class="form-group">
        <label class="form-label">Nomor Referensi / Bukti Transfer Bank</label>
        <input type="text" name="transfer_reference" class="form-control" required placeholder="Contoh: TRF-BJB-20261205-001">
      </div>

      <div class="form-group">
        <label class="form-label">Catatan Pencairan (Wajib Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Pencairan bersih hasil panen ke rekening resmi Koperasi Primer"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeDisburseModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Bukti Cair</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openVerifyInvModal(id, invNo) {
    document.getElementById('verifyInvTitle').textContent = 'Konfirmasi Lunas: ' + invNo;
    document.getElementById('ver_inv_id').value = id;
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalVerifyInv');
    } else {
      document.getElementById('modalVerifyInv').classList.add('open');
    }
  }

  function closeVerifyInvModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalVerifyInv');
    } else {
      document.getElementById('modalVerifyInv').classList.remove('open');
    }
  }

  function openDisburseModal(data) {
    document.getElementById('disburseTitle').textContent = 'Transfer ' + data.amount + ' ke ' + data.primer_name;
    document.getElementById('disb_ledger_id').value = data.id;
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalDisburse');
    } else {
      document.getElementById('modalDisburse').classList.add('open');
    }
  }

  function closeDisburseModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalDisburse');
    } else {
      document.getElementById('modalDisburse').classList.remove('open');
    }
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>