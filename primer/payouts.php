<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Hasil QC BAST & Pencairan Dana';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
if ($primerId <= 0) {
    throw new RuntimeException('Akun pengguna tidak terhubung dengan Koperasi Primer.');
}

// Ambil informasi rekening kliring Koperasi Primer
$coopStmt = $db->prepare("
    SELECT name, coop_code, bank_name, bank_account_number, bank_account_holder
    FROM cooperatives
    WHERE id = :pid AND type = 'PRIMER'
    LIMIT 1
");
$coopStmt->execute([':pid' => $primerId]);
$coopInfo = $coopStmt->fetch() ?: [];
$hasBank = !empty($coopInfo['bank_account_number']);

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
$pendingBankCount = 0;

foreach ($ledgers as $lg) {
    $amt = (float) ($lg['net_amount'] ?? 0);
    $dStatus = (string) ($lg['disbursement_status'] ?? '');
    $invStatus = (string) ($lg['invoice_payment_status'] ?? '');

    if ($dStatus === 'PENDING_BANK_DATA') {
        $pendingBankCount++;
    }

    if ($dStatus === 'TRANSFERRED') {
        $totalDisbursed += $amt;
    } elseif ($invStatus === 'PAID_VERIFIED') {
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

  /* Tombol & Badge Anti-Potong */
  .btn-primary {
    background: var(--kp-forest-800);
    border-color: var(--kp-forest-800);
    color: #ffffff;
    font-weight: 700;
    border-radius: 10px;
    white-space: nowrap;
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
    white-space: nowrap;
  }

  .btn-secondary:hover:not(:disabled) {
    background: #ecf4ee;
    border-color: var(--kp-forest-800);
  }

  .badge {
    white-space: nowrap;
    flex-shrink: 0;
  }

  /* KPI Strip */
  .pay-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .pay-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .pay-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .pay-kpi-card.is-lime::after {
    background: var(--kp-lime);
  }

  .pay-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .pay-kpi-val {
    font-size: 1.26rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .pay-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
  }

  /* Bank Banner & Alur Pencairan */
  .bank-status-strip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.9rem 1.15rem;
    border-radius: 14px;
    margin-bottom: 1.25rem;
    background: #f1f7f3;
    border: 1px solid #cde0d3;
    border-left: 4px solid var(--kp-forest-800);
    font-size: 0.83rem;
    color: var(--kp-text-sub);
    line-height: 1.5;
  }

  .bank-status-strip.is-warn {
    background: #fffbeb;
    border-color: #f0d7a8;
    border-left-color: #d97706;
    color: #78350f;
  }

  .pay-steps-row {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.85rem;
    margin-bottom: 1.3rem;
  }

  .pay-step-box {
    display: flex;
    align-items: flex-start;
    gap: 0.7rem;
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 0.95rem 1.05rem;
    box-shadow: 0 3px 10px rgba(15, 29, 20, 0.03);
  }

  .pay-step-num {
    width: 28px;
    height: 28px;
    border-radius: 8px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.76rem;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }

  .pay-step-title {
    font-size: 0.84rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    margin-bottom: 0.18rem;
  }

  .pay-step-desc {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    line-height: 1.45;
  }

  /* Card & Toolbar */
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

  .card-subtitle {
    font-size: 0.8rem;
    color: var(--kp-text-muted);
    margin-top: 0.18rem;
  }

  .pay-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.55rem;
    flex-wrap: wrap;
  }

  .pay-search-input,
  .pay-filter-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .pay-search-input {
    min-width: 230px;
  }

  .pay-search-input:focus,
  .pay-filter-select:focus {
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
    vertical-align: top;
    line-height: 1.48;
  }

  .doc-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.16rem 0.58rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.7rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
    margin-bottom: 0.25rem;
  }

  .col-nowrap {
    white-space: nowrap;
  }

  .col-doc {
    min-width: 205px;
  }

  .col-item {
    min-width: 185px;
  }

  .col-qc-breakdown {
    min-width: 205px;
  }

  .qc-ratio-bar {
    display: flex;
    height: 6px;
    width: 100%;
    border-radius: 999px;
    background: #e4ece7;
    overflow: hidden;
    margin: 0.35rem 0 0.25rem;
  }

  .qc-seg-ok     { background: #162b1e; }
  .qc-seg-shrink { background: #f59e0b; }
  .qc-seg-reject { background: #dc2626; }

  .proof-link {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    font-size: 0.78rem;
    font-weight: 700;
    color: var(--kp-forest-800);
    text-decoration: underline;
  }

  /* Pagination Bar */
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
  }

  .kp-pagination-controls {
    display: flex;
    align-items: center;
    gap: 0.35rem;
  }

  .kp-page-btn {
    min-width: 32px;
    height: 32px;
    padding: 0 0.62rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.78rem;
    font-weight: 700;
    cursor: pointer;
  }

  .kp-page-btn.active {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
  }

  .kp-page-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
  }

  @media (max-width: 900px) {
    .pay-steps-row {
      grid-template-columns: 1fr;
    }
  }

  @media (max-width: 640px) {
    .pay-toolbar-right,
    .pay-search-input,
    .pay-filter-select {
      width: 100%;
    }
  }
</style>

<!-- 1. KPI Strip Pencairan Dana & QC -->
<div class="pay-kpi-grid">
  <div class="pay-kpi-card is-lime">
    <div class="pay-kpi-label">Sudah Ditransfer ke Primer</div>
    <div class="pay-kpi-val"><?= formatRupiah($totalDisbursed) ?></div>
    <div class="pay-kpi-sub">Status pencairan selesai (<code>TRANSFERRED</code>)</div>
  </div>

  <div class="pay-kpi-card">
    <div class="pay-kpi-label">Siap Cair / Antrean Transfer</div>
    <div class="pay-kpi-val"><?= formatRupiah($totalReadyTransfer) ?></div>
    <div class="pay-kpi-sub">
      <?= $pendingBankCount > 0
          ? '<strong style="color:#b45309;">' . $pendingBankCount . ' ledger</strong> tertahan data rekening'
          : 'Buyer lunas, diproses bendahara Sekunder' ?>
    </div>
  </div>

  <div class="pay-kpi-card is-lime">
    <div class="pay-kpi-label">Menunggu Pelunasan Buyer</div>
    <div class="pay-kpi-val"><?= formatRupiah($totalWaitingBuyer) ?></div>
    <div class="pay-kpi-sub">BAST terbit, menunggu jatuh tempo invoice</div>
  </div>

  <div class="pay-kpi-card">
    <div class="pay-kpi-label">Total Dokumen QC / BAST</div>
    <div class="pay-kpi-val"><?= count($qcRecords) ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Berita Acara</small></div>
    <div class="pay-kpi-sub">Hasil verifikasi timbang bersih lapangan</div>
  </div>
</div>

<!-- 2. Status Rekening Kliring -->
<?php if (!$hasBank): ?>
  <div class="bank-status-strip is-warn">
    <div>
      <strong>Rekening Kliring Koperasi Belum Terdaftar:</strong> Sistem otomatis menahan pencairan (<code>PENDING_BANK_DATA</code>) hingga nomor rekening resmi atas nama badan hukum koperasi didaftarkan melalui Admin Koperasi Sekunder.
    </div>
    <a href="<?= e(BASE_URL . '/primer/capabilities.php') ?>" class="btn btn-secondary btn-sm">Cek Profil Koperasi &rarr;</a>
  </div>
<?php else: ?>
  <div class="bank-status-strip">
    <div>
      <strong>Rekening Tujuan Kliring Aktif:</strong>
      <?= e((string) ($coopInfo['bank_name'] ?? '-')) ?> &mdash;
      <strong><?= e((string) ($coopInfo['bank_account_number'] ?? '-')) ?></strong>
      (a.n. <?= e((string) ($coopInfo['bank_account_holder'] ?? '-')) ?>)
    </div>
    <span class="badge badge-success">Siap Menerima Transfer</span>
  </div>
<?php endif; ?>

<!-- 3. Panduan 3 Tahap Settlement BAST -->
<div class="pay-steps-row">
  <div class="pay-step-box">
    <span class="pay-step-num">1</span>
    <div>
      <div class="pay-step-title">Penimbangan QC &amp; BAST Akhir</div>
      <div class="pay-step-desc">Setelah barang tiba, petugas QC &amp; Buyer mengesahkan berat bersih lolos mutu (<code>BUYER_FINAL_BAST</code>).</div>
    </div>
  </div>
  <div class="pay-step-box">
    <span class="pay-step-num">2</span>
    <div>
      <div class="pay-step-title">Split-Ledger Otomatis</div>
      <div class="pay-step-desc">Sistem otomatis menerbitkan hak bersih Koperasi Primer (<code>PRIMER_NET</code>) sesuai volume lolos QC.</div>
    </div>
  </div>
  <div class="pay-step-box">
    <span class="pay-step-num">3</span>
    <div>
      <div class="pay-step-title">Pelunasan &amp; Transfer Dana</div>
      <div class="pay-step-desc">Begitu Buyer melunasi invoice, Bendahara Sekunder mentransfer dana langsung ke rekening resmi koperasi Anda.</div>
    </div>
  </div>
</div>

<!-- 4. Tabel Buku Besar Hak Bersih (Split-Ledger) -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">1. Buku Besar Hak Bersih Koperasi Primer (Split-Ledger)</h2>
      <p class="card-subtitle">Rincian tagihan BAST yang sudah disahkan dan status pencairan dana ke rekening koperasi</p>
    </div>
    <div class="pay-toolbar-right">
      <input type="text" id="ledgerSearchInput" class="pay-search-input" placeholder="Cari kode ledger, BAST, lot, komoditas...">
      <select id="ledgerStatusFilter" class="pay-filter-select">
        <option value="">Semua Status Pencairan</option>
        <option value="TRANSFERRED">TRANSFERRED</option>
        <option value="PENDING_TRANSFER">PENDING_TRANSFER</option>
        <option value="PENDING_BANK_DATA">PENDING_BANK_DATA</option>
      </select>
    </div>
  </div>

  <div class="table-wrap">
    <table id="ledgersTable">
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
          <tr data-empty-row="true">
            <td colspan="6" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada pembukuan hak bersih (terbit otomatis setelah BAST akhir disahkan pada pengiriman Anda).
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($ledgers as $lg): ?>
            <?php
              $dSt = (string) ($lg['disbursement_status'] ?? 'PENDING_TRANSFER');
              $invSt = (string) ($lg['invoice_payment_status'] ?? '');
              $searchBlob = strtolower(
                  ($lg['ledger_code'] ?? '') . ' ' .
                  ($lg['bast_doc_number'] ?? '') . ' ' .
                  ($lg['invoice_number'] ?? '') . ' ' .
                  ($lg['allocation_lot_code'] ?? '') . ' ' .
                  ($lg['product_name'] ?? '') . ' ' .
                  ($lg['transfer_ref'] ?? '')
              );
            ?>
            <tr
              data-search="<?= e($searchBlob) ?>"
              data-status="<?= e($dSt) ?>">
              <td class="col-doc">
                <span class="doc-pill"><?= e((string) ($lg['ledger_code'] ?? '-')) ?></span><br>
                <small style="color: var(--kp-text-sub);">BAST: <strong><?= e((string) ($lg['bast_doc_number'] ?? '-')) ?></strong></small><br>
                <small style="color: var(--kp-text-muted);">Inv: <?= e((string) ($lg['invoice_number'] ?? '-')) ?></small>
              </td>
              <td class="col-item">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($lg['allocation_lot_code'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-sub);"><?= e((string) ($lg['product_name'] ?? '-')) ?></small>
              </td>
              <td class="col-nowrap">
                <?php if ($lg['accepted_net_qty'] !== null): ?>
                  <strong style="color: var(--kp-forest-900);"><?= number_format((float) $lg['accepted_net_qty'], 2, ',', '.') ?> <?= e((string) ($lg['unit'] ?? '')) ?></strong>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted);">&mdash;</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-800); font-size: 0.92rem;"><?= formatRupiah($lg['net_amount']) ?></strong>
              </td>
              <td class="col-nowrap">
                <span class="badge <?= $invSt === 'PAID_VERIFIED' ? 'badge-success' : 'badge-warning' ?>">
                  <?= e($invSt !== '' ? $invSt : '-') ?>
                </span>
              </td>
              <td class="col-nowrap">
                <?php if ($dSt === 'TRANSFERRED'): ?>
                  <span class="badge badge-success">TRANSFERRED</span><br>
                  <small style="color: var(--kp-text-muted);">Ref: <?= e((string) ($lg['transfer_ref'] ?? '-')) ?></small>
                <?php elseif ($dSt === 'PENDING_BANK_DATA'): ?>
                  <span class="badge badge-danger">REKENING BELUM LENGKAP</span>
                <?php else: ?>
                  <span class="badge badge-info">PENDING_TRANSFER</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="ledgerNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="6" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada data ledger pencairan yang sesuai dengan kata kunci atau filter status Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="ledgerPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="ledgerPaginationInfo" class="kp-pagination-info"></div>
      <div id="ledgerPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- 5. Tabel Rincian Penimbangan QC & Berita Acara Serah Terima (BAST) -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">2. Rincian Penimbangan QC &amp; Berita Acara Serah Terima (BAST)</h2>
      <p class="card-subtitle">Transparansi hasil timbang bersih, sortasi reject, dan susut alami di Hub Konsolidasi maupun lokasi Buyer</p>
    </div>
    <div class="pay-toolbar-right">
      <input type="text" id="qcSearchInput" class="pay-search-input" placeholder="Cari nomor BAST, lot, atau komoditas...">
      <select id="qcStageFilter" class="pay-filter-select">
        <option value="">Semua Tahap QC</option>
        <option value="HUB_INBOUND">HUB_INBOUND</option>
        <option value="BUYER_FINAL_BAST">BUYER_FINAL_BAST</option>
      </select>
    </div>
  </div>

  <div class="table-wrap">
    <table id="qcRecordsTable">
      <thead>
        <tr>
          <th>No. BAST &amp; Tahap</th>
          <th>Lot &amp; Komoditas</th>
          <th>Volume Kirim</th>
          <th>Lolos Bersih</th>
          <th>Rincian Sortasi (Reject / Susut)</th>
          <th>Bukti Foto</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($qcRecords)): ?>
          <tr data-empty-row="true">
            <td colspan="6" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada catatan pemeriksaan QC untuk pengiriman Anda.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($qcRecords as $q): ?>
            <?php
              $sent = max(0.01, (float) ($q['sent_qty'] ?? 0));
              $okQty = (float) ($q['accepted_net_qty'] ?? 0);
              $rejQty = (float) ($q['rejected_qty'] ?? 0);
              $shrQty = (float) ($q['natural_shrinkage_qty'] ?? 0);

              $pctOk  = min(100, round(($okQty / $sent) * 100, 1));
              $pctShr = min(100 - $pctOk, round(($shrQty / $sent) * 100, 1));
              $pctRej = max(0, round(100 - $pctOk - $pctShr, 1));

              $stage = (string) ($q['stage'] ?? '');
              $searchBlob = strtolower(
                  ($q['bast_doc_number'] ?? '') . ' ' .
                  ($q['allocation_lot_code'] ?? '') . ' ' .
                  ($q['product_name'] ?? '') . ' ' .
                  ($q['selected_grade'] ?? '')
              );
            ?>
            <tr
              data-search="<?= e($searchBlob) ?>"
              data-stage="<?= e($stage) ?>">
              <td class="col-doc">
                <span class="doc-pill"><?= e((string) ($q['bast_doc_number'] ?? '-')) ?></span><br>
                <span class="badge <?= $stage === 'BUYER_FINAL_BAST' ? 'badge-success' : 'badge-neutral' ?>" style="margin-top: 0.2rem;">
                  <?= e($stage) ?>
                </span>
              </td>
              <td class="col-item">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($q['allocation_lot_code'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-sub);"><?= e((string) ($q['product_name'] ?? '-')) ?> (Grade <?= e((string) ($q['selected_grade'] ?? '-')) ?>)</small>
              </td>
              <td class="col-nowrap">
                <strong><?= number_format((float) $q['sent_qty'], 2, ',', '.') ?> <?= e((string) ($q['unit'] ?? '')) ?></strong>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-800);"><?= number_format($okQty, 2, ',', '.') ?> <?= e((string) ($q['unit'] ?? '')) ?></strong><br>
                <small style="color: var(--kp-text-muted);"><?= number_format($pctOk, 1) ?>% lolos</small>
              </td>
              <td class="col-qc-breakdown">
                <div class="qc-ratio-bar" title="Lolos <?= $pctOk ?>% | Susut <?= $pctShr ?>% | Reject <?= $pctRej ?>%">
                  <div class="qc-seg-ok" style="width: <?= $pctOk ?>%;"></div>
                  <div class="qc-seg-shrink" style="width: <?= $pctShr ?>%;"></div>
                  <div class="qc-seg-reject" style="width: <?= $pctRej ?>%;"></div>
                </div>
                <small style="color: var(--kp-text-sub);">
                  Reject: <strong><?= number_format($rejQty, 2, ',', '.') ?></strong> &bull;
                  Susut: <strong><?= number_format($shrQty, 2, ',', '.') ?></strong> <?= e((string) ($q['unit'] ?? '')) ?>
                </small>
              </td>
              <td class="col-nowrap">
                <?php if (!empty($q['proof_photo']) && $q['proof_photo'] !== '-'): ?>
                  <a href="<?= e(BASE_URL . '/' . $q['proof_photo']) ?>" target="_blank" rel="noopener" class="proof-link">Lihat Foto &nearr;</a>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted);">&mdash;</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="qcNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="6" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada catatan pemeriksaan QC yang sesuai dengan pencarian atau filter Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="qcPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="qcPaginationInfo" class="kp-pagination-info"></div>
      <div id="qcPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<script>
  function initFilterablePaginatedTable(opts) {
    const table = document.getElementById(opts.tableId);
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById(opts.noMatchRowId);
    const searchInput = document.getElementById(opts.searchInputId);
    const selectFilter = document.getElementById(opts.selectFilterId);
    const bar = document.getElementById(opts.barId);
    const info = document.getElementById(opts.infoId);
    const controls = document.getElementById(opts.controlsId);

    if (allRows.length === 0) return;

    const PER_PAGE = opts.perPage || 6;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyFilter() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const selVal = selectFilter ? selectFilter.value : '';

      filteredRows = allRows.filter(function (row) {
        const matchText = q === '' || (row.getAttribute('data-search') || '').includes(q);
        const matchSel  = selVal === '' || (row.getAttribute(opts.selectAttr) || '') === selVal;
        return matchText && matchSel;
      });
      renderPage(1);
    }

    function renderPage(page) {
      const total = filteredRows.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      allRows.forEach(function (r) { r.style.display = 'none'; });

      if (total === 0) {
        if (noMatchRow) noMatchRow.style.display = '';
        if (bar) bar.style.display = 'none';
        return;
      }

      if (noMatchRow) noMatchRow.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredRows.slice(start, end).forEach(function (r) { r.style.display = ''; });

      if (total <= PER_PAGE) {
        if (bar) bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> ' + opts.itemLabel + ' (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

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
        numBtn.addEventListener('click', function () { renderPage(i); });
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

    if (searchInput) searchInput.addEventListener('input', applyFilter);
    if (selectFilter) selectFilter.addEventListener('change', applyFilter);
    renderPage(1);
  }

  document.addEventListener('DOMContentLoaded', function () {
    initFilterablePaginatedTable({
      tableId: 'ledgersTable',
      noMatchRowId: 'ledgerNoMatchRow',
      searchInputId: 'ledgerSearchInput',
      selectFilterId: 'ledgerStatusFilter',
      selectAttr: 'data-status',
      barId: 'ledgerPaginationBar',
      infoId: 'ledgerPaginationInfo',
      controlsId: 'ledgerPaginationControls',
      itemLabel: 'ledger',
      perPage: 6
    });

    initFilterablePaginatedTable({
      tableId: 'qcRecordsTable',
      noMatchRowId: 'qcNoMatchRow',
      searchInputId: 'qcSearchInput',
      selectFilterId: 'qcStageFilter',
      selectAttr: 'data-stage',
      barId: 'qcPaginationBar',
      infoId: 'qcPaginationInfo',
      controlsId: 'qcPaginationControls',
      itemLabel: 'catatan QC',
      perPage: 6
    });
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>