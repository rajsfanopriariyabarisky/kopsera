<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_BUYER]);
$buyerId = (int) $currentUser['buyer_id'];
$pageTitle = 'Tagihan (Invoice) & Pembayaran';

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'upload_payment_proof') {
            $invoiceId = (int) ($_POST['invoice_id'] ?? 0);

            $stmt = $db->prepare("
                SELECT i.id, i.invoice_number, i.payment_status
                FROM invoices i
                INNER JOIN contracts c ON i.contract_id = c.id
                WHERE i.id = :id AND c.buyer_id = :bid
                LIMIT 1
            ");
            $stmt->execute([':id' => $invoiceId, ':bid' => $buyerId]);
            $inv = $stmt->fetch();

            if (!$inv) {
                throw new RuntimeException('Data tagihan tidak ditemukan.');
            }
            if ($inv['payment_status'] === 'PAID') {
                throw new RuntimeException('Tagihan ini sudah lunas.');
            }
            if (empty($_FILES['payment_proof']['name'])) {
                throw new RuntimeException('Pilih file bukti transfer (JPG, PNG, WEBP, atau PDF) terlebih dahulu.');
            }

            $storedPath = validateAndStoreUpload($_FILES['payment_proof'], 'payments', ['jpg', 'png', 'webp', 'pdf']);

            $upd = $db->prepare("
                UPDATE invoices
                SET payment_proof_file = :file,
                    payment_status = 'VERIFICATION_PENDING'
                WHERE id = :id
            ");
            $upd->execute([
                ':file' => $storedPath,
                ':id'   => $invoiceId,
            ]);

            $flashSuccess = 'Bukti pembayaran untuk ' . $inv['invoice_number'] . ' berhasil diunggah dan sedang diverifikasi oleh bagian keuangan Koperasi Sekunder.';
        }
    } catch (Throwable $e) {
        $flashError = $e->getMessage();
    }
}

// Ambil Info Rekening Escrow Resmi Koperasi Sekunder
$sekunderStmt = $db->prepare("SELECT name, bank_name, bank_account_number, bank_account_holder FROM cooperatives WHERE id = :sid LIMIT 1");
$sekunderStmt->execute([':sid' => SEKUNDER_COOP_ID]);
$sekunderBank = $sekunderStmt->fetch();

