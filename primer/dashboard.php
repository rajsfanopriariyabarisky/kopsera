<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Command Center Koperasi Primer';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
if ($primerId <= 0) {
    throw new RuntimeException('Akun pengguna tidak terhubung dengan Koperasi Primer.');
}

// 1. Profil & Skor Reputasi Koperasi Primer
$coopStmt = $db->prepare("SELECT * FROM cooperatives WHERE id = :id AND type = 'PRIMER' LIMIT 1");
$coopStmt->execute([':id' => $primerId]);
$coop = $coopStmt->fetch();
if (!$coop) {
    throw new RuntimeException('Data Koperasi Primer tidak ditemukan.');
}

$score = (float) ($coop['reliability_score'] ?? 100);
$hasBank = !empty($coop['bank_account_number']);

// 2. Ringkasan Metrik Operasional Primer
$capStmt = $db->prepare("SELECT COUNT(*) FROM primer_product_capabilities WHERE primer_id = :pid AND is_active = 1");
$capStmt->execute([':pid' => $primerId]);
$activeCapsCount = (int) $capStmt->fetchColumn();

$batchStmt = $db->prepare("
    SELECT
        COUNT(*) AS batch_count,
        COALESCE(SUM(available_qty), 0) AS total_available,
        COALESCE(SUM(reserved_qty), 0) AS total_reserved
    FROM primer_inventory_batches
    WHERE primer_id = :pid AND status = 'AVAILABLE'
");
$batchStmt->execute([':pid' => $primerId]);
$batchSummary = $batchStmt->fetch() ?: [];

$allocCountStmt = $db->prepare("
    SELECT COUNT(*)
    FROM demand_allocations
    WHERE primer_id = :pid
      AND status IN ('LOCKED_BY_PRIMER', 'STANDBY_QUEUE', 'APPROVED_BY_SEKUNDER', 'DISPATCHED')
");
$allocCountStmt->execute([':pid' => $primerId]);
$activeAllocCount = (int) $allocCountStmt->fetchColumn();

$h2PendingStmt = $db->prepare("
    SELECT COUNT(*)
    FROM demand_allocations
    WHERE primer_id = :pid
      AND status = 'APPROVED_BY_SEKUNDER'
      AND h2_checkin_status = 'PENDING'
");
$h2PendingStmt->execute([':pid' => $primerId]);
$pendingH2Count = (int) $h2PendingStmt->fetchColumn();

$offerActiveStmt = $db->prepare("
    SELECT COUNT(*)
    FROM supply_push_offers
    WHERE primer_id = :pid
      AND status IN ('SUBMITTED', 'VERIFIED_OPEN')
");
$offerActiveStmt->execute([':pid' => $primerId]);
$activeOffersCount = (int) $offerActiveStmt->fetchColumn();

$payoutStmt = $db->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN disbursement_status = 'TRANSFERRED' THEN net_amount ELSE 0 END), 0) AS disbursed_total,
        COALESCE(SUM(CASE WHEN disbursement_status IN ('PENDING_TRANSFER', 'PENDING_BANK_DATA') THEN net_amount ELSE 0 END), 0) AS pending_total
    FROM settlement_ledgers
    WHERE cooperative_id = :pid AND recipient_type = 'PRIMER_NET'
");
$payoutStmt->execute([':pid' => $primerId]);
$payoutSummary = $payoutStmt->fetch() ?: [];

// 3. Tiket Permintaan Terbuka yang Cocok dengan Kapabilitas Primer (Identitas Buyer Disamarkan)
$ticketsStmt = $db->prepare("
    SELECT
        dt.id,
        dt.ticket_code,
        dt.termin_number,
        dt.delivery_date,
        dt.delivery_mode,
        dt.total_qty,
        dt.remaining_qty,
        dt.primer_unit_price,
        dt.status,
        c.contract_number,
        c.contract_type,
        c.selected_grade,
        b.masked_code AS buyer_masked_code,
        b.business_sector,
        p.name AS product_name,
        p.unit
    FROM demand_tickets dt
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    INNER JOIN primer_product_capabilities ppc
        ON ppc.product_id = c.product_id
       AND ppc.primer_id = :pid
       AND ppc.is_active = 1
    WHERE dt.status IN ('OPEN', 'PARTIALLY_ALLOCATED')
      AND dt.remaining_qty > 0
      AND c.status IN ('WAITING_DP', 'ACTIVE', 'PRICE_LOCKED')
    ORDER BY dt.delivery_date ASC
    LIMIT 10
");
$ticketsStmt->execute([':pid' => $primerId]);
$matchingTickets = $ticketsStmt->fetchAll();

// 4. Jadwal Alokasi & Konfirmasi H-2 Terdekat
$deliveriesStmt = $db->prepare("
    SELECT
        da.id,
        da.allocation_lot_code,
        da.committed_qty,
        da.h2_checkin_status,
        da.h2_checkin_at,
        da.status,
        dt.ticket_code,
        dt.delivery_date,
        dt.delivery_mode,
        c.selected_grade,
        p.name AS product_name,
        p.unit
    FROM demand_allocations da
    INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE da.primer_id = :pid
      AND da.status IN ('LOCKED_BY_PRIMER', 'STANDBY_QUEUE', 'APPROVED_BY_SEKUNDER', 'DISPATCHED')
    ORDER BY dt.delivery_date ASC
    LIMIT 10
");
$deliveriesStmt->execute([':pid' => $primerId]);
$upcomingDeliveries = $deliveriesStmt->fetchAll();

// 5. Data Grafik 1: Tren Pengiriman & Lolos QC 6 Bulan Terakhir
$monthLabels = [];
$monthKeys = [];
$indoMonths = ['01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr', '05' => 'Mei', '06' => 'Jun', '07' => 'Jul', '08' => 'Agu', '09' => 'Sep', '10' => 'Okt', '11' => 'Nov', '12' => 'Des'];

for ($i = 5; $i >= 0; $i--) {
    $ts = strtotime("-{$i} months");
    $ym = date('Y-m', $ts);
    $mCode = date('m', $ts);
    $yShort = date('y', $ts);
    $monthKeys[] = $ym;
    $monthLabels[] = ($indoMonths[$mCode] ?? $mCode) . " '" . $yShort;
}

$monthlyCommittedMap = array_fill_keys($monthKeys, 0.0);
$monthlyQcMap = array_fill_keys($monthKeys, 0.0);

$allocTrendStmt = $db->prepare("
    SELECT DATE_FORMAT(dt.delivery_date, '%Y-%m') AS ym, COALESCE(SUM(da.committed_qty), 0) AS qty
    FROM demand_allocations da
    INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
    WHERE da.primer_id = :pid
      AND da.status NOT IN ('VETOED', 'REASSIGNED', 'DEFAULTED')
      AND dt.delivery_date >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 5 MONTH), '%Y-%m-01')
    GROUP BY ym
");
$allocTrendStmt->execute([':pid' => $primerId]);
foreach ($allocTrendStmt->fetchAll() as $row) {
    $ym = (string) ($row['ym'] ?? '');
    if (isset($monthlyCommittedMap[$ym])) {
        $monthlyCommittedMap[$ym] = round((float) $row['qty'], 2);
    }
}

$qcTrendStmt = $db->prepare("
    SELECT DATE_FORMAT(q.verified_at, '%Y-%m') AS ym, COALESCE(SUM(q.accepted_net_qty), 0) AS qty
    FROM qc_bast_records q
    INNER JOIN demand_allocations da ON q.allocation_id = da.id
    WHERE da.primer_id = :pid
      AND q.stage = 'BUYER_FINAL_BAST'
      AND q.verified_at >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 5 MONTH), '%Y-%m-01')
    GROUP BY ym
");
$qcTrendStmt->execute([':pid' => $primerId]);
foreach ($qcTrendStmt->fetchAll() as $row) {
    $ym = (string) ($row['ym'] ?? '');
    if (isset($monthlyQcMap[$ym])) {
        $monthlyQcMap[$ym] = round((float) $row['qty'], 2);
    }
}

$chartCommittedSeries = array_values($monthlyCommittedMap);
$chartQcSeries = array_values($monthlyQcMap);
$hasTrendData = (array_sum($chartCommittedSeries) > 0 || array_sum($chartQcSeries) > 0);

// 6. Data Grafik 2: Stok Tersedia vs Ter-reservasi per Komoditas
$stockChartStmt = $db->prepare("
    SELECT
        pc.name AS product_name,
        COALESCE(SUM(CASE WHEN pib.status = 'AVAILABLE' THEN pib.available_qty ELSE 0 END), 0) AS avail_qty,
        COALESCE(SUM(CASE WHEN pib.status = 'AVAILABLE' THEN pib.reserved_qty ELSE 0 END), 0) AS res_qty
    FROM primer_product_capabilities ppc
    INNER JOIN products_catalog pc ON ppc.product_id = pc.id
    LEFT JOIN primer_inventory_batches pib
        ON pib.primer_id = ppc.primer_id
       AND pib.product_id = ppc.product_id
    WHERE ppc.primer_id = :pid AND ppc.is_active = 1
    GROUP BY pc.id, pc.name
    ORDER BY pc.name ASC
    LIMIT 6
");
$stockChartStmt->execute([':pid' => $primerId]);
$stockChartRows = $stockChartStmt->fetchAll();

$stockLabels = [];
$stockAvailSeries = [];
$stockResSeries = [];
foreach ($stockChartRows as $sr) {
    $stockLabels[] = mb_strimwidth((string) $sr['product_name'], 0, 22, '...');
    $stockAvailSeries[] = round((float) $sr['avail_qty'], 2);
    $stockResSeries[] = round((float) $sr['res_qty'], 2);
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

  /* Tombol & Badge */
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

  /* Alert Strips */
  .prm-notice-strip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.85rem 1.15rem;
    border-radius: 14px;
    margin-bottom: 1.15rem;
    border: 1px solid #f0d7a8;
    border-left: 4px solid #d97706;
    background: #fffbeb;
    color: #78350f;
    font-size: 0.84rem;
    line-height: 1.48;
  }

  .prm-notice-strip.is-danger {
    border-color: #fecaca;
    border-left-color: #dc2626;
    background: #fef2f2;
    color: #7f1d1d;
  }

  /* Executive KPI Strip */
  .prm-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
    gap: 1rem;
    margin-bottom: 1.35rem;
  }

  .prm-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.15rem 1.25rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.035);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    position: relative;
    overflow: hidden;
    transition: transform 0.16s ease, box-shadow 0.16s ease;
  }

  .prm-kpi-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(15, 29, 20, 0.065);
  }

  .prm-kpi-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3.5px;
    background: var(--kp-forest-800);
  }

  .prm-kpi-card.is-lime::before {
    background: var(--kp-lime);
  }

  .prm-kpi-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    margin-bottom: 0.55rem;
  }

  .prm-kpi-label {
    font-size: 0.74rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
  }

  .prm-kpi-pill {
    font-size: 0.7rem;
    font-weight: 800;
    padding: 0.18rem 0.55rem;
    border-radius: 999px;
    background: #eef5f0;
    color: var(--kp-forest-800);
    white-space: nowrap;
  }

  .prm-kpi-value {
    font-size: 1.48rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.2;
    letter-spacing: -0.02em;
    margin-bottom: 0.45rem;
  }

  .prm-kpi-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    padding-top: 0.55rem;
    border-top: 1px dashed var(--kp-border);
    font-size: 0.77rem;
    color: var(--kp-text-sub);
  }

  .prm-kpi-link {
    color: var(--kp-forest-800);
    font-weight: 700;
    text-decoration: none;
    white-space: nowrap;
  }

  .prm-kpi-link:hover {
    text-decoration: underline;
  }

  /* Card & Bento Grids */
  .card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.3rem 1.4rem;
    margin-bottom: 1.35rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
  }

  .card-title {
    color: var(--kp-forest-900);
    font-weight: 800;
    font-size: 1.02rem;
  }

  .card-subtitle {
    font-size: 0.8rem;
    color: var(--kp-text-muted);
    margin-top: 0.18rem;
  }

  .bento-analytics-grid {
    display: grid;
    grid-template-columns: 1.25fr 1fr;
    gap: 1.25rem;
    margin-bottom: 1.35rem;
  }

  .bento-analytics-grid .card {
    margin-bottom: 0;
  }

  .chart-canvas-wrap {
    position: relative;
    height: 235px;
    width: 100%;
    margin-top: 0.65rem;
  }

  .chart-legend-strip {
    display: flex;
    align-items: center;
    gap: 1.1rem;
    flex-wrap: wrap;
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.35rem;
  }

  .legend-dot {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 3px;
    margin-right: 0.35rem;
  }

  /* Panduan Alur Kerja 4 Langkah Horizontal */
  .workflow-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0.95rem;
    margin-top: 0.9rem;
  }

  .workflow-step-card {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 1.05rem 1.1rem;
    border-radius: 14px;
    border: 1px solid var(--kp-border);
    background: #fafcfa;
    text-decoration: none;
    color: inherit;
    min-width: 0;
    transition: all 0.18s ease;
  }

  .workflow-step-card:hover {
    border-color: var(--kp-forest-800);
    background: #f2f8f4;
    transform: translateY(-2px);
    box-shadow: 0 8px 18px rgba(15, 29, 20, 0.065);
  }

  .wf-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.45rem;
    flex-wrap: wrap;
  }

  .wf-num {
    width: 30px;
    height: 30px;
    border-radius: 9px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.78rem;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }

  .wf-pill {
    font-size: 0.74rem;
    font-weight: 800;
    padding: 0.22rem 0.62rem;
    border-radius: 999px;
    background: #eef5f0;
    color: var(--kp-forest-900);
    border: 1px solid #cde0d3;
    white-space: nowrap;
  }

  .wf-pill.is-alert {
    background: #fef3c7;
    color: #92400e;
    border-color: #fcd34d;
  }

  .wf-title {
    font-size: 0.9rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.35;
    margin-bottom: 0.3rem;
  }

  .wf-desc {
    font-size: 0.78rem;
    color: var(--kp-text-sub);
    line-height: 1.48;
  }

  .wf-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-top: 0.65rem;
    border-top: 1px dashed var(--kp-border);
    font-size: 0.76rem;
    font-weight: 700;
    color: var(--kp-forest-800);
  }

  /* Split Tables */
  .primer-split-grid {
    display: grid;
    grid-template-columns: 1.15fr 1fr;
    gap: 1.25rem;
  }

  .primer-split-grid .card {
    margin-bottom: 0;
    min-width: 0;
  }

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
    padding: 0.8rem 0.9rem;
  }

  .table-wrap td {
    padding: 0.85rem 0.9rem;
    vertical-align: top;
    line-height: 1.45;
  }

  .doc-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.18rem 0.58rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.71rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
    margin-bottom: 0.25rem;
  }

  @media (max-width: 1120px) {
    .bento-analytics-grid,
    .primer-split-grid {
      grid-template-columns: 1fr;
    }
  }

  @media (max-width: 960px) {
    .workflow-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }

  @media (max-width: 640px) {
    .workflow-grid {
      grid-template-columns: 1fr;
    }
  }
