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

// Ringkasan KPI Keuangan Invoice & Split-Ledger
$unpaidInvCount = 0;
$unpaidInvTotal = 0.0;
$paidInvCount = 0;
$paidInvTotal = 0.0;

foreach ($invoices as $invStat) {
    $amt = (float) $invStat['gross_amount'];
    if ($invStat['payment_status'] === 'PAID_VERIFIED') {
        $paidInvCount++;
        $paidInvTotal += $amt;
    } else {
        $unpaidInvCount++;
        $unpaidInvTotal += $amt;
    }
}

$pendingDisburseCount = 0;
$pendingDisburseTotal = 0.0;
$transferredPrimerCount = 0;
$transferredPrimerTotal = 0.0;

foreach ($ledgers as $lgStat) {
    if ($lgStat['recipient_type'] === 'PRIMER_NET') {
        $netAmt = (float) $lgStat['net_amount'];
        if ($lgStat['disbursement_status'] === 'TRANSFERRED') {
            $transferredPrimerCount++;
            $transferredPrimerTotal += $netAmt;
        } else {
            $pendingDisburseCount++;
            $pendingDisburseTotal += $netAmt;
        }
    }
}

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
  .fin-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .fin-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .fin-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .fin-kpi-card.accent::after {
    background: var(--kp-lime);
  }

  .fin-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .fin-kpi-val {
    font-size: 1.24rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .fin-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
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

  .fin-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
  }

  .fin-search-input,
  .fin-status-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .fin-search-input {
    min-width: 245px;
  }

  .fin-search-input:focus,
  .fin-status-select:focus {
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

  .doc-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.2rem 0.62rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.72rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
    margin-bottom: 0.28rem;
  }

  .col-nowrap {
    white-space: nowrap;
  }

  .col-entity {
    min-width: 205px;
  }

  .col-bank {
    min-width: 225px;
  }

  .bank-pill {
    font-size: 0.81rem;
    color: var(--kp-text-sub);
    line-height: 1.5;
  }

  .proof-link-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.2rem 0.6rem;
    border-radius: 8px;
    background: #eef5f0;
    border: 1px solid #c9ddcf;
    color: var(--kp-forest-800);
    font-size: 0.75rem;
    font-weight: 700;
    text-decoration: none;
    white-space: nowrap;
  }

  .proof-link-pill:hover {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
  }

  /* Box Info Modal */
  .modal-summary-box {
    background: #f2f8f4;
    border: 1px solid #cde2d3;
    border-radius: 12px;
    padding: 0.85rem 1rem;
    margin-bottom: 1rem;
    font-size: 0.83rem;
    line-height: 1.55;
    color: var(--kp-forest-900);
  }

  /* Pagination Bar (1, 2, 3, dst.) */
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
    font-weight: 500;
  }

  .kp-pagination-info strong {
    color: var(--kp-forest-900);
  }

  .kp-pagination-controls {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    flex-wrap: wrap;
  }

  .kp-page-btn {
    min-width: 33px;
    height: 33px;
    padding: 0 0.65rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.79rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.16s ease;
  }

  .kp-page-btn:hover:not(:disabled) {
    border-color: var(--kp-forest-800);
    background: #ecf4ee;
    color: var(--kp-forest-900);
  }

  .kp-page-btn.active {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 3px 8px rgba(15, 29, 20, 0.18);
  }

  .kp-page-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
  }

  @media (max-width: 640px) {
    .fin-toolbar-right,
    .fin-search-input,
    .fin-status-select {
      width: 100%;
    }
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e((string) $flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e((string) $flashError) ?></div>
<?php endif; ?>

<div class="fin-kpi-grid">
  <div class="fin-kpi-card">
    <div class="fin-kpi-label">Tagihan Buyer Belum Lunas</div>
    <div class="fin-kpi-val"><?= formatRupiah($unpaidInvTotal) ?></div>
    <div class="fin-kpi-sub"><?= number_format($unpaidInvCount, 0, ',', '.') ?> invoice menunggu pelunasan</div>
  </div>
  <div class="fin-kpi-card accent">
    <div class="fin-kpi-label">Tagihan Terverifikasi Lunas</div>
    <div class="fin-kpi-val"><?= formatRupiah($paidInvTotal) ?></div>
    <div class="fin-kpi-sub"><?= number_format($paidInvCount, 0, ',', '.') ?> invoice masuk escrow Sekunder</div>
  </div>
  <div class="fin-kpi-card">
    <div class="fin-kpi-label">Hak Primer Belum Cair</div>
    <div class="fin-kpi-val"><?= formatRupiah($pendingDisburseTotal) ?></div>
    <div class="fin-kpi-sub"><?= number_format($pendingDisburseCount, 0, ',', '.') ?> jurnal PRIMER_NET aktif</div>
  </div>
  <div class="fin-kpi-card accent">
    <div class="fin-kpi-label">Total Dana Cair ke Primer</div>
    <div class="fin-kpi-val"><?= formatRupiah($transferredPrimerTotal) ?></div>
    <div class="fin-kpi-sub"><?= number_format($transferredPrimerCount, 0, ',', '.') ?> transfer berhasil dicatat</div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">1. Verifikasi Pembayaran Tagihan (Invoice) dari Buyer</h2>
      <p class="card-subtitle">Cek bukti transfer masuk, sahkan pelunasan DP maupun BAST akhir, dan buka kunci pencairan Primer</p>
    </div>
    <div class="fin-toolbar-right">
      <input type="text" id="invSearchInput" class="fin-search-input" placeholder="Cari No. Invoice, kontrak, tiket, atau Buyer...">
      <select id="invStatusFilter" class="fin-status-select">
        <option value="">Semua Status Bayar</option>
        <option value="UNPAID">UNPAID</option>
        <option value="PARTIAL">PARTIAL</option>
        <option value="OVERDUE">OVERDUE</option>
        <option value="PAID_VERIFIED">PAID_VERIFIED</option>
      </select>
      <span class="badge badge-neutral">Total: <?= count($invoices) ?> Invoice</span>
    </div>
  </div>
  <div class="table-wrap">
    <table id="invoicesTable">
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
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada invoice yang diterbitkan.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($invoices as $inv): ?>
            <?php
              $invSearch = strtolower(
                  ($inv['invoice_number'] ?? '') . ' ' .
                  ($inv['invoice_type'] ?? '') . ' ' .
                  ($inv['buyer_name'] ?? '') . ' ' .
                  ($inv['contract_number'] ?? '') . ' ' .
                  ($inv['ticket_code'] ?? '')
              );
              $invPayload = json_encode([
                  'id'             => (int) $inv['id'],
                  'invoice_number' => (string) ($inv['invoice_number'] ?? ''),
                  'invoice_type'   => (string) ($inv['invoice_type'] ?? ''),
                  'buyer_name'     => (string) ($inv['buyer_name'] ?? ''),
                  'amount'         => formatRupiah($inv['gross_amount']),
              ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            ?>
            <tr data-search="<?= e($invSearch) ?>" data-status="<?= e((string) ($inv['payment_status'] ?? '')) ?>">
              <td class="col-nowrap">
                <span class="doc-code-pill"><?= e((string) ($inv['invoice_number'] ?? '-')) ?></span><br>
                <span class="badge badge-neutral"><?= e((string) ($inv['invoice_type'] ?? '-')) ?></span>
              </td>
              <td class="col-entity">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($inv['buyer_name'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-muted);">
                  Kontrak: <strong><?= e((string) ($inv['contract_number'] ?? '-')) ?></strong>
                  <?= !empty($inv['ticket_code']) ? ' &bull; Tiket: ' . e((string) $inv['ticket_code']) : '' ?>
                </small>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-900); font-size: 0.9rem;"><?= formatRupiah($inv['gross_amount']) ?></strong>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-text-sub);"><?= e((string) ($inv['due_date'] ?? '-')) ?></strong>
              </td>
              <td class="col-nowrap">
                <?php if (!empty($inv['payment_proof'])): ?>
                  <a href="<?= e(BASE_URL . '/' . ltrim((string) $inv['payment_proof'], '/')) ?>" target="_blank" rel="noopener" class="proof-link-pill">
                    Lihat Bukti Transfer
                  </a>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted); font-size: 0.8rem;">Belum diunggah</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <?php if ($inv['payment_status'] === 'PAID_VERIFIED'): ?>
                  <span class="badge badge-success">PAID_VERIFIED</span>
                <?php elseif ($inv['payment_status'] === 'PARTIAL'): ?>
                  <span class="badge badge-warning">PARTIAL</span>
                <?php else: ?>
                  <span class="badge badge-danger"><?= e((string) ($inv['payment_status'] ?? '-')) ?></span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <?php if ($inv['payment_status'] !== 'PAID_VERIFIED'): ?>
                  <button
                    type="button"
                    class="btn btn-primary btn-sm"
                    onclick='openVerifyInvModal(<?= $invPayload ?>)'>
                    Konfirmasi Lunas
                  </button>
                <?php else: ?>
                  <small style="color: var(--kp-text-muted);">Terverifikasi <?= e((string) ($inv['verified_at'] ?? '-')) ?></small>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="invNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada dokumen invoice yang sesuai dengan pencarian atau filter status Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="invPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="invPaginationInfo" class="kp-pagination-info"></div>
      <div id="invPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">2. Buku Besar Split-Ledger &amp; Pencairan Dana ke Koperasi Primer</h2>
      <p class="card-subtitle">Distribusi otomatis hak bersih Primer, fee operator Sekunder, dan dana cadangan risiko setelah BAST terbit</p>
    </div>
    <div class="fin-toolbar-right">
      <input type="text" id="ldgSearchInput" class="fin-search-input" placeholder="Cari kode ledger, Primer, No. Invoice, atau lot...">
      <select id="ldgStatusFilter" class="fin-status-select">
        <option value="">Semua Status Pencairan</option>
        <option value="PENDING_TRANSFER">PENDING_TRANSFER</option>
        <option value="WAIT_BUYER">TUNGGU BAYAR BUYER</option>
        <option value="PENDING_BANK_DATA">PENDING_BANK_DATA</option>
        <option value="TRANSFERRED">TRANSFERRED</option>
      </select>
      <span class="badge badge-neutral">Total: <?= count($ledgers) ?> Jurnal</span>
    </div>
  </div>
  <div class="table-wrap">
    <table id="ledgersTable">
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
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada pembukuan Split-Ledger (terbentuk otomatis setelah BUYER_FINAL_BAST diterbitkan).
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($ledgers as $lg): ?>
            <?php
              $isInvoicePaid = ($lg['invoice_payment_status'] === 'PAID_VERIFIED');
              $hasBankAccount = !empty($lg['bank_account_number']);

              $filterState = 'TRANSFERRED';
              if ($lg['disbursement_status'] !== 'TRANSFERRED') {
                  if (!$isInvoicePaid) {
                      $filterState = 'WAIT_BUYER';
                  } elseif (!$hasBankAccount) {
                      $filterState = 'PENDING_BANK_DATA';
                  } else {
                      $filterState = 'PENDING_TRANSFER';
                  }
              }

              $ldgSearch = strtolower(
                  ($lg['ledger_code'] ?? '') . ' ' .
                  ($lg['recipient_type'] ?? '') . ' ' .
                  ($lg['primer_name'] ?? '') . ' ' .
                  ($lg['coop_code'] ?? '') . ' ' .
                  ($lg['invoice_number'] ?? '') . ' ' .
                  ($lg['allocation_lot_code'] ?? '') . ' ' .
                  ($lg['bank_account_number'] ?? '')
              );

              $bankSummary = trim(
                  ($lg['bank_name'] ?? '-') . ' - ' .
                  ($lg['bank_account_number'] ?? '-') .
                  ' (a.n. ' . ($lg['bank_account_holder'] ?? '-') . ')'
              );

              $disbursePayload = json_encode([
                  'id'          => (int) $lg['id'],
                  'ledger_code' => (string) ($lg['ledger_code'] ?? '-'),
                  'primer_name' => (string) ($lg['primer_name'] ?? '-'),
                  'bank_info'   => $bankSummary,
                  'amount'      => formatRupiah($lg['net_amount']),
              ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            ?>
            <tr data-search="<?= e($ldgSearch) ?>" data-status="<?= e($filterState) ?>">
              <td class="col-nowrap">
                <span class="doc-code-pill"><?= e((string) ($lg['ledger_code'] ?? '-')) ?></span><br>
                <span class="badge <?= $lg['recipient_type'] === 'PRIMER_NET' ? 'badge-info' : 'badge-neutral' ?>">
                  <?= e((string) ($lg['recipient_type'] ?? '-')) ?>
                </span>
              </td>
              <td class="col-entity">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($lg['primer_name'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-muted);"><?= e((string) ($lg['coop_code'] ?? '-')) ?></small>
              </td>
              <td class="col-bank bank-pill">
                <?php if ($hasBankAccount): ?>
                  <strong style="color: var(--kp-forest-900);"><?= e((string) ($lg['bank_name'] ?? '-')) ?></strong> &mdash;
                  <strong><?= e((string) $lg['bank_account_number']) ?></strong><br>
                  <small style="color: var(--kp-text-muted);">a.n. <?= e((string) ($lg['bank_account_holder'] ?? '-')) ?></small>
                <?php else: ?>
                  <span style="color: var(--warning-text); font-weight: 700;">Rekening belum diisi</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap bank-pill">
                Inv: <strong style="color: var(--kp-forest-900);"><?= e((string) ($lg['invoice_number'] ?? '-')) ?></strong>
                <small>(<?= e((string) ($lg['invoice_payment_status'] ?? '-')) ?>)</small><br>
                Lot: <strong><?= e((string) ($lg['allocation_lot_code'] ?? '-')) ?></strong>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-800); font-size: 0.9rem;"><?= formatRupiah($lg['net_amount']) ?></strong>
              </td>
              <td class="col-nowrap">
                <?php if ($lg['disbursement_status'] === 'TRANSFERRED'): ?>
                  <span class="badge badge-success">TRANSFERRED</span><br>
                  <small style="color: var(--kp-text-muted);">Ref: <?= e((string) ($lg['transfer_ref'] ?? '-')) ?></small>
                <?php elseif (!$isInvoicePaid): ?>
                  <span class="badge badge-warning">TUNGGU BAYAR BUYER</span>
                <?php elseif (!$hasBankAccount): ?>
                  <span class="badge badge-warning">PENDING_BANK_DATA</span>
                <?php else: ?>
                  <span class="badge badge-info">PENDING_TRANSFER</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <?php if ($lg['recipient_type'] === 'PRIMER_NET' && $lg['disbursement_status'] !== 'TRANSFERRED'): ?>
                  <?php if (!$isInvoicePaid): ?>
                    <small style="color: var(--kp-text-muted);">Lunasi Invoice Buyer dahulu</small>
                  <?php elseif (!$hasBankAccount): ?>
                    <a href="<?= e(BASE_URL . '/sekunder/primers.php') ?>" class="btn btn-secondary btn-sm">Isi Rekening</a>
                  <?php else: ?>
                    <button
                      type="button"
                      class="btn btn-primary btn-sm"
                      onclick='openDisburseModal(<?= $disbursePayload ?>)'>
                      Catat Transfer Cair
                    </button>
                  <?php endif; ?>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted); font-size: 0.8rem;">&mdash;</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="ldgNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada entri Split-Ledger yang sesuai dengan pencarian atau filter status Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="ldgPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="ldgPaginationInfo" class="kp-pagination-info"></div>
      <div id="ldgPaginationControls" class="kp-pagination-controls"></div>
    </div>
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

      <div class="modal-summary-box" id="verifyInvSummary"></div>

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

      <div class="modal-summary-box" id="disburseSummary"></div>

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
  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function openVerifyInvModal(data) {
    document.getElementById('verifyInvTitle').textContent = 'Konfirmasi Lunas: ' + (data.invoice_number || '');
    document.getElementById('ver_inv_id').value = data.id || '';

    const sumBox = document.getElementById('verifyInvSummary');
    if (sumBox) {
      sumBox.style.display = 'block';
      sumBox.innerHTML =
        'Perusahaan Buyer: <strong>' + escapeHtml(data.buyer_name) + '</strong><br>' +
        'Jenis Tagihan: <strong>' + escapeHtml(data.invoice_type) + '</strong><br>' +
        'Nominal Diterima Escrow: <strong>' + escapeHtml(data.amount) + '</strong>';
    }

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
    document.getElementById('disburseTitle').textContent = 'Transfer ' + (data.amount || '') + ' ke ' + (data.primer_name || '');
    document.getElementById('disb_ledger_id').value = data.id || '';

    const sumBox = document.getElementById('disburseSummary');
    if (sumBox) {
      sumBox.innerHTML =
        'Kode Jurnal: <strong>' + escapeHtml(data.ledger_code || '-') + '</strong><br>' +
        'Penerima Dana: <strong>' + escapeHtml(data.primer_name || '-') + '</strong><br>' +
        'Rekening Tujuan: <strong>' + escapeHtml(data.bank_info || '-') + '</strong><br>' +
        'Nominal Transfer Bersih: <strong>' + escapeHtml(data.amount || '-') + '</strong>';
    }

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

  function initFinanceTable(config) {
    const table = document.getElementById(config.tableId);
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById(config.noMatchRowId);
    const searchInput = document.getElementById(config.searchInputId);
    const statusFilter = document.getElementById(config.statusFilterId);
    const bar = document.getElementById(config.barId);
    const info = document.getElementById(config.infoId);
    const controls = document.getElementById(config.controlsId);

    if (allRows.length === 0) return;

    const PER_PAGE = config.perPage || 5;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyFilters() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const st = statusFilter ? statusFilter.value : '';

      filteredRows = allRows.filter(function (row) {
        const matchText = q === '' || (row.getAttribute('data-search') || '').includes(q);
        const matchStatus = st === '' || (row.getAttribute('data-status') || '') === st;
        return matchText && matchStatus;
      });
      renderPage(1);
    }

    function renderPage(page) {
      const total = filteredRows.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      allRows.forEach(function (row) {
        row.style.display = 'none';
      });

      if (total === 0) {
        if (noMatchRow) noMatchRow.style.display = '';
        if (bar) bar.style.display = 'none';
        return;
      }

      if (noMatchRow) noMatchRow.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredRows.slice(start, end).forEach(function (row) {
        row.style.display = '';
      });

      if (total <= PER_PAGE) {
        if (bar) bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> ' + config.entityLabel + ' (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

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
        numBtn.addEventListener('click', function () {
          renderPage(i);
        });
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

    if (searchInput) searchInput.addEventListener('input', applyFilters);
    if (statusFilter) statusFilter.addEventListener('change', applyFilters);

    renderPage(1);
  }

  document.addEventListener('DOMContentLoaded', function () {
    initFinanceTable({
      tableId: 'invoicesTable',
      noMatchRowId: 'invNoMatchRow',
      searchInputId: 'invSearchInput',
      statusFilterId: 'invStatusFilter',
      barId: 'invPaginationBar',
      infoId: 'invPaginationInfo',
      controlsId: 'invPaginationControls',
      perPage: 5,
      entityLabel: 'dokumen invoice'
    });

    initFinanceTable({
      tableId: 'ledgersTable',
      noMatchRowId: 'ldgNoMatchRow',
      searchInputId: 'ldgSearchInput',
      statusFilterId: 'ldgStatusFilter',
      barId: 'ldgPaginationBar',
      infoId: 'ldgPaginationInfo',
      controlsId: 'ldgPaginationControls',
      perPage: 5,
      entityLabel: 'entri ledger'
    });
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>