// Ambil Seluruh Invoice Buyer
$invoicesStmt = $db->prepare("
    SELECT
        i.*,
        c.contract_number,
        c.contract_type,
        p.name AS product_name
    FROM invoices i
    INNER JOIN contracts c ON i.contract_id = c.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE c.buyer_id = :bid
    ORDER BY FIELD(i.payment_status, 'UNPAID', 'OVERDUE', 'VERIFICATION_PENDING', 'PAID'), i.due_date ASC
");
$invoicesStmt->execute([':bid' => $buyerId]);
$invoices = $invoicesStmt->fetchAll();

$totalUnpaid = 0.0;
$totalVerifying = 0.0;
$totalPaid = 0.0;
foreach ($invoices as $row) {
    $amt = (float) $row['gross_amount'];
    if ($row['payment_status'] === 'PAID') {
        $totalPaid += $amt;
    } elseif ($row['payment_status'] === 'VERIFICATION_PENDING') {
        $totalVerifying += $amt;
    } else {
        $totalUnpaid += $amt;
    }
}

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .escrow-banner {
    background: var(--bg-surface);
    border: 1px solid var(--border-color);
    border-left: 4px solid var(--brand-primary);
    border-radius: var(--radius-sm);
    padding: 0.9rem 1.1rem;
    margin-bottom: 1.25rem;
    font-size: 0.85rem;
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="escrow-banner">
  <strong>Rekening Resmi Pembayaran (Escrow Koperasi Sekunder):</strong><br>
  <?php if ($sekunderBank && !empty($sekunderBank['bank_account_number'])): ?>
    <?= e($sekunderBank['bank_name']) ?> — No. Rek: <strong><?= e($sekunderBank['bank_account_number']) ?></strong> a.n. <strong><?= e($sekunderBank['bank_account_holder']) ?></strong>
  <?php else: ?>
    <strong><?= e(APP_FULL_NAME) ?></strong> — Hubungi Finance Sekunder untuk instruksi nomor virtual account / transfer kliring.
  <?php endif; ?>
</div>

<div class="stat-grid">
  <div class="stat-card">
    <div class="stat-label">Tagihan Wajib Dibayar</div>
    <div class="stat-value" style="color: <?= $totalUnpaid > 0 ? 'var(--danger-text)' : 'var(--text-primary)' ?>;">
      <?= formatRupiah($totalUnpaid) ?>
    </div>
    <div class="stat-foot">Segera unggah bukti transfer sebelum jatuh tempo</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Dalam Verifikasi Mutasi</div>
    <div class="stat-value"><?= formatRupiah($totalVerifying) ?></div>
    <div class="stat-foot">Sedang dicek oleh admin keuangan Sekunder</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Total Pembayaran Lunas</div>
    <div class="stat-value" style="color: var(--brand-primary);"><?= formatRupiah($totalPaid) ?></div>
    <div class="stat-foot">Tercatat resmi pada buku besar Kopsera</div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Daftar Tagihan (Invoice) & Unggah Bukti Pembayaran</h2>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>No. Invoice & Jenis</th>
          <th>Kontrak & Produk</th>
          <th>Nominal Tagihan</th>
          <th>Jatuh Tempo</th>
          <th>Status</th>
          <th>Bukti Transfer / Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($invoices)): ?>
          <tr>
            <td colspan="6" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada tagihan (invoice) untuk akun perusahaan Anda.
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
                <strong><?= e($inv['contract_number']) ?></strong><br>
                <small style="color: var(--text-secondary);"><?= e($inv['product_name']) ?></small>
              </td>
              <td><strong style="font-size: 0.95rem;"><?= formatRupiah($inv['gross_amount']) ?></strong></td>
              <td><?= e($inv['due_date']) ?></td>
              <td>
                <?php if ($inv['payment_status'] === 'PAID'): ?>
                  <span class="badge badge-success">LUNAS (PAID)</span><br>
                  <small style="color: var(--text-muted);"><?= e($inv['paid_at'] ?? '') ?></small>
                <?php elseif ($inv['payment_status'] === 'VERIFICATION_PENDING'): ?>
                  <span class="badge badge-warning">MENUNGGU VERIFIKASI</span>
                <?php else: ?>
                  <span class="badge badge-danger"><?= e($inv['payment_status']) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?php if (!empty($inv['payment_proof_file'])): ?>
                  <a href="<?= e(BASE_URL . '/' . $inv['payment_proof_file']) ?>" target="_blank" rel="noopener" style="display: inline-block; margin-bottom: 0.35rem;">
                    Lihat Bukti Unggahan
                  </a><br>
                <?php endif; ?>

                <?php if ($inv['payment_status'] !== 'PAID'): ?>
                  <button
                    type="button"
                    class="btn btn-primary btn-sm"
                    onclick='openUploadProofModal(<?= json_encode([
                        "id"     => (int) $inv["id"],
                        "inv_no" => $inv["invoice_number"],
                        "amount" => formatRupiah($inv["gross_amount"]),
                    ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                    <?= !empty($inv['payment_proof_file']) ? 'Unggah Ulang Bukti' : 'Unggah Bukti Bayar' ?>
                  </button>
                <?php else: ?>
                  <span style="color: var(--text-muted); font-size: 0.8rem;">Selesai</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Unggah Bukti Transfer -->
<div id="modalUploadProof" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="uploadProofTitle">Unggah Bukti Pembayaran</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalUploadProof">Tutup</button>
    </div>
    <form method="POST" action="" enctype="multipart/form-data">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="upload_payment_proof">
      <input type="hidden" name="invoice_id" id="proof_invoice_id">

      <div class="alert alert-info" id="proofAmountInfo" style="margin-bottom: 0.9rem;">
        Nominal tagihan: <strong>Rp 0</strong>
      </div>

      <div class="form-group">
        <label class="form-label" for="payment_proof_file">Pilih File Bukti Transfer / Resi Bank</label>
        <input type="file" name="payment_proof" id="payment_proof_file" class="form-control" accept=".jpg,.jpeg,.png,.webp,.pdf" required>
        <span class="form-hint">Format yang diterima: JPG, PNG, WEBP, atau PDF (maksimal 5 MB).</span>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalUploadProof">Batal</button>
        <button type="submit" class="btn btn-primary">Kirim Bukti Pembayaran</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openUploadProofModal(data) {
    document.getElementById('uploadProofTitle').textContent = 'Bukti Transfer: ' + data.inv_no;
    document.getElementById('proof_invoice_id').value = data.id;
    document.getElementById('proofAmountInfo').innerHTML = 'Nominal yang harus ditransfer: <strong>' + data.amount + '</strong>';
    Kopsera.openModal('modalUploadProof');
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>