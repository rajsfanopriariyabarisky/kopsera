<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Command Center Sekunder Garut';

// Helper resolusi URL aman agar tidak broken link
$resolveSekunderUrl = static function (array $candidates): string {
    foreach ($candidates as $file) {
        if (is_file(__DIR__ . '/' . $file)) {
            return BASE_URL . '/sekunder/' . $file;
        }
    }
    return BASE_URL . '/sekunder/dashboard.php';
};

$urlPrimers    = $resolveSekunderUrl(['primers.php']);
$urlCatalog    = $resolveSekunderUrl(['catalog.php', 'products.php', 'pricing.php']);
$urlContracts  = $resolveSekunderUrl(['contracts.php', 'rfq_contracts.php', 'rfq.php']);
$urlTickets    = $resolveSekunderUrl(['tickets.php', 'allocations.php', 'demand_tickets.php']);
$urlQcBast     = $resolveSekunderUrl(['qc_bast.php']);
$urlSettlement = $resolveSekunderUrl(['settlement.php']);

// Helper query aman terhadap variasi skema kolom
$safeScalar = static function (PDO $pdo, string $sql, array $params = [], $default = 0) {
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $val = $stmt->fetchColumn();
        return ($val !== false && $val !== null) ? $val : $default;
    } catch (Throwable $e) {
        return $default;
    }
};

$safeAll = static function (PDO $pdo, string $sql, array $params = []): array {
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
};

// 1. Data Koperasi Primer
$sekunderId = defined('SEKUNDER_COOP_ID') ? (int) SEKUNDER_COOP_ID : 1;
$primersRaw = $safeAll(
    $db,
    "SELECT * FROM cooperatives WHERE id <> :sid ORDER BY coop_code ASC, id ASC",
    [':sid' => $sekunderId]
);

$totalPrimers = count($primersRaw);
$verifiedPrimers = 0;
$readyBankPrimers = 0;
$totalFarmers = 0;
$primerList = [];

foreach ($primersRaw as $p) {
    $pid = (int) ($p['id'] ?? 0);
    $status = strtoupper((string) ($p['status'] ?? $p['verification_status'] ?? 'VERIFIED'));
    if (in_array($status, ['ACTIVE', 'VERIFIED', 'APPROVED'], true)) {
        $verifiedPrimers++;
    }

    $hasBank = !empty($p['bank_account_number']);
    if ($hasBank) {
        $readyBankPrimers++;
    }

    $members = (int) ($p['member_count'] ?? $p['total_members'] ?? $p['anggota_count'] ?? 0);
    $totalFarmers += $members;

    $activeProductsCount = (int) $safeScalar(
        $db,
        "SELECT COUNT(*) FROM primer_product_capabilities WHERE primer_id = :pid AND is_active = 1",
        [':pid' => $pid],
        -1
    );
    if ($activeProductsCount < 0) {
        $activeProductsCount = (int) $safeScalar(
            $db,
            "SELECT COUNT(DISTINCT product_id) FROM demand_allocations da
             INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
             INNER JOIN contracts c ON dt.contract_id = c.id
             WHERE da.primer_id = :pid",
            [':pid' => $pid],
            0
        );
    }

    $repScore = (float) ($p['reputation_score'] ?? $p['trust_score'] ?? $p['performance_score'] ?? 100);
    $repScore = max(0.0, min(100.0, $repScore));

    $primerList[] = [
        'id'               => $pid,
        'coop_code'        => (string) ($p['coop_code'] ?? ('PRM-' . $pid)),
        'name'             => (string) ($p['name'] ?? '-'),
        'district'         => (string) ($p['district'] ?? $p['kecamatan'] ?? $p['subdistrict'] ?? $p['region'] ?? '-'),
        'members'          => $members,
        'active_products'  => $activeProductsCount,
        'has_bank'         => $hasBank,
        'bank_name'        => (string) ($p['bank_name'] ?? ''),
        'bank_account_no'  => (string) ($p['bank_account_number'] ?? ''),
        'reputation_score' => $repScore,
        'status'           => $status,
    ];
}

