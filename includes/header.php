<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('403 Forbidden - Direct access is not allowed.');
}

require_once __DIR__ . '/auth_guard.php';

// Pastikan halaman pemanggil sudah menjalankan requireAuth() sebelum memuat header.php
if (!isset($currentUser) || !is_array($currentUser)) {
    http_response_code(500);
    exit('Internal Layout Error: $currentUser belum diinisialisasi oleh auth_guard.php.');
}

$resolvedPageTitle = $pageTitle ?? 'Dashboard';
$csrfToken = generateCsrfToken();

// Indikator status cepat di Topbar sesuai role
$topbarStatusBadge = '';
if ($currentUser['role'] === ROLE_SEKUNDER) {
    $verifiedPrimers = getVerifiedPrimerCount(getDB());
    $isReady = $verifiedPrimers >= MIN_VERIFIED_PRIMERS;
    $badgeClass = $isReady ? 'badge-success' : 'badge-danger';
    $topbarStatusBadge = '<span class="badge ' . $badgeClass . '">Jaringan Primer: ' . $verifiedPrimers . '/' . MIN_VERIFIED_PRIMERS . ' Terverifikasi</span>';
} elseif ($currentUser['role'] === ROLE_PRIMER) {
    $score = (float) ($currentUser['reliability_score'] ?? 100);
    $scoreClass = $score >= RELIABILITY_MIN_SCORE ? 'badge-success' : 'badge-warning';
    $topbarStatusBadge = '<span class="badge ' . $scoreClass . '">Skor Reputasi: ' . number_format($score, 0) . '/100</span>';
    if (empty($currentUser['bank_account_number'])) {
        $topbarStatusBadge .= ' <span class="badge badge-warning">Rekening Kliring Belum Diisi</span>';
    }
} elseif ($currentUser['role'] === ROLE_BUYER) {
    if (($currentUser['buyer_status'] ?? '') === 'VERIFIED') {
        $tierLabel = ($currentUser['buyer_tier'] === 'TIER_2_TOP')
            ? 'Tier 2 (TOP ' . (int) $currentUser['top_days'] . ' Hari)'
            : 'Tier 1 (DP Min. ' . number_format((float) $currentUser['min_dp_pct'], 0) . '%)';
        $topbarStatusBadge = '<span class="badge badge-info">' . e($tierLabel) . '</span>';
    } else {
        $topbarStatusBadge = '<span class="badge badge-warning">Status KYB: Menunggu Verifikasi Sekunder</span>';
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e($csrfToken) ?>">
  <title><?= e($resolvedPageTitle) ?> — <?= e(APP_NAME) ?> <?= e(APP_REGENCY) ?></title>
  <link rel="stylesheet" href="<?= e(BASE_URL . '/assets/css/global.css') ?>">
  <script src="<?= e(BASE_URL . '/assets/js/global.js') ?>"></script>
</head>
<body>
<div class="app-shell">
  <?php require __DIR__ . '/sidebar.php'; ?>

  <div class="main-wrapper">
    <header class="topbar">
      <div class="topbar-left">
        <button type="button" id="mobileMenuBtn" class="mobile-menu-btn" aria-label="Buka Menu">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <line x1="3" y1="6" x2="21" y2="6"></line>
            <line x1="3" y1="12" x2="21" y2="12"></line>
            <line x1="3" y1="18" x2="21" y2="18"></line>
          </svg>
        </button>
        <h1 class="page-heading"><?= e($resolvedPageTitle) ?></h1>
      </div>

      <div class="topbar-right">
        <?= $topbarStatusBadge ?>
        <div class="user-pill">
          <span><?= e($currentUser['full_name']) ?></span>
        </div>
      </div>
    </header>

    <main class="main-content">