</style>

<?php if (isset($_GET['err']) && $_GET['err'] === 'unauthorized_area'): ?>
  <div class="prm-notice-strip">
    <div>
      <strong>Akses Dialihkan:</strong> Anda masuk sebagai <strong><?= e((string) ($coop['name'] ?? 'Koperasi Primer')) ?></strong> (Portal Koperasi Primer).
    </div>
  </div>
<?php endif; ?>

<?php if (!$hasBank): ?>
  <div class="prm-notice-strip">
    <div>
      <strong>Rekening Kliring Belum Tercatat:</strong> Pencairan hasil BAST akan tertahan otomatis (<code>PENDING_BANK_DATA</code>) hingga nomor rekening resmi badan hukum koperasi didaftarkan melalui Koperasi Sekunder.
    </div>
    <a href="<?= e(BASE_URL . '/primer/profile.php') ?>" class="btn btn-secondary btn-sm">Cek Profil Koperasi</a>
  </div>
<?php endif; ?>

<?php if ($score < 75): ?>
  <div class="prm-notice-strip is-danger">
    <div>
      <strong>Pembatasan Kuota Aktif (Skor Reputasi <?= number_format($score, 0) ?>/100):</strong> Karena skor keandalan di bawah 75, klaim kuota per tiket dibatasi maksimal 20% hingga performa pengiriman kembali pulih.
    </div>
  </div>