// 2. KPI Kontrak, RFQ, Buyer KYB & Circuit Breaker API Harga
$stalePriceCount = (int) $safeScalar(
    $db,
    "SELECT COUNT(*) FROM products_catalog
     WHERE is_active = 1
       AND (last_api_updated_at IS NULL OR last_api_updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR))",
    [],
    0
);
if ($stalePriceCount === 0) {
    $stalePriceCount = (int) $safeScalar(
        $db,
        "SELECT COUNT(*) FROM products_catalog
         WHERE last_api_updated_at IS NULL OR last_api_updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)",
        [],
        0
    );
}

$pendingRfqCount = (int) $safeScalar(
    $db,
    "SELECT COUNT(*) FROM contracts WHERE status IN ('RFQ_SUBMITTED', 'NEGOTIATING', 'WAITING_PRICE_LOCK', 'DRAFT')",
    [],
    0
);

$activeContractsCount = (int) $safeScalar(
    $db,
    "SELECT COUNT(*) FROM contracts WHERE status IN ('ACTIVE', 'WAITING_DP', 'IN_PROGRESS')",
    [],
    0
);

$activeContractValue = (float) $safeScalar(
    $db,
    "SELECT COALESCE(SUM(total_qty * locked_buyer_unit_price), 0)
     FROM contracts WHERE status IN ('ACTIVE', 'WAITING_DP', 'IN_PROGRESS')",
    [],
    0.0
);

$pendingBuyersCount = (int) $safeScalar(
    $db,
    "SELECT COUNT(*) FROM buyers WHERE verification_status = 'PENDING_VERIFICATION'",
    [],
    0
);
if ($pendingBuyersCount === 0) {
    $pendingBuyersCount = (int) $safeScalar(
        $db,
        "SELECT COUNT(*) FROM buyers WHERE verification_status IN ('PENDING', 'SUBMITTED')",
        [],
        0
    );
}

// 3. Pipeline Operasional & Keuangan
$openTicketsCount = (int) $safeScalar(
    $db,
    "SELECT COUNT(*) FROM demand_tickets WHERE status IN ('OPEN', 'PARTIALLY_ALLOCATED', 'ALLOCATED')",
    [],
    0
);

$pendingAllocationsCount = (int) $safeScalar(
    $db,
    "SELECT COUNT(*) FROM demand_allocations WHERE status IN ('PROPOSED_BY_PRIMER', 'PENDING_APPROVAL', 'SUBMITTED')",
    [],
    0
);

$inTransitOrQcCount = (int) $safeScalar(
    $db,
    "SELECT COUNT(*) FROM demand_allocations da
     WHERE da.status IN ('APPROVED_BY_SEKUNDER', 'DISPATCHED', 'DELIVERED')
       AND NOT EXISTS (
           SELECT 1 FROM qc_bast_records q
           WHERE q.allocation_id = da.id AND q.stage = 'BUYER_FINAL_BAST'
       )",
    [],
    0
);

$totalCommittedVol = (float) $safeScalar(
    $db,
    "SELECT COALESCE(SUM(committed_qty), 0)
     FROM demand_allocations
     WHERE status NOT IN ('VETOED', 'REASSIGNED', 'DEFAULTED')",
    [],
    0.0
);

$totalAcceptedQcVol = (float) $safeScalar(
    $db,
    "SELECT COALESCE(SUM(accepted_net_qty), 0)
     FROM qc_bast_records
     WHERE stage = 'BUYER_FINAL_BAST'",
    [],
    0.0
);

$qcPassRate = ($totalCommittedVol > 0)
    ? min(100.0, round(($totalAcceptedQcVol / $totalCommittedVol) * 100, 1))
    : 100.0;

$unpaidInvoiceTotal = (float) $safeScalar(
    $db,
    "SELECT COALESCE(SUM(gross_amount), 0) FROM invoices WHERE payment_status <> 'PAID_VERIFIED'",
    [],
    0.0
);

$paidInvoiceTotal = (float) $safeScalar(
    $db,
    "SELECT COALESCE(SUM(gross_amount), 0) FROM invoices WHERE payment_status = 'PAID_VERIFIED'",
    [],
    0.0
);

$pendingPrimerDisburse = (float) $safeScalar(
    $db,
    "SELECT COALESCE(SUM(net_amount), 0)
     FROM settlement_ledgers
     WHERE recipient_type = 'PRIMER_NET' AND disbursement_status <> 'TRANSFERRED'",
    [],
    0.0
);

