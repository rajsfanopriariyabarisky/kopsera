<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Hasil QC BAST & Pencairan Dana';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);

// 1. Rekap Dana Bersih Primer (PRIMER_NET) dari settlement_ledgers
$ledgersStmt = $db->prepare("
    SELECT
        sl.*,
        inv.invoice_number,
        inv.payment_status AS invoice_payment_status,
        da.allocation_lot_code,
        da.committed_qty,
        p.name AS product_name,
        p.unit,
        q.bast_doc_number,
        q.accepted_net_qty,
        q.rejected_qty,
        q.natural_shrinkage_qty
    FROM settlement_ledgers sl
    INNER JOIN invoices inv ON sl.invoice_id = inv.id
    LEFT JOIN demand_allocations da ON sl.allocation_id = da.id
    LEFT JOIN demand_tickets dt ON da.ticket_id = dt.id
    LEFT JOIN contracts c ON dt.contract_id = c.id
    LEFT JOIN products_catalog p ON c.product_id = p.id
    LEFT JOIN qc_bast_records q ON q.allocation_id = da.id AND q.stage = 'BUYER_FINAL_BAST'
    WHERE sl.cooperative_id = :pid
      AND sl.recipient_type = 'PRIMER_NET'
    ORDER BY FIELD(sl.disbursement_status, 'PENDING_TRANSFER', 'PENDING_BANK_DATA', 'TRANSFERRED'), sl.created_at DESC
");
$ledgersStmt->execute([':pid' => $primerId]);
$ledgers = $ledgersStmt->fetchAll();

$totalDisbursed = 0.0;
$totalReadyTransfer = 0.0;
$totalWaitingBuyer = 0.0;

foreach ($ledgers as $lg) {
    $amt = (float) $lg['net_amount'];
    if ($lg['disbursement_status'] === 'TRANSFERRED') {
        $totalDisbursed += $amt;
    } elseif ($lg['invoice_payment_status'] === 'PAID_VERIFIED') {
        $totalReadyTransfer += $amt;
    } else {
        $totalWaitingBuyer += $amt;
    }
}

// 2. Riwayat Hasil Pemeriksaan QC & BAST Lot Milik Primer
$qcStmt = $db->prepare("
    SELECT
        q.*,
        da.allocation_lot_code,
        c.selected_grade,
        p.name AS product_name,
        p.unit
    FROM qc_bast_records q
    INNER JOIN demand_allocations da ON q.allocation_id = da.id
    INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE da.primer_id = :pid
    ORDER BY q.verified_at DESC, q.id DESC
");
$qcStmt->execute([':pid' => $primerId]);
$qcRecords = $qcStmt->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<div class="stat-grid">
  <div class="stat-card">
    <div class="stat-label">Sudah Ditransfer ke Rekening Primer</div>
    <div class="stat-value" style="color: var(--brand-primary);"><?= formatRupiah($totalDisbursed) ?></div>
    <div class="stat-foot">Status pencairan selesai (TRANSFERRED)</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Siap Cair / Antrean Transfer Sekunder</div>
    <div class="stat-value"><?= formatRupiah($totalReadyTransfer) ?></div>
    <div class="stat-foot">Buyer sudah lunas, diproses bendahara Sekunder</div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Menunggu Pelunasan Buyer</div>
    <div class="stat-value"><?= formatRupiah($totalWaitingBuyer) ?></div>
    <div class="stat-foot">BAST sudah terbit, menunggu jatuh tempo invoice</div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Buku Besar Hak Bersih Koperasi Primer (Split-Ledger)</h2>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Kode Ledger &amp; BAST</th>
          <th>Lot &amp; Komoditas</th>
          <th>Volume Lolos QC</th>
          <th>Nominal Bersih Primer</th>
          <th>Status Invoice Buyer</th>
          <th>Status Pencairan</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($ledgers)): ?>
          <tr>
            <td colspan="6" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada pembukuan hak bersih (terbit otomatis setelah BAST akhir disahkan).
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($ledgers as $lg): ?>
            <tr>
              <td>
                <strong><?= e($lg['ledger_code']) ?></strong><br>
                <small style="color: var(--text-muted);">BAST: <?= e($lg['bast_doc_number'] ?? '-') ?></small>
              </td>
              <td>
                <strong><?= e($lg['allocation_lot_code'] ?? '-') ?></strong><br>
                <small style="color: var(--text-secondary);"><?= e($lg['product_name'] ?? '-') ?></small>
              </td>
              <td>
                <?php if ($lg['accepted_net_qty'] !== null): ?>
                  <strong><?= number_format((float) $lg['accepted_net_qty'], 2, ',', '.') ?> <?= e($lg['unit'] ?? '') ?></strong>
                <?php else: ?>
                  &mdash;
                <?php endif; ?>
              </td>
              <td><strong style="color: var(--brand-primary);"><?= formatRupiah($lg['net_amount']) ?></strong></td>
              <td>
                <span class="badge <?= $lg['invoice_payment_status'] === 'PAID_VERIFIED' ? 'badge-success' : 'badge-warning' ?>">
                  <?= e($lg['invoice_payment_status']) ?>
                </span>
              </td>
              <td>
                <?php if ($lg['disbursement_status'] === 'TRANSFERRED'): ?>
                  <span class="badge badge-success">TRANSFERRED</span><br>
                  <small style="color: var(--text-muted);">Ref: <?= e($lg['transfer_ref'] ?? '-') ?></small>
                <?php elseif ($lg['disbursement_status'] === 'PENDING_BANK_DATA'): ?>
                  <span class="badge badge-danger">REKENING BELUM LENGKAP</span>
                <?php else: ?>
                  <span class="badge badge-info">PENDING_TRANSFER</span>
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
    <h2 class="card-title">Rincian Penimbangan QC &amp; Berita Acara Serah Terima (BAST)</h2>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>No. BAST &amp; Tahap</th>
          <th>Lot &amp; Komoditas</th>
          <th>Kirim</th>
          <th>Lolos Bersih</th>
          <th>Reject / Susut Alami</th>
          <th>Bukti Foto</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($qcRecords)): ?>
          <tr>
            <td colspan="6" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada catatan pemeriksaan QC untuk pengiriman Anda.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($qcRecords as $q): ?>
            <tr>
              <td>
                <strong><?= e($q['bast_doc_number']) ?></strong><br>
                <span class="badge badge-neutral"><?= e($q['stage']) ?></span>
              </td>
              <td>
                <strong><?= e($q['allocation_lot_code']) ?></strong><br>
                <small><?= e($q['product_name']) ?> (Grade <?= e($q['selected_grade']) ?>)</small>
              </td>
              <td><?= number_format((float) $q['sent_qty'], 2, ',', '.') ?> <?= e($q['unit']) ?></td>
              <td><strong style="color: var(--brand-primary);"><?= number_format((float) $q['accepted_net_qty'], 2, ',', '.') ?> <?= e($q['unit']) ?></strong></td>
              <td>
                Reject: <?= number_format((float) $q['rejected_qty'], 2, ',', '.') ?> &bull;
                Susut: <?= number_format((float) $q['natural_shrinkage_qty'], 2, ',', '.') ?>
              </td>
              <td>
                <?php if (!empty($q['proof_photo']) && $q['proof_photo'] !== '-'): ?>
                  <a href="<?= e(BASE_URL . '/' . $q['proof_photo']) ?>" target="_blank" rel="noopener">Lihat Foto</a>
                <?php else: ?>
                  <span style="color: var(--text-muted);">&mdash;</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>