<?php endif; ?>

<!-- 1. Executive KPI Strip -->
<div class="prm-kpi-grid">
  <div class="prm-kpi-card">
    <div>
      <div class="prm-kpi-top">
        <span class="prm-kpi-label">Keandalan &amp; Kapabilitas</span>
        <span class="prm-kpi-pill"><?= $activeCapsCount ?> Komoditas</span>
      </div>
      <div class="prm-kpi-value"><?= number_format($score, 0) ?> / 100</div>
    </div>
    <div class="prm-kpi-footer">
      <span><strong><?= number_format((int) ($coop['member_count'] ?? 0), 0, ',', '.') ?></strong> anggota &bull; Kec. <?= e((string) ($coop['district'] ?? '-')) ?></span>
      <a href="<?= e(BASE_URL . '/primer/profile.php') ?>" class="prm-kpi-link">Profil &rarr;</a>
    </div>
  </div>

  <div class="prm-kpi-card is-lime">
    <div>
      <div class="prm-kpi-top">
        <span class="prm-kpi-label">Batch Stok Anggota</span>
        <span class="prm-kpi-pill"><?= (int) ($batchSummary['batch_count'] ?? 0) ?> Batch Aktif</span>
      </div>
      <div class="prm-kpi-value"><?= number_format((float) ($batchSummary['total_available'] ?? 0), 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Unit Siap</small></div>
    </div>
    <div class="prm-kpi-footer">
      <span>Ter-reservasi: <strong><?= number_format((float) ($batchSummary['total_reserved'] ?? 0), 0, ',', '.') ?></strong></span>
      <a href="<?= e(BASE_URL . '/primer/inventory_batches.php') ?>" class="prm-kpi-link">Catat Stok &rarr;</a>
    </div>
  </div>

  <div class="prm-kpi-card">
    <div>
      <div class="prm-kpi-top">
        <span class="prm-kpi-label">Alokasi &amp; Jadwal H-2</span>
        <span class="prm-kpi-pill"><?= $pendingH2Count ?> Wajib H-2</span>
      </div>
      <div class="prm-kpi-value"><?= $activeAllocCount ?> Lot Aktif</div>
    </div>
    <div class="prm-kpi-footer">
      <span><?= count($matchingTickets) ?> tiket bursa cocok kapabilitas</span>
      <a href="<?= e(BASE_URL . '/primer/deliveries.php') ?>" class="prm-kpi-link">Pengiriman &rarr;</a>
    </div>
  </div>

  <div class="prm-kpi-card is-lime">
    <div>
      <div class="prm-kpi-top">
        <span class="prm-kpi-label">Dana Bersih Cair (BAST)</span>
        <span class="prm-kpi-pill"><?= $hasBank ? 'Rekening Siap' : 'Rekening Kosong' ?></span>
      </div>
      <div class="prm-kpi-value"><?= formatRupiah($payoutSummary['disbursed_total'] ?? 0) ?></div>
    </div>
    <div class="prm-kpi-footer">
      <span>Menunggu transfer: <strong><?= formatRupiah($payoutSummary['pending_total'] ?? 0) ?></strong></span>
      <a href="<?= e(BASE_URL . '/primer/qc_settlement.php') ?>" class="prm-kpi-link">Rincian &rarr;</a>
    </div>
  </div>
</div>

<!-- 2. Grafik Analitik Koperasi Primer -->
<div class="bento-analytics-grid">
  <div class="card">
    <div class="card-header" style="margin-bottom: 0.35rem;">
      <div>
        <h2 class="card-title">Tren Komitmen Kirim vs Lolos QC (6 Bulan)</h2>
        <p class="card-subtitle">Perbandingan volume lot yang dijadwalkan dengan berat bersih terbit BAST</p>
      </div>
      <span class="badge <?= $hasTrendData ? 'badge-success' : 'badge-neutral' ?>">
        <?= $hasTrendData ? 'Data Live' : 'Siap Transaksi' ?>
      </span>
    </div>
    <div class="chart-legend-strip">
      <span><i class="legend-dot" style="background: #162b1e;"></i>Komitmen Pengiriman</span>
      <span><i class="legend-dot" style="background: #9bc949;"></i>Volume Lolos BAST</span>
    </div>
    <div class="chart-canvas-wrap">
      <canvas id="primerDeliveryTrendChart"></canvas>
    </div>
  </div>

  <div class="card">
    <div class="card-header" style="margin-bottom: 0.35rem;">
      <div>
        <h2 class="card-title">Ketersediaan Stok Batch per Komoditas</h2>
        <p class="card-subtitle">Distribusi volume stok siap jual vs stok ter-reservasi kontrak</p>
      </div>
      <span class="badge badge-info"><?= $activeCapsCount ?> Item Aktif</span>
    </div>
    <div class="chart-legend-strip">
      <span><i class="legend-dot" style="background: #162b1e;"></i>Stok Tersedia</span>
      <span><i class="legend-dot" style="background: #b8dc72;"></i>Ter-reservasi Lot</span>
    </div>
    <div class="chart-canvas-wrap">
      <canvas id="primerStockMixChart"></canvas>
    </div>
  </div>
</div>

<!-- 3. Panduan Alur Kerja Operasional Koperasi Primer (4 Langkah Horizontal) -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Alur Kerja Operasional Koperasi Primer (4 Langkah Utama)</h2>
      <p class="card-subtitle">Ikuti urutan tahapan di bawah ini dari pencatatan panen anggota hingga pencairan dana BAST</p>
    </div>
    <span class="badge badge-neutral">Panduan Cepat</span>
  </div>

  <div class="workflow-grid">
    <a href="<?= e(BASE_URL . '/primer/inventory_batches.php') ?>" class="workflow-step-card">
      <div class="wf-head">
        <span class="wf-num">01</span>
        <span class="wf-pill"><?= (int) ($batchSummary['batch_count'] ?? 0) ?> Batch</span>
      </div>
      <div>
        <div class="wf-title">Catat Batch Stok Anggota</div>
        <div class="wf-desc">Input hasil panen/produksi petani beserta HPP dasar untuk ketelusuran FIFO.</div>
      </div>
      <div class="wf-foot">
        <span>Kelola Batch Stok</span>
        <span>&rarr;</span>
      </div>
    </a>

    <a href="<?= e(BASE_URL . '/primer/market_tickets.php') ?>" class="workflow-step-card">
      <div class="wf-head">
        <span class="wf-num">02</span>
        <span class="wf-pill <?= count($matchingTickets) > 0 ? 'is-alert' : '' ?>"><?= count($matchingTickets) ?> Tiket Cocok</span>
      </div>
      <div>
        <div class="wf-title">Klaim Tiket / Supply-Push</div>
        <div class="wf-desc">Ambil kuota permintaan Buyer di bursa atau tawarkan stok berlebih ke Sekunder.</div>
      </div>
      <div class="wf-foot">
        <span>Buka Bursa Tiket</span>
        <span>&rarr;</span>
      </div>
    </a>

    <a href="<?= e(BASE_URL . '/primer/deliveries.php') ?>" class="workflow-step-card">
      <div class="wf-head">
        <span class="wf-num">03</span>
        <span class="wf-pill <?= $pendingH2Count > 0 ? 'is-alert' : '' ?>"><?= $pendingH2Count ?> Cek H-2</span>
      </div>
      <div>
        <div class="wf-title">Check-In H-2 &amp; Kirim Armada</div>
        <div class="wf-desc">Konfirmasi kesiapan barang maksimal H-2 dan catat keberangkatan armada.</div>
      </div>
      <div class="wf-foot">
        <span>Kelola Pengiriman</span>
        <span>&rarr;</span>
      </div>
    </a>

    <a href="<?= e(BASE_URL . '/primer/qc_settlement.php') ?>" class="workflow-step-card">
      <div class="wf-head">
        <span class="wf-num">04</span>
        <span class="wf-pill"><?= formatRupiah($payoutSummary['pending_total'] ?? 0) ?></span>
      </div>
      <div>
        <div class="wf-title">Hasil QC BAST &amp; Pencairan</div>
        <div class="wf-desc">Pantau hasil timbang bersih QC dan status transfer dana hak bersih koperasi.</div>
      </div>
      <div class="wf-foot">
        <span>Cek Ledger Cair</span>
        <span>&rarr;</span>
      </div>
    </a>
  </div>
</div>

<!-- 4. Ringkasan Bursa Tiket & Jadwal Pengiriman Terdekat -->
<div class="primer-split-grid">
  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Tiket Permintaan Terbuka (Sesuai Kapabilitas)</h2>
        <p class="card-subtitle">Identitas Buyer disamarkan demi perlindungan rantai pasok</p>
      </div>
      <a href="<?= e(BASE_URL . '/primer/market_tickets.php') ?>" class="btn btn-secondary btn-sm">Lihat Bursa</a>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Tiket &amp; Buyer</th>
            <th>Komoditas</th>
            <th>Sisa Kuota</th>
            <th>Harga Bersih</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($matchingTickets)): ?>
            <tr>
              <td colspan="4" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
                Belum ada tiket permintaan terbuka yang sesuai dengan katalog kapabilitas Anda.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($matchingTickets as $tk): ?>
              <tr>
                <td style="white-space: nowrap;">
                  <span class="doc-code-pill"><?= e((string) $tk['ticket_code']) ?></span><br>
                  <span class="badge badge-neutral"><?= e((string) $tk['buyer_masked_code']) ?></span>
                </td>
                <td>
                  <strong style="color: var(--kp-forest-900);"><?= e((string) $tk['product_name']) ?></strong><br>
                  <small style="color: var(--kp-text-muted);">Grade <?= e((string) $tk['selected_grade']) ?> &bull; Kirim <?= e((string) $tk['delivery_date']) ?></small>
                </td>
                <td style="white-space: nowrap;">
                  <strong style="color: var(--kp-forest-900);"><?= number_format((float) $tk['remaining_qty'], 0, ',', '.') ?> <?= e((string) $tk['unit']) ?></strong>
                </td>
                <td style="white-space: nowrap;">
                  <strong style="color: var(--kp-forest-800);"><?= formatRupiah($tk['primer_unit_price']) ?></strong>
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
      <div>
        <h2 class="card-title">Jadwal Alokasi &amp; Check-In H-2</h2>
        <p class="card-subtitle">Status kesiapan lot pengiriman aktif koperasi Anda</p>
      </div>
      <a href="<?= e(BASE_URL . '/primer/deliveries.php') ?>" class="btn btn-secondary btn-sm">Kelola Kirim</a>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Kode Lot</th>
            <th>Volume</th>
            <th>Status H-2</th>
            <th>Status Lot</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($upcomingDeliveries)): ?>
            <tr>
              <td colspan="4" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
                Belum ada alokasi pengiriman aktif.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($upcomingDeliveries as $dl): ?>
              <tr>
                <td>
                  <span class="doc-code-pill"><?= e((string) $dl['allocation_lot_code']) ?></span><br>
                  <small style="color: var(--kp-text-muted);"><?= e((string) $dl['product_name']) ?> (<?= e((string) $dl['delivery_date']) ?>)</small>
                </td>
                <td style="white-space: nowrap;">
                  <strong><?= number_format((float) $dl['committed_qty'], 0, ',', '.') ?> <?= e((string) $dl['unit']) ?></strong>
                </td>
                <td style="white-space: nowrap;">
                  <?php if ($dl['h2_checkin_status'] === 'CONFIRMED'): ?>
                    <span class="badge badge-success">CONFIRMED</span>
                  <?php elseif ($dl['h2_checkin_status'] === 'DEFAULTED'): ?>
                    <span class="badge badge-danger">DEFAULTED</span>
                  <?php else: ?>
                    <span class="badge badge-warning">PENDING H-2</span>
                  <?php endif; ?>
                </td>
                <td style="white-space: nowrap;"><span class="badge badge-info"><?= e((string) $dl['status']) ?></span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
  document.addEventListener('DOMContentLoaded', function () {
    if (typeof Chart === 'undefined') return;

    Chart.defaults.font.family = 'inherit';
    Chart.defaults.color = '#47584d';

    const trendCtx = document.getElementById('primerDeliveryTrendChart');
    if (trendCtx) {
      new Chart(trendCtx, {
        type: 'bar',
        data: {
          labels: <?= json_encode($monthLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
          datasets: [
            {
              label: 'Komitmen Pengiriman',
              data: <?= json_encode($chartCommittedSeries) ?>,
              backgroundColor: '#162b1e',
              borderRadius: 6,
              barPercentage: 0.58,
              categoryPercentage: 0.68
            },
            {
              label: 'Volume Lolos BAST',
              data: <?= json_encode($chartQcSeries) ?>,
              backgroundColor: '#9bc949',
              borderRadius: 6,
              barPercentage: 0.58,
              categoryPercentage: 0.68
            }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: { backgroundColor: '#0f1d14', padding: 10, cornerRadius: 8 }
          },
          scales: {
            x: { grid: { display: false }, border: { color: '#e1e8e3' } },
            y: { beginAtZero: true, grid: { color: '#edf2ee' }, border: { display: false }, ticks: { precision: 0 } }
          }
        }
      });
    }

    const stockCtx = document.getElementById('primerStockMixChart');
    const stockLabels = <?= json_encode($stockLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (stockCtx) {
      new Chart(stockCtx, {
        type: 'bar',
        data: {
          labels: stockLabels.length > 0 ? stockLabels : ['Belum ada komoditas aktif'],
          datasets: [
            {
              label: 'Stok Tersedia',
              data: stockLabels.length > 0 ? <?= json_encode($stockAvailSeries) ?> : [0],
              backgroundColor: '#162b1e',
              borderRadius: 6,
              barThickness: 16
            },
            {
              label: 'Ter-reservasi Lot',
              data: stockLabels.length > 0 ? <?= json_encode($stockResSeries) ?> : [0],
              backgroundColor: '#b8dc72',
              borderRadius: 6,
              barThickness: 16
            }
          ]
        },
        options: {
          indexAxis: 'y',
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: { backgroundColor: '#0f1d14', padding: 10, cornerRadius: 8 }
          },
          scales: {
            x: { beginAtZero: true, stacked: true, grid: { color: '#edf2ee' }, border: { display: false } },
            y: { stacked: true, grid: { display: false }, border: { color: '#e1e8e3' } }
          }
        }
      });
    }
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>