// 4. Data Grafik 1: Tren 6 Bulan Terakhir (Komitmen Lot vs Lolos QC)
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

$rawMonthlyAlloc = $safeAll(
    $db,
    "SELECT DATE_FORMAT(dt.delivery_date, '%Y-%m') AS ym, COALESCE(SUM(da.committed_qty), 0) AS qty
     FROM demand_allocations da
     INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
     WHERE da.status NOT IN ('VETOED', 'REASSIGNED', 'DEFAULTED')
       AND dt.delivery_date >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 5 MONTH), '%Y-%m-01')
     GROUP BY ym"
);
foreach ($rawMonthlyAlloc as $r) {
    $ym = (string) ($r['ym'] ?? '');
    if (isset($monthlyCommittedMap[$ym])) {
        $monthlyCommittedMap[$ym] = round((float) $r['qty'], 2);
    }
}

$rawMonthlyQc = $safeAll(
    $db,
    "SELECT DATE_FORMAT(verified_at, '%Y-%m') AS ym, COALESCE(SUM(accepted_net_qty), 0) AS qty
     FROM qc_bast_records
     WHERE stage = 'BUYER_FINAL_BAST'
       AND verified_at >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 5 MONTH), '%Y-%m-01')
     GROUP BY ym"
);
foreach ($rawMonthlyQc as $r) {
    $ym = (string) ($r['ym'] ?? '');
    if (isset($monthlyQcMap[$ym])) {
        $monthlyQcMap[$ym] = round((float) $r['qty'], 2);
    }
}

$chartCommittedSeries = array_values($monthlyCommittedMap);
$chartQcSeries = array_values($monthlyQcMap);
$hasRealChartData = (array_sum($chartCommittedSeries) > 0 || array_sum($chartQcSeries) > 0);

