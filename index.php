<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_guard.php';

$db = getDB();

// Cek sesi login aktif (mendukung variasi penamaan konstanta role)
$loggedInRole = $_SESSION['role'] ?? '';
$dashboardLink = match ($loggedInRole) {
    'SEKUNDER_ADMIN', 'SEKUNDER' => BASE_URL . '/sekunder/dashboard.php',
    'PRIMER_ADMIN', 'PRIMER'     => BASE_URL . '/primer/dashboard.php',
    'BUYER_PIC', 'BUYER'         => BASE_URL . '/buyer/dashboard.php',
    default                      => '',
};

// 1. Ambil Profil Koperasi Sekunder Kabupaten Garut
$sekunderStmt = $db->prepare("SELECT * FROM cooperatives WHERE type = 'SEKUNDER' LIMIT 1");
$sekunderStmt->execute();
$sekunder = $sekunderStmt->fetch();

// 2. Ambil Profil 5 Koperasi Primer Terverifikasi di Kabupaten Garut
$primersStmt = $db->query("
    SELECT *
    FROM cooperatives
    WHERE type = 'PRIMER' AND verification_status = 'VERIFIED'
    ORDER BY id ASC
");
$primers = $primersStmt->fetchAll();

$totalMembers = 0;
foreach ($primers as $pr) {
    $totalMembers += (int) ($pr['member_count'] ?? 0);
}

// 3. Ambil Kapabilitas Komoditas & Produk Olahan Masing-Masing Primer
$capsStmt = $db->query("
    SELECT
        ppc.*,
        pc.sku,
        pc.name AS product_name,
        pc.category_type,
        pc.unit
    FROM primer_product_capabilities ppc
    INNER JOIN products_catalog pc ON ppc.product_id = pc.id
    WHERE ppc.is_active = 1 AND pc.is_active = 1
    ORDER BY pc.category_type ASC, pc.name ASC
");
$capsByPrimer = [];
$hasRawByPrimer = [];
$hasProcessedByPrimer = [];

foreach ($capsStmt->fetchAll() as $cap) {
    $pid = (int) $cap['primer_id'];
    $capsByPrimer[$pid][] = $cap;
    if ($cap['category_type'] === 'RAW_COMMODITY') {
        $hasRawByPrimer[$pid] = true;
    } else {
        $hasProcessedByPrimer[$pid] = true;
    }
}

// 4. Ambil Katalog Produk Konsolidasi untuk Etalase Buyer B2B
$catalogStmt = $db->query("
    SELECT
        pc.id,
        pc.sku,
        pc.name,
        pc.category_type,
        pc.unit,
        pc.grade_options,
        pc.last_api_price,
        COUNT(DISTINCT ppc.primer_id) AS supplier_count,
        GROUP_CONCAT(DISTINCT NULLIF(ppc.permits_certifications, '-') SEPARATOR ', ') AS permits
    FROM products_catalog pc
    INNER JOIN primer_product_capabilities ppc ON ppc.product_id = pc.id AND ppc.is_active = 1
    WHERE pc.is_active = 1
    GROUP BY pc.id, pc.sku, pc.name, pc.category_type, pc.unit, pc.grade_options, pc.last_api_price
    ORDER BY pc.category_type ASC, pc.name ASC
");
$catalogList = $catalogStmt->fetchAll();

// Metadata sektor, keunggulan & nama file gambar (.jpg) 5 Koperasi Primer
$primerSpotlightMeta = [
    'PRM-GRT-01' => [
        'sector'   => 'Hortikultura Kentang & Olahan Keripik Kentang',
        'strength' => 'Kapasitas Panen 6 Ton/Hari & Keripik Mustofa',
        'image'    => 'primer-1.jpg',
    ],
    'PRM-GRT-02' => [
        'sector'   => 'Agribisnis Kentang Industri & Pembibitan Bersertifikat',
        'strength' => 'Benih Bersertifikat Penangkar & Pasokan 50 Ton/3 Bulan',
        'image'    => 'primer-2.jpg',
    ],
    'PRM-GRT-03' => [
        'sector'   => 'Penggemukan Domba Garut & Hilirisasi Pangan ODOGARR',
        'strength' => 'Domba Pedaging & Olahan Retort Pouch/Kaleng Tahan 2 Tahun',
        'image'    => 'primer-3.jpg',
    ],
    'PRM-GRT-04' => [
        'sector'   => 'Peternakan Domba Garut, Silase Pakan & Pupuk Organik',
        'strength' => 'Ternak Ber-SKKH/SKLB, Silase Fermentasi & Pupuk Teh Kohe',
        'image'    => 'primer-4.jpg',
    ],
    'PRM-GRT-05' => [
        'sector'   => 'Kentang Sayur/Industri Premium, Drakent & Potapia Food',
        'strength' => 'Suplai 50 Ton/Bulan + Olahan Halal, PIRT & BPOM',
        'image'    => 'primer-5.jpg',
    ],
];

$errParam = $_GET['err'] ?? '';
$errorBanner = match ($errParam) {
    'empty_credentials'   => 'Email dan kata sandi wajib diisi.',
    'invalid_credentials' => 'Email atau kata sandi tidak sesuai. Periksa kembali akun Anda.',
    'inactive_account'    => 'Akun Anda sedang dinonaktifkan. Hubungi pengurus Koperasi Sekunder.',
    'system_error'        => 'Terjadi gangguan koneksi database. Pastikan MySQL aktif.',
    default               => '',
};
$isRegistered = (($_GET['registered'] ?? '') === '1');
$isLoggedOut = (($_GET['logged_out'] ?? '') === '1');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>KOPSERA — <?= e(APP_FULL_NAME) ?> | Ekosistem Rantai Pasok Agribisnis B2B</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg-void: #0a100c;
      --bg-deep: #0f1712;
      --bg-surface: #141f18;
      --bg-card: rgba(22, 34, 26, 0.82);
      --bg-card-solid: #16221a;
      --bg-glass: rgba(255, 255, 255, 0.06);

      --border-subtle: rgba(255, 255, 255, 0.11);
      --border-glow: rgba(184, 220, 114, 0.38);

      --text-primary: #f6f8f5;
      --text-secondary: #c7d2c9;
      --text-muted: #8e9d91;

      --lime-primary: #b8dc72;
      --lime-bright: #ccf085;
      --lime-dark: #132012;
      --emerald-accent: #4ade80;
      --amber-sun: #f5b942;

      --radius-sm: 12px;
      --radius-md: 18px;
      --radius-lg: 26px;
      --radius-pill: 999px;

      --shadow-sm: 0 10px 28px rgba(0, 0, 0, 0.32);
      --shadow-lg: 0 24px 60px rgba(0, 0, 0, 0.55);
      --transition: 200ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    *,
    *::before,
    *::after {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }

    html {
      scroll-behavior: smooth;
      font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
      color: var(--text-primary);
      background-color: var(--bg-void);
      line-height: 1.6;
      -webkit-font-smoothing: antialiased;
    }

    body {
      overflow-x: hidden;
      background:
        radial-gradient(circle at 50% 0%, rgba(56, 84, 48, 0.22), transparent 55%),
        var(--bg-void);
    }

    a {
      color: inherit;
      text-decoration: none;
    }

    .container {
      width: 100%;
      max-width: 1240px;
      margin: 0 auto;
      padding: 0 1.35rem;
    }

    /* ========================================================================
       TOP SYSTEM ALERT BANNERS
       ======================================================================== */
    .top-notice {
      position: relative;
      z-index: 60;
      padding: 0.78rem 1rem;
      font-size: 0.85rem;
      border-bottom: 1px solid var(--border-subtle);
      backdrop-filter: blur(10px);
    }

    .notice-success {
      background: rgba(20, 83, 45, 0.92);
      color: #dcfce7;
      border-color: rgba(74, 222, 128, 0.35);
    }

    .notice-danger {
      background: rgba(127, 29, 29, 0.94);
      color: #fee2e2;
      border-color: rgba(248, 113, 113, 0.35);
    }

    /* ========================================================================
       HERO STAGE
       ======================================================================== */
    .hero-stage {
      position: relative;
      min-height: 90vh;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      background-color: #111b13;
      background-image:
        radial-gradient(circle at 74% 38%, rgba(245, 185, 66, 0.34) 0%, rgba(217, 119, 6, 0.14) 32%, transparent 62%),
        linear-gradient(180deg, rgba(10, 17, 12, 0.82) 0%, rgba(13, 22, 16, 0.38) 44%, rgba(10, 16, 12, 0.88) 92%, #0a100c 100%),
        url('<?= e(BASE_URL . '/assets/img/herobg1.jpg') ?>');
      background-size: cover;
      background-position: center 42%;
      overflow: hidden;
    }

    .hero-stage::before {
      content: '';
      position: absolute;
      inset: 0;
      background: radial-gradient(ellipse at 68% 30%, rgba(255, 224, 150, 0.16), transparent 58%);
      pointer-events: none;
    }

    .hero-nav {
      position: relative;
      z-index: 30;
      padding: 1.35rem 0;
    }

    .nav-grid {
      display: grid;
      grid-template-columns: 1fr auto 1fr;
      align-items: center;
      gap: 1rem;
    }

    .nav-left {
      display: flex;
      align-items: center;
      gap: 1.25rem;
    }

    .menu-trigger {
      width: 44px;
      height: 44px;
      border-radius: 50%;
      background: rgba(255, 255, 255, 0.08);
      border: 1px solid rgba(255, 255, 255, 0.16);
      backdrop-filter: blur(8px);
      display: inline-flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      gap: 5px;
      cursor: pointer;
      transition: all var(--transition);
    }

    .menu-trigger:hover {
      background: rgba(184, 220, 114, 0.2);
      border-color: var(--lime-primary);
    }

    .menu-trigger span {
      display: block;
      width: 18px;
      height: 2px;
      background: #ffffff;
      border-radius: 2px;
    }

    .quick-anchors {
      display: flex;
      align-items: center;
      gap: 1.25rem;
      font-size: 0.8rem;
      font-weight: 600;
      color: rgba(246, 248, 245, 0.84);
    }

    .quick-anchors a:hover {
      color: var(--lime-primary);
    }

    .brand-center {
      display: flex;
      align-items: center;
      gap: 0.65rem;
      justify-content: center;
    }

    .brand-leaf-icon {
      width: 34px;
      height: 34px;
      border-radius: 10px;
      background: linear-gradient(135deg, var(--lime-primary) 0%, #65a30d 100%);
      color: var(--lime-dark);
      display: inline-flex;
      align-items: center;
      justify-content: center;
      box-shadow: 0 4px 16px rgba(184, 220, 114, 0.35);
      flex-shrink: 0;
    }

    .brand-center-text {
      display: flex;
      flex-direction: column;
      line-height: 1.15;
    }

    .brand-center-title {
      font-size: 1.1rem;
      font-weight: 800;
      letter-spacing: 0.04em;
      color: #ffffff;
    }

    .brand-center-sub {
      font-size: 0.62rem;
      letter-spacing: 0.16em;
      text-transform: uppercase;
      color: rgba(246, 248, 245, 0.72);
    }

    .nav-right {
      display: flex;
      align-items: center;
      justify-content: flex-end;
      gap: 0.65rem;
    }

    /* Buttons */
    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 0.5rem;
      padding: 0.65rem 1.3rem;
      border-radius: var(--radius-pill);
      font-family: inherit;
      font-size: 0.82rem;
      font-weight: 700;
      letter-spacing: 0.02em;
      border: 1px solid transparent;
      cursor: pointer;
      transition: all var(--transition);
      white-space: nowrap;
    }

    .btn:active {
      transform: translateY(1px);
    }

    .btn-white-pill {
      background: #ffffff;
      color: #101912;
      box-shadow: 0 6px 20px rgba(0, 0, 0, 0.25);
    }

    .btn-white-pill:hover {
      background: var(--lime-bright);
      transform: translateY(-1px);
    }

    .btn-lime {
      background: var(--lime-primary);
      color: var(--lime-dark);
      box-shadow: 0 8px 24px rgba(184, 220, 114, 0.28);
    }

    .btn-lime:hover {
      background: var(--lime-bright);
      transform: translateY(-2px);
    }

    .btn-glass {
      background: rgba(255, 255, 255, 0.08);
      backdrop-filter: blur(10px);
      color: #ffffff;
      border-color: rgba(255, 255, 255, 0.22);
    }

    .btn-glass:hover {
      background: rgba(255, 255, 255, 0.16);
      border-color: var(--lime-primary);
    }

    .hero-body {
      position: relative;
      z-index: 15;
      padding: 0.75rem 0 4.25rem 0;
    }

    .hero-kicker {
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.34em;
      text-transform: uppercase;
      color: rgba(246, 248, 245, 0.85);
      margin-bottom: 0.35rem;
      padding-left: 0.25rem;
    }

    .giant-wordmark-wrap {
      position: relative;
      user-select: none;
      margin-bottom: 1.15rem;
    }

    .giant-wordmark {
      font-size: clamp(3.3rem, 12.6vw, 10.6rem);
      font-weight: 800;
      line-height: 0.92;
      letter-spacing: 0.03em;
      text-transform: uppercase;
      background: linear-gradient(
        95deg,
        #ffffff 0%,
        #f2f6ef 42%,
        #cbe396 72%,
        #9ec663 100%
      );
      -webkit-background-clip: text;
      -webkit-text-fill-color: transparent;
      filter: drop-shadow(0 12px 30px rgba(0, 0, 0, 0.42));
      display: flex;
      align-items: center;
    }

    .hero-overlay-grid {
      display: grid;
      grid-template-columns: 1.15fr 0.85fr;
      gap: 2rem;
      align-items: end;
      margin-top: 0.75rem;
    }

    .hero-left-panel {
      max-width: 540px;
    }

    .hero-headline {
      font-size: clamp(1.35rem, 2.4vw, 1.95rem);
      font-weight: 700;
      line-height: 1.26;
      color: #ffffff;
      margin-bottom: 0.75rem;
      text-shadow: 0 2px 14px rgba(0, 0, 0, 0.45);
    }

    .hero-lead {
      font-size: 0.92rem;
      color: rgba(235, 242, 236, 0.88);
      margin-bottom: 1.45rem;
      line-height: 1.65;
      text-shadow: 0 1px 10px rgba(0, 0, 0, 0.5);
    }

    .hero-actions {
      display: flex;
      flex-wrap: wrap;
      gap: 0.75rem;
      margin-bottom: 1.65rem;
    }

    .trust-avatars-row {
      display: inline-flex;
      align-items: center;
      gap: 0.85rem;
      padding: 0.5rem 0.95rem 0.5rem 0.55rem;
      border-radius: var(--radius-pill);
      background: rgba(12, 20, 14, 0.65);
      border: 1px solid rgba(255, 255, 255, 0.14);
      backdrop-filter: blur(10px);
    }

    .avatar-stack {
      display: flex;
      align-items: center;
    }

    .avatar-dot {
      width: 32px;
      height: 32px;
      border-radius: 50%;
      border: 2px solid #132016;
      background: linear-gradient(135deg, #3b5935 0%, #84cc16 100%);
      color: #ffffff;
      font-size: 0.68rem;
      font-weight: 800;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      margin-left: -8px;
    }

    .avatar-dot:first-child {
      margin-left: 0;
    }

    .trust-text {
      font-size: 0.78rem;
      line-height: 1.3;
      color: var(--text-secondary);
    }

    .trust-text strong {
      display: block;
      color: #ffffff;
      font-size: 0.84rem;
    }

    .hero-right-panel {
      display: flex;
      flex-direction: column;
      align-items: flex-end;
      justify-content: space-between;
      gap: 1.65rem;
      text-align: right;
    }

    .script-motto {
      font-family: 'Caveat', cursive;
      font-size: clamp(1.85rem, 3vw, 2.55rem);
      font-weight: 700;
      line-height: 1.05;
      color: rgba(255, 255, 255, 0.94);
      transform: rotate(-6deg);
      text-shadow: 0 4px 18px rgba(0, 0, 0, 0.45);
      margin-right: 1rem;
    }

    .vertical-highlights {
      display: flex;
      flex-direction: column;
      gap: 0.65rem;
      align-items: flex-end;
    }

    .v-badge-item {
      display: inline-flex;
      align-items: center;
      gap: 0.6rem;
      font-size: 0.7rem;
      font-weight: 700;
      letter-spacing: 0.1em;
      text-transform: uppercase;
      color: rgba(246, 248, 245, 0.9);
      background: rgba(12, 20, 14, 0.55);
      border: 1px solid rgba(255, 255, 255, 0.12);
      padding: 0.38rem 0.8rem;
      border-radius: var(--radius-pill);
      backdrop-filter: blur(6px);
    }

    .v-badge-icon {
      width: 18px;
      height: 18px;
      border-radius: 50%;
      background: rgba(184, 220, 114, 0.22);
      color: var(--lime-primary);
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 0.65rem;
    }

    .story-play-link {
      display: inline-flex;
      align-items: center;
      gap: 0.75rem;
      font-size: 0.74rem;
      font-weight: 700;
      letter-spacing: 0.12em;
      text-transform: uppercase;
      color: #ffffff;
      padding: 0.4rem 0.5rem;
      transition: transform var(--transition);
    }

    .story-play-link:hover {
      transform: translateX(-3px);
      color: var(--lime-primary);
    }

    .play-circle {
      width: 42px;
      height: 42px;
      border-radius: 50%;
      background: rgba(255, 255, 255, 0.14);
      border: 1px solid rgba(255, 255, 255, 0.35);
      backdrop-filter: blur(8px);
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }

    /* Curved Arch Notch Divider */
    .hero-arch-divider {
      position: relative;
      z-index: 20;
      display: flex;
      flex-direction: column;
      align-items: center;
      margin-top: -1.5rem;
    }

    .arch-cap {
      width: 156px;
      height: 54px;
      background: var(--bg-void);
      border-top-left-radius: 90px;
      border-top-right-radius: 90px;
      border-top: 1px solid rgba(184, 220, 114, 0.28);
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding-top: 0.65rem;
      box-shadow: 0 -10px 25px rgba(0, 0, 0, 0.4);
    }

    .arch-sprout {
      color: var(--lime-primary);
      display: flex;
      align-items: center;
      justify-content: center;
    }

    .arch-label {
      font-size: 0.64rem;
      font-weight: 700;
      letter-spacing: 0.2em;
      text-transform: uppercase;
      color: var(--text-muted);
      margin-top: 0.2rem;
    }

    /* ========================================================================
       SECTION 2: 4 PILAR EKOSISTEM (PROPORSIONAL & TIDAK TERJEPIT)
       ======================================================================== */
    .impact-section {
      position: relative;
      padding: 1.75rem 0 4rem 0;
      background:
        radial-gradient(circle at 50% 18%, rgba(132, 204, 22, 0.14) 0%, transparent 55%),
        var(--bg-void);
      border-bottom: 1px solid var(--border-subtle);
    }

    .impact-header-row {
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      max-width: 720px;
      margin: 0 auto 2.25rem auto;
    }

    .sprout-emblem {
      position: relative;
      width: 68px;
      height: 68px;
      display: flex;
      align-items: center;
      justify-content: center;
      margin-bottom: 1rem;
    }

    .sprout-emblem::before {
      content: '';
      position: absolute;
      inset: 0;
      border-radius: 50%;
      border: 1px solid rgba(184, 220, 114, 0.28);
      background: radial-gradient(circle, rgba(163, 230, 53, 0.16) 0%, transparent 72%);
    }

    .sprout-core-mini {
      position: relative;
      z-index: 2;
      width: 44px;
      height: 44px;
      border-radius: 50%;
      background: linear-gradient(135deg, #273c22 0%, #162414 100%);
      border: 1.5px solid var(--lime-primary);
      box-shadow: 0 0 22px rgba(184, 220, 114, 0.35);
      color: var(--lime-primary);
      display: flex;
      align-items: center;
      justify-content: center;
    }

    .impact-header-row h2 {
      font-size: clamp(1.45rem, 2.5vw, 2rem);
      font-weight: 800;
      line-height: 1.24;
      color: #ffffff;
      margin-bottom: 0.6rem;
      letter-spacing: -0.02em;
    }

    .impact-header-row p {
      font-size: 0.9rem;
      color: var(--text-secondary);
      line-height: 1.6;
    }

    /* Grid 4 Kolom Lega (Masing-masing kartu mendapat lebar penuh & rapi) */
    .pillars-four-grid {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 1.25rem;
      align-items: stretch;
    }

    .pillar-visual-card {
      position: relative;
      border-radius: 22px;
      overflow: hidden;
      min-height: 255px;
      padding: 1.35rem;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      border: 1px solid var(--border-subtle);
      background-color: #16221a;
      background-size: cover;
      background-position: center;
      box-shadow: var(--shadow-sm);
      transition: transform var(--transition), border-color var(--transition), box-shadow var(--transition);
    }

    .pillar-visual-card:hover {
      transform: translateY(-5px);
      border-color: var(--border-glow);
      box-shadow: 0 18px 36px rgba(0, 0, 0, 0.5);
    }

    .pillar-visual-card::before {
      content: '';
      position: absolute;
      inset: 0;
      background: linear-gradient(
        180deg,
        rgba(10, 17, 12, 0.48) 0%,
        rgba(10, 17, 12, 0.32) 40%,
        rgba(10, 17, 12, 0.94) 100%
      );
      z-index: 1;
    }

    .pillar-bg-1 {
      background-image:
        radial-gradient(circle at top right, rgba(245, 185, 66, 0.25), transparent 60%),
        url('<?= e(BASE_URL . '/assets/img/pillar-1.jpg') ?>');
    }

    .pillar-bg-2 {
      background-image:
        radial-gradient(circle at top right, rgba(163, 230, 53, 0.25), transparent 60%),
        url('<?= e(BASE_URL . '/assets/img/pillar-2.jpg') ?>');
    }

    .pillar-bg-3 {
      background-image:
        radial-gradient(circle at top right, rgba(56, 189, 248, 0.22), transparent 60%),
        url('<?= e(BASE_URL . '/assets/img/pillar-3.jpg') ?>');
    }

    .pillar-bg-4 {
      background-image:
        radial-gradient(circle at top right, rgba(74, 222, 128, 0.25), transparent 60%),
        url('<?= e(BASE_URL . '/assets/img/pillar-4.jpg') ?>');
    }

    .pillar-card-top {
      position: relative;
      z-index: 2;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 0.5rem;
    }

    .pillar-chip {
      display: inline-flex;
      align-items: center;
      padding: 0.3rem 0.78rem;
      border-radius: var(--radius-pill);
      background: rgba(15, 23, 18, 0.72);
      border: 1px solid rgba(255, 255, 255, 0.16);
      backdrop-filter: blur(8px);
      font-size: 0.72rem;
      font-weight: 700;
      color: var(--lime-primary);
      white-space: nowrap;
    }

    .pillar-arrow-circle {
      width: 34px;
      height: 34px;
      border-radius: 50%;
      border: 1px solid rgba(255, 255, 255, 0.28);
      background: rgba(255, 255, 255, 0.08);
      color: #ffffff;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      font-size: 0.88rem;
      transition: all var(--transition);
    }

    .pillar-visual-card:hover .pillar-arrow-circle {
      background: var(--lime-primary);
      color: var(--lime-dark);
      border-color: var(--lime-primary);
    }

    .pillar-card-bottom {
      position: relative;
      z-index: 2;
      margin-top: 1.5rem;
    }

    .pillar-card-bottom h3 {
      font-size: 1.02rem;
      font-weight: 700;
      line-height: 1.32;
      color: #ffffff;
      margin-bottom: 0.45rem;
    }

    .pillar-card-bottom p {
      font-size: 0.82rem;
      line-height: 1.55;
      color: var(--text-secondary);
    }

    /* Bottom Flanking Commitments */
    .impact-bottom-bar {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 1.25rem;
      flex-wrap: wrap;
      margin-top: 2rem;
      padding-top: 1.35rem;
      border-top: 1px solid var(--border-subtle);
    }

    .commitment-badge {
      display: flex;
      align-items: center;
      gap: 0.75rem;
    }

    .commitment-num {
      font-size: 1.25rem;
      font-weight: 800;
      color: var(--lime-primary);
    }

    .commitment-label {
      font-size: 0.8rem;
      color: var(--text-secondary);
      line-height: 1.35;
    }

    /* ========================================================================
       SECTION 3: HUB INDUK KOPERASI SEKUNDER KABUPATEN GARUT
       ======================================================================== */
    .section {
      padding: 4rem 0;
    }

    .section-dark-alt {
      background: linear-gradient(180deg, #0d1510 0%, #111b15 100%);
      border-top: 1px solid var(--border-subtle);
      border-bottom: 1px solid var(--border-subtle);
    }

    .hub-card-glass {
      display: grid;
      grid-template-columns: 0.95fr 1.05fr;
      gap: 2.25rem;
      align-items: center;
      background: var(--bg-card);
      border: 1px solid var(--border-subtle);
      border-radius: var(--radius-lg);
      padding: 1.85rem;
      box-shadow: var(--shadow-lg);
      backdrop-filter: blur(12px);
    }

    .hub-media-box {
      position: relative;
      height: 340px;
      border-radius: 20px;
      overflow: hidden;
      border: 1px solid rgba(255, 255, 255, 0.14);
      background:
        radial-gradient(circle at 75% 25%, rgba(245, 185, 66, 0.32), transparent 55%),
        linear-gradient(135deg, #1b2e1e 0%, #2d4a2b 100%);
    }

    .hub-media-box img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }

    .hub-media-overlay {
      position: absolute;
      bottom: 1rem;
      left: 1rem;
      right: 1rem;
      padding: 0.85rem 1rem;
      border-radius: var(--radius-md);
      background: rgba(10, 17, 12, 0.84);
      border: 1px solid rgba(255, 255, 255, 0.14);
      backdrop-filter: blur(10px);
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 0.75rem;
    }

    .kicker-pill {
      display: inline-flex;
      align-items: center;
      gap: 0.45rem;
      padding: 0.28rem 0.8rem;
      border-radius: var(--radius-pill);
      background: rgba(184, 220, 114, 0.14);
      border: 1px solid rgba(184, 220, 114, 0.32);
      color: var(--lime-primary);
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      margin-bottom: 0.65rem;
    }

    .section-title {
      font-size: clamp(1.4rem, 2.5vw, 1.95rem);
      font-weight: 800;
      line-height: 1.24;
      color: #ffffff;
      margin-bottom: 0.5rem;
      letter-spacing: -0.02em;
    }

    .section-desc {
      font-size: 0.9rem;
      color: var(--text-secondary);
      line-height: 1.6;
    }

    .hub-spec-stack {
      display: flex;
      flex-direction: column;
      gap: 0.7rem;
      margin: 1.25rem 0 1.45rem 0;
    }

    .hub-spec-row {
      padding: 0.85rem 1rem;
      border-radius: var(--radius-md);
      background: rgba(255, 255, 255, 0.04);
      border: 1px solid var(--border-subtle);
      transition: border-color var(--transition);
    }

    .hub-spec-row:hover {
      border-color: var(--border-glow);
    }

    .hub-spec-row strong {
      display: block;
      font-size: 0.88rem;
      color: var(--lime-primary);
      margin-bottom: 0.15rem;
    }

    .hub-spec-row span {
      font-size: 0.81rem;
      color: var(--text-secondary);
    }

    /* ========================================================================
       SECTION 4: 5 KOPERASI PRIMER (1 BARIS + PAGINATION 1, 2, DST.)
       ======================================================================== */
    .section-head-center {
      max-width: 720px;
      margin: 0 auto 1.85rem auto;
      text-align: center;
    }

    .filter-bar {
      display: flex;
      justify-content: center;
      flex-wrap: wrap;
      gap: 0.6rem;
      margin-bottom: 1.85rem;
    }

    .filter-btn {
      padding: 0.52rem 1.15rem;
      border-radius: var(--radius-pill);
      border: 1px solid var(--border-subtle);
      background: rgba(255, 255, 255, 0.05);
      color: var(--text-secondary);
      font-family: inherit;
      font-size: 0.82rem;
      font-weight: 700;
      cursor: pointer;
      transition: all var(--transition);
    }

    .filter-btn.active,
    .filter-btn:hover {
      background: var(--lime-primary);
      color: var(--lime-dark);
      border-color: var(--lime-primary);
      box-shadow: 0 6px 18px rgba(184, 220, 114, 0.25);
    }

    .primers-grid {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 1.35rem;
    }

    .primer-card {
      background: var(--bg-card);
      border: 1px solid var(--border-subtle);
      border-radius: 22px;
      padding: 1.05rem;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      box-shadow: var(--shadow-sm);
      backdrop-filter: blur(10px);
      transition: transform var(--transition), border-color var(--transition), box-shadow var(--transition);
    }

    .primer-card:hover {
      transform: translateY(-4px);
      border-color: var(--border-glow);
      box-shadow: var(--shadow-lg);
    }

    .primer-media {
      position: relative;
      width: 100%;
      height: 158px;
      border-radius: 15px;
      overflow: hidden;
      margin-bottom: 0.95rem;
      background:
        radial-gradient(circle at 80% 20%, rgba(245, 185, 66, 0.28), transparent 55%),
        linear-gradient(135deg, #1d3120 0%, #365632 100%);
    }

    .primer-media img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }

    .primer-media::after {
      content: '';
      position: absolute;
      inset: 0;
      background: linear-gradient(180deg, rgba(10, 16, 12, 0.22) 0%, rgba(10, 16, 12, 0.65) 100%);
      pointer-events: none;
    }

    .primer-badges-top {
      position: absolute;
      top: 0.7rem;
      left: 0.7rem;
      right: 0.7rem;
      z-index: 2;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 0.45rem;
    }

    .badge-code {
      padding: 0.24rem 0.68rem;
      border-radius: var(--radius-pill);
      background: var(--lime-primary);
      color: var(--lime-dark);
      font-size: 0.71rem;
      font-weight: 800;
      white-space: nowrap;
    }

    .badge-district {
      padding: 0.24rem 0.68rem;
      border-radius: var(--radius-pill);
      background: rgba(10, 17, 12, 0.78);
      border: 1px solid rgba(255, 255, 255, 0.16);
      backdrop-filter: blur(6px);
      color: #ffffff;
      font-size: 0.71rem;
      font-weight: 600;
      white-space: nowrap;
    }

    .primer-inner {
      padding: 0 0.25rem;
    }

    .primer-name {
      font-size: 1.04rem;
      font-weight: 800;
      color: #ffffff;
      margin-bottom: 0.22rem;
      line-height: 1.3;
    }

    .primer-sector {
      font-size: 0.8rem;
      font-weight: 700;
      color: var(--lime-primary);
      margin-bottom: 0.55rem;
    }

    .primer-narrative {
      font-size: 0.81rem;
      color: var(--text-secondary);
      margin-bottom: 0.85rem;
      line-height: 1.52;
    }

    .primer-kpi-strip {
      display: grid;
      grid-template-columns: auto 1fr;
      gap: 0.85rem;
      padding: 0.68rem 0.85rem;
      border-radius: var(--radius-sm);
      background: rgba(255, 255, 255, 0.04);
      border: 1px solid var(--border-subtle);
      font-size: 0.77rem;
      margin-bottom: 0.9rem;
    }

    .primer-kpi-strip span {
      display: block;
      font-size: 0.69rem;
      color: var(--text-muted);
      margin-bottom: 0.1rem;
    }

    .primer-kpi-strip strong {
      color: #ffffff;
      font-weight: 700;
    }

    .cap-heading {
      font-size: 0.7rem;
      font-weight: 700;
      letter-spacing: 0.07em;
      text-transform: uppercase;
      color: var(--text-muted);
      margin-bottom: 0.45rem;
    }

    .cap-stack {
      display: flex;
      flex-direction: column;
      gap: 0.45rem;
    }

    .cap-item {
      padding: 0.58rem 0.75rem;
      border-radius: var(--radius-sm);
      background: rgba(10, 17, 12, 0.55);
      border: 1px solid var(--border-subtle);
    }

    .cap-item-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 0.5rem;
      font-size: 0.81rem;
      font-weight: 700;
      color: #ffffff;
    }

    .cap-item-sub {
      font-size: 0.74rem;
      color: var(--text-muted);
      margin-top: 0.2rem;
      line-height: 1.42;
    }

    /* Tag Pill Anti-Wrap (Tidak Terpotong / Menumpuk 2 Baris) */
    .tag-pill {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 0.24rem 0.72rem;
      border-radius: var(--radius-pill);
      font-size: 0.71rem;
      font-weight: 700;
      line-height: 1.2;
      white-space: nowrap;
      flex-shrink: 0;
    }

    .tag-raw {
      background: rgba(184, 220, 114, 0.16);
      color: var(--lime-primary);
      border: 1px solid rgba(184, 220, 114, 0.34);
    }

    .tag-proc {
      background: rgba(245, 185, 66, 0.16);
      color: var(--amber-sun);
      border: 1px solid rgba(245, 185, 66, 0.36);
    }

    .primer-footer {
      margin-top: 0.95rem;
      padding: 0.7rem 0.25rem 0.1rem 0.25rem;
      border-top: 1px dashed rgba(255, 255, 255, 0.14);
      display: flex;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 0.4rem;
      font-size: 0.73rem;
      color: var(--text-muted);
    }

    /* ========================================================================
       SECTION 5: KATALOG PASOKAN B2B TABLE + PAGINATION BAR (1, 2, 3...)
       ======================================================================== */
    .catalog-glass {
      background: var(--bg-card);
      border: 1px solid var(--border-subtle);
      border-radius: 22px;
      overflow: hidden;
      box-shadow: var(--shadow-lg);
    }

    .table-scroll {
      width: 100%;
      overflow-x: auto;
    }

    table {
      width: 100%;
      min-width: 820px;
      border-collapse: collapse;
      font-size: 0.86rem;
      text-align: left;
    }

    thead {
      background: rgba(255, 255, 255, 0.05);
      border-bottom: 1px solid var(--border-subtle);
    }

    th {
      padding: 0.95rem 1.15rem;
      font-size: 0.73rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      color: var(--lime-primary);
      white-space: nowrap;
    }

    td {
      padding: 0.95rem 1.15rem;
      border-bottom: 1px solid var(--border-subtle);
      color: var(--text-secondary);
      vertical-align: middle;
      line-height: 1.48;
    }

    .col-nowrap {
      white-space: nowrap;
    }

    tbody tr:hover {
      background: rgba(184, 220, 114, 0.05);
    }

    tbody tr:last-child td {
      border-bottom: none;
    }

    /* Pagination Bar (1, 2, 3, dst.) */
    .pagination-bar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 1rem;
      flex-wrap: wrap;
      padding: 0.95rem 1.25rem;
      background: rgba(10, 16, 12, 0.45);
      border-top: 1px solid var(--border-subtle);
    }

    .pagination-standalone {
      margin-top: 1.5rem;
      border-radius: var(--radius-md);
      border: 1px solid var(--border-subtle);
      background: var(--bg-card);
    }

    .pagination-info {
      font-size: 0.8rem;
      color: var(--text-muted);
      font-weight: 500;
    }

    .pagination-info strong {
      color: var(--text-primary);
    }

    .pagination-controls {
      display: flex;
      align-items: center;
      gap: 0.4rem;
      flex-wrap: wrap;
    }

    .page-btn {
      min-width: 36px;
      height: 36px;
      padding: 0 0.7rem;
      border-radius: var(--radius-pill);
      border: 1px solid var(--border-subtle);
      background: rgba(255, 255, 255, 0.05);
      color: var(--text-secondary);
      font-family: inherit;
      font-size: 0.82rem;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      transition: all var(--transition);
    }

    .page-btn:hover:not(:disabled) {
      border-color: var(--lime-primary);
      color: var(--lime-primary);
      background: rgba(184, 220, 114, 0.12);
    }

    .page-btn.active {
      background: var(--lime-primary);
      color: var(--lime-dark);
      border-color: var(--lime-primary);
      box-shadow: 0 4px 12px rgba(184, 220, 114, 0.25);
    }

    .page-btn:disabled {
      opacity: 0.35;
      cursor: not-allowed;
    }

    /* ========================================================================
       SECTION 6: CTA BANNER & FOOTER
       ======================================================================== */
    .cta-banner {
      position: relative;
      border-radius: 28px;
      overflow: hidden;
      padding: 2.75rem;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 2rem;
      flex-wrap: wrap;
      border: 1px solid var(--border-glow);
      background:
        radial-gradient(circle at 85% 25%, rgba(245, 185, 66, 0.28), transparent 55%),
        linear-gradient(125deg, #162619 0%, #243c24 55%, #182819 100%);
      box-shadow: var(--shadow-lg);
    }

    .cta-banner h2 {
      font-size: clamp(1.35rem, 2.4vw, 1.85rem);
      font-weight: 800;
      color: #ffffff;
      margin-bottom: 0.5rem;
      max-width: 640px;
      line-height: 1.25;
    }

    .cta-banner p {
      font-size: 0.92rem;
      color: var(--text-secondary);
      max-width: 610px;
    }

    .footer {
      border-top: 1px solid var(--border-subtle);
      padding: 2.1rem 0;
      font-size: 0.82rem;
      color: var(--text-muted);
      background: #080d0a;
    }

    .footer-inner {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 1rem;
    }

    /* ========================================================================
       SLIDE-OUT MENU DRAWER & LOGIN MODAL
       ======================================================================== */
    .drawer-backdrop,
    .modal-backdrop {
      position: fixed;
      inset: 0;
      background: rgba(5, 9, 7, 0.76);
      backdrop-filter: blur(6px);
      display: none;
      z-index: 80;
    }

    .drawer-backdrop.open {
      display: block;
    }

    .drawer-panel {
      position: fixed;
      top: 0;
      left: 0;
      bottom: 0;
      width: min(320px, 86vw);
      background: #121c15;
      border-right: 1px solid var(--border-subtle);
      padding: 1.5rem;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      z-index: 85;
    }

    .drawer-links {
      display: flex;
      flex-direction: column;
      gap: 0.5rem;
      margin-top: 1.5rem;
    }

    .drawer-links a {
      padding: 0.75rem 1rem;
      border-radius: var(--radius-sm);
      font-weight: 600;
      font-size: 0.92rem;
      color: var(--text-secondary);
      transition: all var(--transition);
    }

    .drawer-links a:hover {
      background: rgba(184, 220, 114, 0.14);
      color: var(--lime-primary);
    }

    .modal-backdrop.open {
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 1rem;
    }

    .modal-card {
      width: 100%;
      max-width: 465px;
      background: #141f18;
      border: 1px solid rgba(184, 220, 114, 0.28);
      border-radius: 24px;
      padding: 1.75rem;
      box-shadow: var(--shadow-lg);
      color: var(--text-primary);
    }

    .modal-head {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      gap: 1rem;
      margin-bottom: 1.25rem;
    }

    .form-group {
      margin-bottom: 1rem;
    }

    .form-label {
      display: block;
      font-size: 0.82rem;
      font-weight: 700;
      color: var(--text-secondary);
      margin-bottom: 0.38rem;
    }

    .form-control {
      width: 100%;
      padding: 0.68rem 0.95rem;
      border-radius: var(--radius-sm);
      border: 1px solid rgba(255, 255, 255, 0.16);
      background: rgba(10, 16, 12, 0.8);
      color: #ffffff;
      font-family: inherit;
      font-size: 0.9rem;
    }

    .form-control:focus {
      outline: none;
      border-color: var(--lime-primary);
      box-shadow: 0 0 0 3px rgba(184, 220, 114, 0.18);
    }

    .demo-accounts {
      margin-top: 1.2rem;
      padding: 0.9rem;
      border-radius: var(--radius-sm);
      background: rgba(255, 255, 255, 0.04);
      border: 1px solid var(--border-subtle);
      font-size: 0.77rem;
      color: var(--text-secondary);
    }

    .demo-pick {
      display: inline-block;
      margin-top: 0.42rem;
      margin-right: 0.35rem;
      padding: 0.28rem 0.65rem;
      border-radius: var(--radius-pill);
      background: rgba(184, 220, 114, 0.14);
      border: 1px solid rgba(184, 220, 114, 0.3);
      color: var(--lime-primary);
      font-family: inherit;
      font-size: 0.74rem;
      font-weight: 700;
      cursor: pointer;
      transition: all var(--transition);
    }

    .demo-pick:hover {
      background: var(--lime-primary);
      color: var(--lime-dark);
    }

    /* ========================================================================
       RESPONSIVE BREAKPOINTS
       ======================================================================== */
    @media (max-width: 1080px) {
      .pillars-four-grid {
        grid-template-columns: repeat(2, 1fr);
      }
      .primers-grid {
        grid-template-columns: repeat(2, 1fr);
      }
      .quick-anchors {
        display: none;
      }
    }

    @media (max-width: 880px) {
      .hero-overlay-grid {
        grid-template-columns: 1fr;
        gap: 1.75rem;
      }
      .hero-right-panel {
        align-items: flex-start;
        text-align: left;
      }
      .vertical-highlights {
        align-items: flex-start;
        flex-direction: row;
        flex-wrap: wrap;
      }
      .script-motto {
        transform: rotate(-2deg);
        margin-right: 0;
      }
      .hub-card-glass {
        grid-template-columns: 1fr;
        padding: 1.4rem;
      }
    }

    @media (max-width: 640px) {
      .nav-grid {
        grid-template-columns: auto 1fr auto;
      }
      .brand-center-sub {
        display: none;
      }
      .btn-hide-xs {
        display: none;
      }
      .pillars-four-grid {
        grid-template-columns: 1fr;
      }
      .primers-grid {
        grid-template-columns: 1fr;
      }
      .cta-banner {
        padding: 2rem 1.4rem;
      }
      .hub-media-box {
        height: 250px;
      }
    }
  </style>
</head>
<body>

  <?php if ($errorBanner !== ''): ?>
    <div class="top-notice notice-danger">
      <div class="container"><?= e($errorBanner) ?></div>
    </div>
  <?php elseif ($isRegistered): ?>
    <div class="top-notice notice-success">
      <div class="container">
        <strong>Pendaftaran Mitra Buyer Berhasil!</strong> Akun perusahaan Anda telah tercatat dan menunggu verifikasi KYB oleh Koperasi Sekunder Kabupaten Garut. Silakan masuk melalui tombol <strong>Masuk Portal</strong>.
      </div>
    </div>
  <?php elseif ($isLoggedOut): ?>
    <div class="top-notice notice-success">
      <div class="container">Anda telah keluar dari sesi portal dengan aman.</div>
    </div>
  <?php endif; ?>

  <!-- ======================================================================
       HERO STAGE
       ====================================================================== -->
  <section class="hero-stage">
    <header class="hero-nav">
      <div class="container nav-grid">
        <div class="nav-left">
          <button type="button" class="menu-trigger" aria-label="Buka Menu Navigasi" onclick="openDrawer()">
            <span></span>
            <span></span>
          </button>
          <nav class="quick-anchors" aria-label="Navigasi Cepat">
            <a href="#ekosistem">Ekosistem</a>
            <a href="#hub-induk">Hub Sekunder</a>
            <a href="#koperasi-primer">5 Primer</a>
            <a href="#katalog-pasokan">Katalog B2B</a>
          </nav>
        </div>

        <a href="<?= e(BASE_URL . '/index.php') ?>" class="brand-center">
          <span class="brand-leaf-icon" aria-hidden="true">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
              <path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/>
              <path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/>
            </svg>
          </span>
          <span class="brand-center-text">
            <span class="brand-center-title"><?= e(APP_NAME) ?></span>
            <span class="brand-center-sub">Kabupaten Garut</span>
          </span>
        </a>

        <div class="nav-right">
          <?php if ($dashboardLink !== ''): ?>
            <a href="<?= e($dashboardLink) ?>" class="btn btn-white-pill">Buka Dashboard &rarr;</a>
          <?php else: ?>
            <button type="button" class="btn btn-glass btn-hide-xs" onclick="openLoginModal()">Masuk Portal</button>
            <a href="<?= e(BASE_URL . '/register_buyer.php') ?>" class="btn btn-white-pill">Ajukan RFQ &rarr;</a>
          <?php endif; ?>
        </div>
      </div>
    </header>

    <div class="hero-body">
      <div class="container">
        <div class="hero-kicker">SUPPLY CHAIN ECOSYSTEM &bull; KABUPATEN GARUT</div>

        <div class="giant-wordmark-wrap">
          <div class="giant-wordmark">KOPSERA</div>
        </div>

        <div class="hero-overlay-grid">
          <div class="hero-left-panel">
            <h1 class="hero-headline">
              Satu Pintu Pasokan Skala Besar dari 5 Koperasi Primer Unggulan Garut
            </h1>
            <p class="hero-lead">
              <strong><?= e($sekunder['name'] ?? APP_FULL_NAME) ?></strong> mengonsolidasikan hasil panen hortikultura, ternak Domba Garut, hingga produk hilirisasi pangan siap santap dari ratusan anggota koperasi produsen dalam satu kontrak B2B terstandar.
            </p>

            <div class="hero-actions">
              <a href="<?= e(BASE_URL . '/register_buyer.php') ?>" class="btn btn-lime">
                Ajukan Kemitraan Buyer (RFQ) &rarr;
              </a>
              <a href="#koperasi-primer" class="btn btn-glass">
                Lihat Profil 5 Koperasi Primer
              </a>
            </div>

            <div class="trust-avatars-row">
              <div class="avatar-stack" aria-hidden="true">
                <span class="avatar-dot">P1</span>
                <span class="avatar-dot">P2</span>
                <span class="avatar-dot">P3</span>
                <span class="avatar-dot">P4</span>
                <span class="avatar-dot">P5</span>
              </div>
              <div class="trust-text">
                <strong><?= count($primers) ?> Koperasi Primer &bull; <?= number_format($totalMembers, 0, ',', '.') ?> Anggota</strong>
                Produsen aktif terverifikasi di Kabupaten Garut
              </div>
            </div>
          </div>

          <div class="hero-right-panel">
            <div class="script-motto">
              Pasokan Terukur,<br>Tumbuh Bersama
            </div>

            <div class="vertical-highlights">
              <div class="v-badge-item">
                <span class="v-badge-icon">&#10003;</span>
                <span><?= count($catalogList) ?> Komoditas Siap Kontrak</span>
              </div>
              <div class="v-badge-item">
                <span class="v-badge-icon">&#10003;</span>
                <span>Penguncian Harga (Price Lock)</span>
              </div>
              <div class="v-badge-item">
                <span class="v-badge-icon">&#10003;</span>
                <span>Verifikasi Mutu &amp; BAST Digital</span>
              </div>
            </div>

            <a href="#hub-induk" class="story-play-link">
              <span class="play-circle" aria-hidden="true">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor">
                  <polygon points="6 4 20 12 6 20 6 4"/>
                </svg>
              </span>
              <span>Profil Hub Sekunder</span>
            </a>
          </div>
        </div>
      </div>
    </div>

    <div class="hero-arch-divider">
      <div class="arch-cap">
        <span class="arch-sprout" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M7 20h10"/>
            <path d="M10 20c5.5-2.5.8-6.4 3-10"/>
            <path d="M9.5 9.4c1.1.8 1.8 2.2 2.3 3.7-2 .4-3.5.4-4.8-.3-1.2-.6-2.3-1.9-3-4.2 2.8-.5 4.4 0 5.5.8z"/>
            <path d="M14.1 6a7 7 0 0 0-1.1 4c1.9-.1 3.3-.6 4.3-1.4 1-1 1.6-2.3 1.7-4.6-2.7.1-4 1-4.9 2z"/>
          </svg>
        </span>
        <span class="arch-label">Ekosistem Kami</span>
      </div>
    </div>
  </section>

  <!-- ======================================================================
       SECTION 2: 4 PILAR EKOSISTEM (GRID 4 KOLOM RAPI & PROPORSIONAL)
       ====================================================================== -->
  <section id="ekosistem" class="impact-section">
    <div class="container">
      <div class="impact-header-row">
        <div class="sprout-emblem" aria-hidden="true">
          <span class="sprout-core-mini">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M7 20h10"/>
              <path d="M10 20c5.5-2.5.8-6.4 3-10"/>
              <path d="M9.5 9.4c1.1.8 1.8 2.2 2.3 3.7-2 .4-3.5.4-4.8-.3-1.2-.6-2.3-1.9-3-4.2 2.8-.5 4.4 0 5.5.8z"/>
              <path d="M14.1 6a7 7 0 0 0-1.1 4c1.9-.1 3.3-.6 4.3-1.4 1-1 1.6-2.3 1.7-4.6-2.7.1-4 1-4.9 2z"/>
            </svg>
          </span>
        </div>
        <h2>Infrastruktur Rantai Pasok Terintegrasi dari Hulu ke Industri.</h2>
        <p>
          Menghilangkan rantai perantara berlapis dengan tata kelola koperasi modern yang transparan, terukur, dan siap memenuhi standar pengadaan Horeca, ritel modern, hingga industri pangan.
        </p>
      </div>

      <div class="pillars-four-grid">
        <!-- Pillar 01 -->
        <article class="pillar-visual-card pillar-bg-1">
          <div class="pillar-card-top">
            <span class="pillar-chip">01 &bull; Konsolidasi</span>
            <a href="#koperasi-primer" class="pillar-arrow-circle" aria-label="Lihat Koperasi Primer">&rarr;</a>
          </div>
          <div class="pillar-card-bottom">
            <h3>Kapasitas Pasokan Skala Besar</h3>
            <p>Gabungan produksi 5 koperasi primer lintas kecamatan (Cisurupan, Sukaresmi, Pasirwangi) menjamin kontinuitas suplai tanpa kekosongan stok.</p>
          </div>
        </article>

        <!-- Pillar 02 -->
        <article class="pillar-visual-card pillar-bg-2">
          <div class="pillar-card-top">
            <span class="pillar-chip">02 &bull; Kepastian</span>
            <a href="#katalog-pasokan" class="pillar-arrow-circle" aria-label="Lihat Katalog Pasokan">&rarr;</a>
          </div>
          <div class="pillar-card-bottom">
            <h3>Harga Terkunci &amp; Transparan</h3>
            <p>Skema pembelian Putus maupun Kontrak Berkala dengan harga yang dikunci di awal kesepakatan dan bebas biaya tersembunyi.</p>
          </div>
        </article>

        <!-- Pillar 03 -->
        <article class="pillar-visual-card pillar-bg-3">
          <div class="pillar-card-top">
            <span class="pillar-chip">03 &bull; Standar Mutu</span>
            <a href="#hub-induk" class="pillar-arrow-circle" aria-label="Lihat Tata Kelola Hub">&rarr;</a>
          </div>
          <div class="pillar-card-bottom">
            <h3>Quality Control &amp; Failover H-2</h3>
            <p>Sistem pemantauan kesiapan H-2 (48 jam sebelum kirim) dengan pengalihan otomatis ke koperasi cadangan jika terjadi kendala lapangan.</p>
          </div>
        </article>

        <!-- Pillar 04 -->
        <article class="pillar-visual-card pillar-bg-4">
          <div class="pillar-card-top">
            <span class="pillar-chip">04 &bull; Fleksibilitas</span>
            <a href="<?= e(BASE_URL . '/register_buyer.php') ?>" class="pillar-arrow-circle" aria-label="Daftar Mitra Buyer">&rarr;</a>
          </div>
          <div class="pillar-card-bottom">
            <h3>Dukungan DP maupun TOP B2B</h3>
            <p>Mitra perusahaan terverifikasi KYB dapat memilih pembayaran uang muka (CBD/DP) atau fasilitas Term of Payment (TOP) sesuai plafon kredit.</p>
          </div>
        </article>
      </div>

      <div class="impact-bottom-bar">
        <div class="commitment-badge">
          <span class="commitment-num">100%</span>
          <span class="commitment-label">
            Transparansi HPP Produsen &amp;<br>Berita Acara Serah Terima Digital
          </span>
        </div>
        <div class="commitment-badge">
          <span class="commitment-num">B2B</span>
          <span class="commitment-label">
            Kemitraan Terstandar untuk Horeca,<br>Ritel Modern &amp; Industri Pangan
          </span>
        </div>
      </div>
    </div>
  </section>

  <!-- ======================================================================
       SECTION 3: HUB INDUK KOPERASI SEKUNDER KABUPATEN GARUT
       ====================================================================== -->
  <section id="hub-induk" class="section section-dark-alt">
    <div class="container">
      <div class="hub-card-glass">
        <div class="hub-media-box">
          <img
            src="<?= e(BASE_URL . '/assets/img/hub-sekunder.jpg') ?>"
            alt="<?= e($sekunder['name'] ?? APP_FULL_NAME) ?>"
            onerror="this.style.display='none'">
          <div class="hub-media-overlay">
            <div>
              <div style="font-size: 0.72rem; color: var(--lime-primary); font-weight: 700;">STATUS LEGALITAS</div>
              <div style="font-size: 0.85rem; color: #ffffff; font-weight: 700;">
                <?= e($sekunder['legal_doc_number'] ?? 'Terdaftar Resmi') ?>
              </div>
            </div>
            <span class="badge-code">HUB GARUT</span>
          </div>
        </div>

        <div>
          <span class="kicker-pill">Hub Induk Kabupaten Garut</span>
          <h2 class="section-title"><?= e($sekunder['name'] ?? APP_FULL_NAME) ?></h2>
          <p class="section-desc">
            <?= e($sekunder['address'] ?? 'Kabupaten Garut, Jawa Barat') ?>
          </p>

          <div class="hub-spec-stack">
            <div class="hub-spec-row">
              <strong>Kontrak Satu Pintu (Single-Point B2B)</strong>
              <span>Buyer cukup berkontrak dengan Koperasi Sekunder; pemenuhan volume dibagi otomatis ke 5 Koperasi Primer sesuai kapasitas.</span>
            </div>
            <div class="hub-spec-row">
              <strong>Penguncian Harga Kontrak (Price Lock)</strong>
              <span>Melindungi anggaran pengadaan Buyer dari fluktuasi harga musiman sekaligus menjaga HPP adil di tingkat produsen.</span>
            </div>
            <div class="hub-spec-row">
              <strong>Verifikasi Mutu &amp; BAST Digital</strong>
              <span>Setiap pengiriman melalui penimbangan resmi, pengecekan grade, dan Berita Acara Serah Terima (BAST) terverifikasi.</span>
            </div>
          </div>

          <div style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
            <a href="<?= e(BASE_URL . '/register_buyer.php') ?>" class="btn btn-lime">Mulai Pengajuan RFQ &rarr;</a>
            <button type="button" class="btn btn-glass" onclick="openLoginModal()">Masuk Portal Anggota</button>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- ======================================================================
       SECTION 4: 5 KOPERASI PRIMER (1 BARIS + PAGINATION 1, 2, DST.)
       ====================================================================== -->
  <section id="koperasi-primer" class="section">
    <div class="container">
      <div class="section-head-center">
        <span class="kicker-pill">Jaringan Produsen Utama</span>
        <h2 class="section-title">5 Koperasi Primer Anggota Kopsera Kabupaten Garut</h2>
        <p class="section-desc">
          Setiap Koperasi Primer memiliki spesialisasi sektor produksi unggulan di wilayah Kabupaten Garut, lengkap dengan pencatatan batch panen dan standar mutu masing-masing.
        </p>
      </div>

      <div class="filter-bar" role="tablist" aria-label="Filter Koperasi Primer">
        <button type="button" class="filter-btn active" data-filter="all" onclick="filterPrimers('all', this)">Semua Koperasi Primer (<?= count($primers) ?>)</button>
        <button type="button" class="filter-btn" data-filter="raw" onclick="filterPrimers('raw', this)">Komoditas Mentah &amp; Ternak</button>
        <button type="button" class="filter-btn" data-filter="processed" onclick="filterPrimers('processed', this)">Produk Olahan &amp; Hilirisasi</button>
      </div>

      <div class="primers-grid" id="primersGrid">
        <?php foreach ($primers as $pr): ?>
          <?php
            $pid = (int) $pr['id'];
            $code = (string) $pr['coop_code'];
            $meta = $primerSpotlightMeta[$code] ?? [
                'sector'   => 'Agribisnis & Produk Pangan Regional Garut',
                'strength' => 'Kualitas Terstandar & Siap Kontrak',
                'image'    => 'primer-1.jpg',
            ];
            $caps = $capsByPrimer[$pid] ?? [];
            $isRaw = !empty($hasRawByPrimer[$pid]);
            $isProc = !empty($hasProcessedByPrimer[$pid]);
            $filterTags = trim(($isRaw ? 'raw ' : '') . ($isProc ? 'processed' : ''));
            if ($filterTags === '') {
                $filterTags = 'raw processed';
            }
          ?>
          <article class="primer-card" data-categories="<?= e($filterTags) ?>">
            <div>
              <div class="primer-media">
                <img
                  src="<?= e(BASE_URL . '/assets/img/' . $meta['image']) ?>"
                  alt="<?= e($pr['name']) ?>"
                  onerror="this.style.display='none'">
                <div class="primer-badges-top">
                  <span class="badge-code"><?= e($code) ?></span>
                  <span class="badge-district">Kec. <?= e($pr['district']) ?>, <?= e($pr['regency']) ?></span>
                </div>
              </div>

              <div class="primer-inner">
                <h3 class="primer-name"><?= e($pr['name']) ?></h3>
                <div class="primer-sector"><?= e($meta['sector']) ?></div>
                <p class="primer-narrative"><?= e($pr['profile_narrative'] ?: 'Koperasi produsen terverifikasi di Kabupaten Garut.') ?></p>

                <div class="primer-kpi-strip">
                  <div>
                    <span>Anggota Produsen</span>
                    <strong><?= number_format((int) $pr['member_count'], 0, ',', '.') ?> Anggota</strong>
                  </div>
                  <div>
                    <span>Fokus &amp; Keunggulan</span>
                    <strong><?= e($meta['strength']) ?></strong>
                  </div>
                </div>

                <div class="cap-heading">Komoditas &amp; Produk yang Disediakan:</div>
                <div class="cap-stack">
                  <?php if (empty($caps)): ?>
                    <div class="cap-item">
                      <div class="cap-item-top">Kapasitas Produksi Terdaftar di Katalog Sekunder</div>
                    </div>
                  <?php else: ?>
                    <?php foreach ($caps as $cp): ?>
                      <div class="cap-item">
                        <div class="cap-item-top">
                          <span><?= e($cp['product_name']) ?></span>
                          <span class="tag-pill <?= $cp['category_type'] === 'RAW_COMMODITY' ? 'tag-raw' : 'tag-proc' ?>">
                            <?= $cp['category_type'] === 'RAW_COMMODITY' ? 'Bahan Mentah' : 'Produk Olahan' ?>
                          </span>
                        </div>
                        <div class="cap-item-sub">
                          Mutu: <?= e($cp['grade_available']) ?> &bull; Kapasitas: <?= e($cp['supply_capacity_text']) ?>
                          <?php if (!empty($cp['packaging_variants'])): ?>
                            &bull; Kemasan: <?= e($cp['packaging_variants']) ?>
                          <?php endif; ?>
                          <?php if (!empty($cp['permits_certifications']) && $cp['permits_certifications'] !== '-'): ?>
                            &bull; Legalitas: <?= e($cp['permits_certifications']) ?>
                          <?php endif; ?>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </div>
              </div>
            </div>

            <div class="primer-footer">
              <span>NIB: <?= e($pr['nib']) ?></span>
              <span>Kontak: <?= e($pr['contact_phones']) ?></span>
            </div>
          </article>
        <?php endforeach; ?>
      </div>

      <!-- Pagination Koperasi Primer (1, 2, dst.) -->
      <div class="pagination-bar pagination-standalone" id="primerPaginationBar">
        <div class="pagination-info" id="primerPaginationInfo"></div>
        <div class="pagination-controls" id="primerPaginationControls"></div>
      </div>
    </div>
  </section>

  <!-- ======================================================================
       SECTION 5: KATALOG PRODUK SIAP KONTRAK B2B (RAPI + PAGINATION 1, 2, 3...)
       ====================================================================== -->
  <section id="katalog-pasokan" class="section section-dark-alt">
    <div class="container">
      <div class="section-head-center">
        <span class="kicker-pill">Katalog Pasokan B2B</span>
        <h2 class="section-title">Daftar Komoditas Mentah &amp; Produk Olahan Siap Kontrak</h2>
        <p class="section-desc">
          Seluruh komoditas dan produk hilirisasi di bawah ini tersedia untuk pemesanan sistem putus maupun kontrak pasokan berkala melalui Koperasi Sekunder Kabupaten Garut.
        </p>
      </div>

      <div class="catalog-glass">
        <div class="table-scroll">
          <table>
            <thead>
              <tr>
                <th style="width: 30%;">Kode SKU &amp; Nama Item</th>
                <th style="width: 15%;">Kategori</th>
                <th style="width: 23%;">Opsi Grade / Varian</th>
                <th style="width: 18%;">Sertifikasi / Standar</th>
                <th style="width: 14%;">Kesiapan Jaringan</th>
              </tr>
            </thead>
            <tbody id="catalogTableBody">
              <?php foreach ($catalogList as $item): ?>
                <tr>
                  <td>
                    <strong style="color: #ffffff;"><?= e($item['name']) ?></strong><br>
                    <small style="color: var(--text-muted);"><?= e($item['sku']) ?> &bull; Satuan: <?= e($item['unit']) ?></small>
                  </td>
                  <td class="col-nowrap">
                    <span class="tag-pill <?= $item['category_type'] === 'RAW_COMMODITY' ? 'tag-raw' : 'tag-proc' ?>">
                      <?= $item['category_type'] === 'RAW_COMMODITY' ? 'Bahan Mentah' : 'Produk Olahan' ?>
                    </span>
                  </td>
                  <td><?= e($item['grade_options']) ?></td>
                  <td><?= e($item['permits'] ?: 'Standar Mutu Kopsera') ?></td>
                  <td class="col-nowrap">
                    <strong style="color: var(--lime-primary);"><?= (int) $item['supplier_count'] ?> Koperasi Primer</strong>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <!-- Pagination Katalog Komoditas (1, 2, 3, dst.) -->
        <div class="pagination-bar" id="catalogPaginationBar">
          <div class="pagination-info" id="catalogPaginationInfo"></div>
          <div class="pagination-controls" id="catalogPaginationControls"></div>
        </div>
      </div>
    </div>
  </section>

  <!-- ======================================================================
       SECTION 6: CTA KEMITRAAN B2B & FOOTER
       ====================================================================== -->
  <section id="kemitraan" class="section">
    <div class="container">
      <div class="cta-banner">
        <div>
          <h2>Siap Mengamankan Pasokan Komoditas &amp; Olahan Garut untuk Bisnis Anda?</h2>
          <p>
            Daftarkan perusahaan Anda untuk verifikasi KYB, ajukan permintaan harga (RFQ), dan nikmati pasokan terjamin langsung dari jaringan 5 Koperasi Primer Kabupaten Garut.
          </p>
        </div>
        <div style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
          <a href="<?= e(BASE_URL . '/register_buyer.php') ?>" class="btn btn-lime">Registrasi Mitra Buyer B2B &rarr;</a>
          <button type="button" class="btn btn-glass" onclick="openLoginModal()">Masuk Akun Terdaftar</button>
        </div>
      </div>
    </div>
  </section>

  <footer class="footer">
    <div class="container footer-inner">
      <div>
        <strong style="color: #ffffff;"><?= e($sekunder['name'] ?? APP_FULL_NAME) ?></strong> &mdash; <?= e($sekunder['address'] ?? 'Kabupaten Garut, Jawa Barat') ?>.
      </div>
      <div>
        Portal Konsolidasi Rantai Pasok Koperasi Sekunder, 5 Koperasi Primer &amp; Mitra Buyer B2B.
      </div>
    </div>
  </footer>

  <!-- ======================================================================
       SLIDE-OUT NAVIGATION DRAWER
       ====================================================================== -->
  <div id="navDrawer" class="drawer-backdrop" onclick="closeDrawerOnBackdrop(event)">
    <aside class="drawer-panel" aria-label="Menu Navigasi Portal">
      <div>
        <div style="display: flex; justify-content: space-between; align-items: center;">
          <strong style="font-size: 1.05rem; letter-spacing: 0.04em; color: var(--lime-primary);"><?= e(APP_NAME) ?> GARUT</strong>
          <button type="button" class="btn btn-glass" style="padding: 0.35rem 0.75rem; font-size: 0.76rem;" onclick="closeDrawer()">Tutup</button>
        </div>
        <nav class="drawer-links">
          <a href="#ekosistem" onclick="closeDrawer()">01. 4 Pilar Ekosistem</a>
          <a href="#hub-induk" onclick="closeDrawer()">02. Profil Hub Sekunder</a>
          <a href="#koperasi-primer" onclick="closeDrawer()">03. 5 Koperasi Primer</a>
          <a href="#katalog-pasokan" onclick="closeDrawer()">04. Katalog Komoditas B2B</a>
          <a href="#kemitraan" onclick="closeDrawer()">05. Pengajuan Kemitraan</a>
        </nav>
      </div>

      <div style="display: flex; flex-direction: column; gap: 0.6rem;">
        <?php if ($dashboardLink !== ''): ?>
          <a href="<?= e($dashboardLink) ?>" class="btn btn-lime" style="width: 100%;">Buka Dashboard Saya &rarr;</a>
        <?php else: ?>
          <button type="button" class="btn btn-lime" style="width: 100%;" onclick="closeDrawer(); openLoginModal();">Masuk Portal</button>
          <a href="<?= e(BASE_URL . '/register_buyer.php') ?>" class="btn btn-glass" style="width: 100%;">Daftar Mitra Buyer</a>
        <?php endif; ?>
      </div>
    </aside>
  </div>

  <!-- ======================================================================
       MODAL LOGIN PORTAL
       ====================================================================== -->
  <div id="loginModal" class="modal-backdrop <?= $errorBanner !== '' ? 'open' : '' ?>">
    <div class="modal-card">
      <div class="modal-head">
        <div>
          <h3 style="font-size: 1.1rem; font-weight: 800; color: #ffffff;">Masuk Portal <?= e(APP_NAME) ?></h3>
          <p style="font-size: 0.78rem; color: var(--text-muted);">Akses khusus Koperasi Sekunder, Koperasi Primer &amp; Buyer B2B</p>
        </div>
        <button type="button" class="btn btn-glass" style="padding: 0.38rem 0.75rem; font-size: 0.78rem;" onclick="closeLoginModal()">Tutup</button>
      </div>

      <form method="POST" action="<?= e(BASE_URL . '/actions/auth_login.php') ?>">
        <?= csrfField() ?>

        <div class="form-group">
          <label class="form-label" for="login_email">Alamat Email Terdaftar</label>
          <input type="email" name="email" id="login_email" class="form-control" required placeholder="nama@perusahaan-atau-koperasi.id">
        </div>

        <div class="form-group">
          <label class="form-label" for="login_password">Kata Sandi</label>
          <input type="password" name="password" id="login_password" class="form-control" required placeholder="Masukkan kata sandi">
        </div>

        <button type="submit" class="btn btn-lime" style="width: 100%;">Masuk ke Dashboard &rarr;</button>
      </form>

      <div class="demo-accounts">
        <strong>Akses Cepat Akun Pengujian (Password: <code>password</code>):</strong><br>
        <button type="button" class="demo-pick" onclick="fillDemoLogin('sekunder@kopseragarut.id')">Admin Sekunder</button>
        <button type="button" class="demo-pick" onclick="fillDemoLogin('kop.pcb2024@gmail.com')">Primer 1 (Cisurupan)</button>
        <button type="button" class="demo-pick" onclick="fillDemoLogin('mulusrahayusukaresmi@gmail.com')">Primer 2 (Sukaresmi)</button>
        <button type="button" class="demo-pick" onclick="fillDemoLogin('Krrm354@gmail.com')">Primer 3 (Rasana)</button>
        <button type="button" class="demo-pick" onclick="fillDemoLogin('Peternakcikalmaju@gmail.com')">Primer 4 (Cikal Maju)</button>
        <button type="button" class="demo-pick" onclick="fillDemoLogin('hortiagromakmur@gmail.com')">Primer 5 (Horti Agro)</button>
      </div>
    </div>
  </div>

  <script>
    function openDrawer() {
      document.getElementById('navDrawer').classList.add('open');
    }

    function closeDrawer() {
      document.getElementById('navDrawer').classList.remove('open');
    }

    function closeDrawerOnBackdrop(e) {
      if (e.target.id === 'navDrawer') {
        closeDrawer();
      }
    }

    function openLoginModal() {
      document.getElementById('loginModal').classList.add('open');
    }

    function closeLoginModal() {
      document.getElementById('loginModal').classList.remove('open');
    }

    function fillDemoLogin(email) {
      document.getElementById('login_email').value = email;
      document.getElementById('login_password').value = 'password';
    }

    // Helper pembuat tombol nomor halaman (1, 2, 3, dst.)
    function buildPaginationControls(containerEl, currentPage, totalPages, onPageChange) {
      containerEl.innerHTML = '';
      if (totalPages <= 1) return;

      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'page-btn';
      prevBtn.innerHTML = '&lsaquo;';
      prevBtn.title = 'Halaman Sebelumnya';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', () => onPageChange(currentPage - 1));
      containerEl.appendChild(prevBtn);

      for (let i = 1; i <= totalPages; i++) {
        const numBtn = document.createElement('button');
        numBtn.type = 'button';
        numBtn.className = 'page-btn' + (i === currentPage ? ' active' : '');
        numBtn.textContent = String(i);
        numBtn.addEventListener('click', () => onPageChange(i));
        containerEl.appendChild(numBtn);
      }

      const nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'page-btn';
      nextBtn.innerHTML = '&rsaquo;';
      nextBtn.title = 'Halaman Berikutnya';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', () => onPageChange(currentPage + 1));
      containerEl.appendChild(nextBtn);
    }

    // 1. Filter + Pagination Kartu Koperasi Primer (3 Kartu per Halaman -> 1 Baris Rapi)
    const PRIMERS_PER_PAGE = 3;
    let currentPrimerFilter = 'all';
    let currentPrimerPage = 1;

    function renderPrimers() {
      const allCards = Array.from(document.querySelectorAll('#primersGrid .primer-card'));
      const matched = allCards.filter(card => {
        const cats = card.getAttribute('data-categories') || '';
        return currentPrimerFilter === 'all' || cats.indexOf(currentPrimerFilter) !== -1;
      });

      const total = matched.length;
      const totalPages = Math.max(1, Math.ceil(total / PRIMERS_PER_PAGE));
      if (currentPrimerPage > totalPages) currentPrimerPage = totalPages;

      const startIdx = (currentPrimerPage - 1) * PRIMERS_PER_PAGE;
      const endIdx = startIdx + PRIMERS_PER_PAGE;

      allCards.forEach(card => {
        card.style.display = 'none';
      });

      matched.slice(startIdx, endIdx).forEach(card => {
        card.style.display = 'flex';
      });

      const bar = document.getElementById('primerPaginationBar');
      const info = document.getElementById('primerPaginationInfo');
      const controls = document.getElementById('primerPaginationControls');

      if (total <= PRIMERS_PER_PAGE) {
        bar.style.display = 'none';
      } else {
        bar.style.display = 'flex';
        const showFrom = startIdx + 1;
        const showTo = Math.min(endIdx, total);
        info.innerHTML = `Menampilkan <strong>${showFrom}&ndash;${showTo}</strong> dari <strong>${total}</strong> Koperasi Primer (Halaman <strong>${currentPrimerPage}</strong> dari ${totalPages})`;
        buildPaginationControls(controls, currentPrimerPage, totalPages, (newPage) => {
          currentPrimerPage = newPage;
          renderPrimers();
        });
      }
    }

    function filterPrimers(category, btnEl) {
      document.querySelectorAll('.filter-btn').forEach(btn => btn.classList.remove('active'));
      btnEl.classList.add('active');
      currentPrimerFilter = category;
      currentPrimerPage = 1;
      renderPrimers();
    }

    // 2. Pagination Tabel Katalog Komoditas (4 Baris per Halaman -> Ringkas & Tidak Panjang ke Bawah)
    const CATALOG_PER_PAGE = 4;
    let currentCatalogPage = 1;

    function renderCatalogTable() {
      const rows = Array.from(document.querySelectorAll('#catalogTableBody tr'));
      const total = rows.length;
      const totalPages = Math.max(1, Math.ceil(total / CATALOG_PER_PAGE));
      if (currentCatalogPage > totalPages) currentCatalogPage = totalPages;

      const startIdx = (currentCatalogPage - 1) * CATALOG_PER_PAGE;
      const endIdx = startIdx + CATALOG_PER_PAGE;

      rows.forEach((row, idx) => {
        row.style.display = (idx >= startIdx && idx < endIdx) ? '' : 'none';
      });

      const bar = document.getElementById('catalogPaginationBar');
      const info = document.getElementById('catalogPaginationInfo');
      const controls = document.getElementById('catalogPaginationControls');

      if (total === 0) {
        bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      const showFrom = startIdx + 1;
      const showTo = Math.min(endIdx, total);
      info.innerHTML = `Menampilkan <strong>${showFrom}&ndash;${showTo}</strong> dari <strong>${total}</strong> komoditas (Halaman <strong>${currentCatalogPage}</strong> dari ${totalPages})`;

      buildPaginationControls(controls, currentCatalogPage, totalPages, (newPage) => {
        currentCatalogPage = newPage;
        renderCatalogTable();
      });
    }

    document.addEventListener('DOMContentLoaded', function () {
      renderPrimers();
      renderCatalogTable();
    });

    document.getElementById('loginModal').addEventListener('click', function (e) {
      if (e.target === this) {
        closeLoginModal();
      }
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        closeLoginModal();
        closeDrawer();
      }
    });
  </script>
</body>
</html>