// 5. Data Grafik 2: Distribusi Anggota Binaan per Koperasi Primer
$primerChartLabels = [];
$primerChartMembers = [];
foreach ($primerList as $pr) {
    $shortName = mb_strimwidth($pr['name'], 0, 24, '...');
    $primerChartLabels[] = $pr['coop_code'] . ' • ' . $shortName;
    $primerChartMembers[] = (int) $pr['members'];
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

  /* 1. Sleek Circuit Breaker Status Strip */
  .cb-status-strip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.85rem 1.15rem;
    border-radius: 14px;
    margin-bottom: 1.25rem;
    border: 1px solid #f0d7a8;
    border-left: 4px solid #d97706;
    background: #fffbeb;
    color: #78350f;
    font-size: 0.84rem;
    line-height: 1.48;
  }

  .cb-status-strip.is-healthy {
    border-color: #cde2d3;
    border-left-color: var(--kp-forest-800);
    background: #f2f8f4;
    color: var(--kp-forest-900);
  }

  .cb-strip-left {
    display: flex;
    align-items: flex-start;
    gap: 0.7rem;
    flex: 1;
    min-width: 260px;
  }

  .cb-pulse-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: #d97706;
    margin-top: 0.34rem;
    flex-shrink: 0;
    box-shadow: 0 0 0 4px rgba(217, 119, 6, 0.16);
  }

  .cb-status-strip.is-healthy .cb-pulse-dot {
    background: #16a34a;
    box-shadow: 0 0 0 4px rgba(22, 163, 74, 0.16);
  }

  /* 2. Executive KPI Grid */
  .cmd-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
    gap: 1rem;
    margin-bottom: 1.35rem;
  }

  .cmd-kpi-card {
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

  .cmd-kpi-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(15, 29, 20, 0.065);
  }

  .cmd-kpi-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3.5px;
    background: var(--kp-forest-800);
  }

  .cmd-kpi-card.is-lime::before {
    background: var(--kp-lime);
  }

  .cmd-kpi-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    margin-bottom: 0.55rem;
  }

  .cmd-kpi-label {
    font-size: 0.74rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
  }

  .cmd-kpi-pill {
    font-size: 0.7rem;
    font-weight: 800;
    padding: 0.18rem 0.55rem;
    border-radius: 999px;
    background: #eef5f0;
    color: var(--kp-forest-800);
    white-space: nowrap;
  }

  .cmd-kpi-value {
    font-size: 1.52rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.2;
    letter-spacing: -0.02em;
    margin-bottom: 0.45rem;
  }

  .cmd-kpi-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    padding-top: 0.55rem;
    border-top: 1px dashed var(--kp-border);
    font-size: 0.77rem;
    color: var(--kp-text-sub);
  }

  .cmd-kpi-link {
    color: var(--kp-forest-800);
    font-weight: 700;
    text-decoration: none;
    white-space: nowrap;
  }

  .cmd-kpi-link:hover {
    text-decoration: underline;
  }

  /* 3. Bento Analytics Grid */
  .bento-analytics-grid {
    display: grid;
    grid-template-columns: 1.35fr 1fr;
    gap: 1.25rem;
    margin-bottom: 1.35rem;
  }

  .card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.3rem 1.4rem;
    margin-bottom: 1.35rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
  }

  .bento-analytics-grid .card {
    margin-bottom: 0;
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

  /* Chart Containers */
  .chart-canvas-wrap {
    position: relative;
    height: 245px;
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

  /* 4. Radar Alur Operasional (Full-Width Horizontal 4-Kolom) */
  .pipeline-horizontal-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0.95rem;
    margin-top: 0.9rem;
  }

  .pipeline-step-card {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 0.8rem;
    padding: 1.05rem 1.1rem;
    border-radius: 14px;
    border: 1px solid var(--kp-border);
    background: #fafcfa;
    text-decoration: none;
    color: inherit;
    min-width: 0;
    transition: all 0.18s ease;
  }

  .pipeline-step-card:hover {
    border-color: var(--kp-forest-800);
    background: #f2f8f4;
    transform: translateY(-2px);
    box-shadow: 0 8px 18px rgba(15, 29, 20, 0.065);
  }

  .pipeline-step-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.45rem;
    flex-wrap: wrap;
  }

  .pipeline-step-num {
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

  .pipeline-count-badge {
    font-size: 0.75rem;
    font-weight: 800;
    padding: 0.24rem 0.65rem;
    border-radius: 999px;
    background: #eef5f0;
    color: var(--kp-forest-900);
    border: 1px solid #cde0d3;
    white-space: nowrap;
  }

  .pipeline-count-badge.has-pending {
    background: #fef3c7;
    color: #92400e;
    border-color: #fcd34d;
  }

  .pipeline-step-body {
    flex: 1;
  }

  .pipeline-step-title {
    font-size: 0.9rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.35;
    margin-bottom: 0.35rem;
  }

  .pipeline-step-desc {
    font-size: 0.78rem;
    color: var(--kp-text-sub);
    line-height: 1.48;
  }

  .pipeline-step-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    padding-top: 0.65rem;
    border-top: 1px dashed var(--kp-border);
    font-size: 0.76rem;
    font-weight: 700;
    color: var(--kp-forest-800);
  }

  .pipeline-step-foot .step-arrow {
    font-weight: 800;
    transition: transform 0.16s ease;
  }

  .pipeline-step-card:hover .pipeline-step-foot .step-arrow {
    transform: translateX(3px);
  }

  /* 5. Tabel Primer Anti-Potong */
  .primer-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
  }

  .primer-search-input {
    height: 38px;
    min-width: 230px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .primer-search-input:focus {
    outline: none;
    background: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 0 0 3px rgba(22, 43, 30, 0.1);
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
    padding: 0.82rem 0.95rem;
  }

  .table-wrap td {
    padding: 0.85rem 0.95rem;
    vertical-align: middle;
    line-height: 1.45;
  }

  .coop-code-pill {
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
    margin-bottom: 0.24rem;
  }

  .rep-bar-wrap {
    display: flex;
    align-items: center;
    gap: 0.55rem;
    min-width: 135px;
  }

  .rep-bar-track {
    flex: 1;
    height: 7px;
    border-radius: 999px;
    background: #e3ebe6;
    overflow: hidden;
  }

  .rep-bar-fill {
    height: 100%;
    border-radius: 999px;
    background: linear-gradient(90deg, var(--kp-forest-800) 0%, #4d9e38 100%);
  }

  .rep-bar-val {
    font-size: 0.8rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    white-space: nowrap;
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

  @media (max-width: 1024px) {
    .bento-analytics-grid {
      grid-template-columns: 1fr;
    }
  }

  @media (max-width: 960px) {
    .pipeline-horizontal-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }

  @media (max-width: 640px) {
    .pipeline-horizontal-grid {
      grid-template-columns: 1fr;
    }
    .primer-toolbar-right,
    .primer-search-input {
      width: 100%;
    }
  }
</style>

<!-- 1. Status Strip Circuit Breaker API Harga Komoditas -->
<?php if ($stalePriceCount > 0): ?>
  <div class="cb-status-strip">
    <div class="cb-strip-left">
      <span class="cb-pulse-dot"></span>
      <div>
        <strong>Circuit Breaker API Harga Komoditas Aktif:</strong>
        <?= $stalePriceCount ?> komoditas mentah belum diperbarui &gt; 24 jam. Auto-pricing ditahan sementara hingga harga acuan diverifikasi.
      </div>
    </div>
    <a href="<?= e($urlCatalog) ?>" class="btn btn-secondary btn-sm">Verifikasi Harga API &rarr;</a>
  </div>
<?php else: ?>
  <div class="cb-status-strip is-healthy">
    <div class="cb-strip-left">
      <span class="cb-pulse-dot"></span>
      <div>
        <strong>Feed Harga Komoditas &amp; Auto-Pricing Normal:</strong>
        Seluruh acuan harga komoditas aktif telah tersinkronisasi dalam 24 jam terakhir.
      </div>
    </div>
    <a href="<?= e($urlCatalog) ?>" class="btn btn-secondary btn-sm">Lihat Katalog &amp; API</a>
  </div>
<?php endif; ?>

<!-- 2. Executive KPI Strip -->
<div class="cmd-kpi-grid">
  <div class="cmd-kpi-card">
    <div>
      <div class="cmd-kpi-top">
        <span class="cmd-kpi-label">Jaringan Koperasi Primer</span>
        <span class="cmd-kpi-pill"><?= $verifiedPrimers ?>/<?= $totalPrimers ?> Aktif</span>
      </div>
      <div class="cmd-kpi-value"><?= number_format($totalPrimers, 0, ',', '.') ?> Entitas</div>
    </div>
    <div class="cmd-kpi-footer">
      <span><strong><?= number_format($totalFarmers, 0, ',', '.') ?></strong> petani &amp; peternak binaan</span>
      <a href="<?= e($urlPrimers) ?>" class="cmd-kpi-link">Kelola &rarr;</a>
    </div>
  </div>

  <div class="cmd-kpi-card is-lime">
    <div>
      <div class="cmd-kpi-top">
        <span class="cmd-kpi-label">Kontrak &amp; RFQ Buyer</span>
        <span class="cmd-kpi-pill"><?= $pendingRfqCount ?> RFQ Baru</span>
      </div>
      <div class="cmd-kpi-value"><?= number_format($activeContractsCount, 0, ',', '.') ?> Kontrak</div>
    </div>
    <div class="cmd-kpi-footer">
      <span>Nilai: <strong><?= formatRupiah($activeContractValue) ?></strong></span>
      <a href="<?= e($urlContracts) ?>" class="cmd-kpi-link">Negosiasi &rarr;</a>
    </div>
  </div>

  <div class="cmd-kpi-card">
    <div>
      <div class="cmd-kpi-top">
        <span class="cmd-kpi-label">Realisasi Suplai &amp; QC</span>
        <span class="cmd-kpi-pill">Lolos <?= number_format($qcPassRate, 1, ',', '.') ?>%</span>
      </div>
      <div class="cmd-kpi-value"><?= number_format($totalAcceptedQcVol, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Unit BAST</small></div>
    </div>
    <div class="cmd-kpi-footer">
      <span><?= $inTransitOrQcCount ?> lot dalam antrean QC/BAST</span>
      <a href="<?= e($urlQcBast) ?>" class="cmd-kpi-link">Periksa &rarr;</a>
    </div>
  </div>

  <div class="cmd-kpi-card is-lime">
    <div>
      <div class="cmd-kpi-top">
        <span class="cmd-kpi-label">Escrow &amp; Hak Primer</span>
        <span class="cmd-kpi-pill"><?= $pendingBuyersCount ?> KYB Pending</span>
      </div>
      <div class="cmd-kpi-value"><?= formatRupiah($pendingPrimerDisburse) ?></div>
    </div>
    <div class="cmd-kpi-footer">
      <span>Invoice Lunas: <strong><?= formatRupiah($paidInvoiceTotal) ?></strong></span>
      <a href="<?= e($urlSettlement) ?>" class="cmd-kpi-link">Settlement &rarr;</a>
    </div>
  </div>
</div>

<!-- 3. Baris Grafik Analitik (Visual Monitoring) -->
<div class="bento-analytics-grid">
  <div class="card">
    <div class="card-header" style="margin-bottom: 0.4rem;">
      <div>
        <h2 class="card-title">Tren Volume Komitmen Lot vs Lolos QC (6 Bulan)</h2>
        <p class="card-subtitle">Perbandingan volume alokasi pengiriman Primer dengan berat bersih terbit BAST</p>
      </div>
      <span class="badge <?= $hasRealChartData ? 'badge-success' : 'badge-neutral' ?>">
        <?= $hasRealChartData ? 'Data Live DB' : 'Baseline Siap Transaksi' ?>
      </span>
    </div>
    <div class="chart-legend-strip">
      <span><i class="legend-dot" style="background: #162b1e;"></i>Volume Komitmen Lot</span>
      <span><i class="legend-dot" style="background: #9bc949;"></i>Volume Lolos BAST Akhir</span>
    </div>
    <div class="chart-canvas-wrap">
      <canvas id="supplyTrendChart"></canvas>
    </div>
  </div>

  <div class="card">
    <div class="card-header" style="margin-bottom: 0.4rem;">
      <div>
        <h2 class="card-title">Sebaran Kapasitas Anggota Binaan Primer</h2>
        <p class="card-subtitle">Proporsi <?= number_format($totalFarmers, 0, ',', '.') ?> petani &amp; peternak di <?= $totalPrimers ?> koperasi Garut</p>
      </div>
      <span class="badge badge-info">Rekening: <?= $readyBankPrimers ?>/<?= $totalPrimers ?></span>
    </div>
    <div class="chart-canvas-wrap">
      <canvas id="primerCapacityChart"></canvas>
    </div>
  </div>
</div>

<!-- 4. Radar Alur Operasional Rantai Pasok (Full-Width Horizontal) -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Radar Alur Operasional Rantai Pasok (End-to-End)</h2>
      <p class="card-subtitle">Pantau pergerakan transaksi dari RFQ Buyer hingga pencairan dana ke Koperasi Primer</p>
    </div>
    <span class="badge badge-neutral">Real-Time Pipeline</span>
  </div>

  <div class="pipeline-horizontal-grid">
    <a href="<?= e($urlContracts) ?>" class="pipeline-step-card">
      <div class="pipeline-step-head">
        <span class="pipeline-step-num">01</span>
        <span class="pipeline-count-badge <?= $pendingRfqCount > 0 ? 'has-pending' : '' ?>"><?= $pendingRfqCount ?> RFQ</span>
      </div>
      <div class="pipeline-step-body">
        <div class="pipeline-step-title">RFQ Masuk &amp; Penetapan Kontrak</div>
        <div class="pipeline-step-desc">Negosiasi fee operator, margin, dan penguncian harga (Price Lock)</div>
      </div>
      <div class="pipeline-step-foot">
        <span>Kelola Kontrak</span>
        <span class="step-arrow">&rarr;</span>
      </div>
    </a>

    <a href="<?= e($urlTickets) ?>" class="pipeline-step-card">
      <div class="pipeline-step-head">
        <span class="pipeline-step-num">02</span>
        <span class="pipeline-count-badge <?= ($openTicketsCount + $pendingAllocationsCount) > 0 ? 'has-pending' : '' ?>">
          <?= $openTicketsCount ?> Tiket &bull; <?= $pendingAllocationsCount ?> Lot
        </span>
      </div>
      <div class="pipeline-step-body">
        <div class="pipeline-step-title">Tiket Permintaan &amp; Moderasi Kuota</div>
        <div class="pipeline-step-desc">Pecah jadwal pengiriman dan validasi usulan kuota Koperasi Primer</div>
      </div>
      <div class="pipeline-step-foot">
        <span>Moderasi Alokasi</span>
        <span class="step-arrow">&rarr;</span>
      </div>
    </a>

    <a href="<?= e($urlQcBast) ?>" class="pipeline-step-card">
      <div class="pipeline-step-head">
        <span class="pipeline-step-num">03</span>
        <span class="pipeline-count-badge <?= $inTransitOrQcCount > 0 ? 'has-pending' : '' ?>"><?= $inTransitOrQcCount ?> Lot Antre</span>
      </div>
      <div class="pipeline-step-body">
        <div class="pipeline-step-title">Pemeriksaan QC &amp; Penerbitan BAST</div>
        <div class="pipeline-step-desc">Timbang bersih Gate-In gudang maupun BAST akhir penerimaan Buyer</div>
      </div>
      <div class="pipeline-step-foot">
        <span>Input QC &amp; BAST</span>
        <span class="step-arrow">&rarr;</span>
      </div>
    </a>

    <a href="<?= e($urlSettlement) ?>" class="pipeline-step-card">
      <div class="pipeline-step-head">
        <span class="pipeline-step-num">04</span>
        <span class="pipeline-count-badge <?= $unpaidInvoiceTotal > 0 ? 'has-pending' : '' ?>">
          Tagihan: <?= formatRupiah($unpaidInvoiceTotal) ?>
        </span>
      </div>
      <div class="pipeline-step-body">
        <div class="pipeline-step-title">Verifikasi Invoice &amp; Split-Ledger</div>
        <div class="pipeline-step-desc">Konfirmasi mutasi masuk Buyer &amp; transfer hak bersih ke Primer</div>
      </div>
      <div class="pipeline-step-foot">
        <span>Cek Settlement</span>
        <span class="step-arrow">&rarr;</span>
      </div>
    </a>
  </div>
</div>

<!-- 5. Matriks Status Operasional Jaringan Primer (Proporsional & Anti-Potong) -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Status Operasional Jaringan Primer Kabupaten Garut</h2>
      <p class="card-subtitle">Ringkasan kesiapan kapasitas anggota, produk aktif, rekening kliring, dan indeks reputasi tiap koperasi</p>
    </div>
    <div class="primer-toolbar-right">
      <input type="text" id="primerSearchInput" class="primer-search-input" placeholder="Cari kode, nama koperasi, atau kecamatan...">
      <a href="<?= e($urlPrimers) ?>" class="btn btn-secondary btn-sm">Detail &amp; Rekening Kliring</a>
    </div>
  </div>

  <div class="table-wrap">
    <table id="primerMatrixTable">
      <thead>
        <tr>
          <th>Koperasi Primer</th>
          <th>Kecamatan &amp; Anggota</th>
          <th>Produk Aktif</th>
          <th>Rekening Kliring</th>
          <th>Skor Reputasi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($primerList)): ?>
          <tr data-empty-row="true">
            <td colspan="5" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada data Koperasi Primer terdaftar.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($primerList as $pr): ?>
            <?php
              $rowSearch = strtolower($pr['coop_code'] . ' ' . $pr['name'] . ' ' . $pr['district']);
            ?>
            <tr data-search="<?= e($rowSearch) ?>">
              <td>
                <span class="coop-code-pill"><?= e($pr['coop_code']) ?></span><br>
                <strong style="color: var(--kp-forest-900);"><?= e($pr['name']) ?></strong>
              </td>
              <td style="white-space: nowrap;">
                <strong style="color: var(--kp-forest-900);"><?= e($pr['district']) ?></strong><br>
                <small style="color: var(--kp-text-sub);"><?= number_format($pr['members'], 0, ',', '.') ?> anggota binaan</small>
              </td>
              <td style="white-space: nowrap;">
                <span class="badge badge-neutral"><?= (int) $pr['active_products'] ?> item komoditas</span>
              </td>
              <td style="white-space: nowrap;">
                <?php if ($pr['has_bank']): ?>
                  <span class="badge badge-success">Terverifikasi</span><br>
                  <small style="color: var(--kp-text-sub);"><?= e($pr['bank_name']) ?> &bull; <?= e($pr['bank_account_no']) ?></small>
                <?php else: ?>
                  <span class="badge badge-warning">Belum Diisi</span><br>
                  <a href="<?= e($urlPrimers) ?>" style="font-size: 0.74rem; font-weight: 700; color: var(--kp-forest-800);">Lengkapi &rarr;</a>
                <?php endif; ?>
              </td>
              <td>
                <div class="rep-bar-wrap">
                  <div class="rep-bar-track">
                    <div class="rep-bar-fill" style="width: <?= (int) round($pr['reputation_score']) ?>%;"></div>
                  </div>
                  <span class="rep-bar-val"><?= number_format($pr['reputation_score'], 0) ?>/100</span>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="primerNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="5" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada Koperasi Primer yang sesuai dengan pencarian Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="primerPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="primerPaginationInfo" class="kp-pagination-info"></div>
      <div id="primerPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
  document.addEventListener('DOMContentLoaded', function () {
    const monthLabels = <?= json_encode($monthLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const committedData = <?= json_encode($chartCommittedSeries) ?>;
    const qcData = <?= json_encode($chartQcSeries) ?>;
    const primerLabels = <?= json_encode($primerChartLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const primerMembers = <?= json_encode($primerChartMembers) ?>;

    if (typeof Chart !== 'undefined') {
      Chart.defaults.font.family = 'inherit';
      Chart.defaults.color = '#47584d';

      const trendCtx = document.getElementById('supplyTrendChart');
      if (trendCtx) {
        new Chart(trendCtx, {
          type: 'bar',
          data: {
            labels: monthLabels,
            datasets: [
              {
                label: 'Komitmen Lot',
                data: committedData,
                backgroundColor: '#162b1e',
                borderRadius: 6,
                barPercentage: 0.58,
                categoryPercentage: 0.68
              },
              {
                label: 'Lolos BAST Akhir',
                data: qcData,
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
              tooltip: {
                backgroundColor: '#0f1d14',
                padding: 10,
                cornerRadius: 8
              }
            },
            scales: {
              x: {
                grid: { display: false },
                border: { color: '#e1e8e3' }
              },
              y: {
                beginAtZero: true,
                grid: { color: '#edf2ee' },
                border: { display: false },
                ticks: { precision: 0 }
              }
            }
          }
        });
      }

      const capCtx = document.getElementById('primerCapacityChart');
      if (capCtx && primerLabels.length > 0) {
        new Chart(capCtx, {
          type: 'bar',
          data: {
            labels: primerLabels,
            datasets: [
              {
                label: 'Anggota Petani / Peternak',
                data: primerMembers,
                backgroundColor: ['#162b1e', '#264933', '#3b6e4e', '#6f9e46', '#9bc949'],
                borderRadius: 6,
                barThickness: 18
              }
            ]
          },
          options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
              legend: { display: false },
              tooltip: {
                backgroundColor: '#0f1d14',
                padding: 10,
                cornerRadius: 8,
                callbacks: {
                  label: function (ctx) {
                    return ' ' + Number(ctx.raw || 0).toLocaleString('id-ID') + ' anggota binaan';
                  }
                }
              }
            },
            scales: {
              x: {
                beginAtZero: true,
                grid: { color: '#edf2ee' },
                border: { display: false },
                ticks: { precision: 0 }
              },
              y: {
                grid: { display: false },
                border: { color: '#e1e8e3' },
                ticks: {
                  font: { size: 11, weight: '600' }
                }
              }
            }
          }
        });
      }
    }

    // Pencarian & Pagination Tabel Jaringan Primer
    const table = document.getElementById('primerMatrixTable');
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById('primerNoMatchRow');
    const searchInput = document.getElementById('primerSearchInput');
    const bar = document.getElementById('primerPaginationBar');
    const info = document.getElementById('primerPaginationInfo');
    const controls = document.getElementById('primerPaginationControls');

    if (allRows.length === 0) return;

    const PER_PAGE = 5;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyFilter() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      filteredRows = allRows.filter(function (row) {
        return q === '' || (row.getAttribute('data-search') || '').includes(q);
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
        '</strong> koperasi primer (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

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
    renderPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>