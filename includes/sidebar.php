<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('403 Forbidden - Direct access is not allowed.');
}

$currentScript = basename($_SERVER['PHP_SELF'] ?? '');
$role = $currentUser['role'] ?? '';

$menuGroups = [];
$roleBadgeText = '';
$entityDisplayName = '';

if ($role === ROLE_SEKUNDER) {
    $roleBadgeText = 'Operator Pusat (Sekunder)';
    $entityDisplayName = $currentUser['coop_name'] ?? APP_FULL_NAME;
    $menuGroups = [
        'Utama' => [
            ['file' => 'dashboard.php', 'label' => 'Command Center', 'url' => BASE_URL . '/sekunder/dashboard.php'],
            ['file' => 'primers.php', 'label' => 'Jaringan 5 Primer Garut', 'url' => BASE_URL . '/sekunder/primers.php'],
            ['file' => 'buyers.php', 'label' => 'Verifikasi & Tier Buyer', 'url' => BASE_URL . '/sekunder/buyers.php'],
            ['file' => 'catalog.php', 'label' => 'Katalog & Harga API', 'url' => BASE_URL . '/sekunder/catalog.php'],
        ],
        'Operasional Rantai Pasok' => [
            ['file' => 'rfq_contracts.php', 'label' => 'RFQ & Kontrak Buyer', 'url' => BASE_URL . '/sekunder/rfq_contracts.php'],
            ['file' => 'demand_tickets.php', 'label' => 'Tiket & Moderasi Alokasi', 'url' => BASE_URL . '/sekunder/demand_tickets.php'],
            ['file' => 'supply_offers.php', 'label' => 'Pengajuan Suplai Primer', 'url' => BASE_URL . '/sekunder/supply_offers.php'],
            ['file' => 'qc_bast.php', 'label' => 'QC Lot & BAST', 'url' => BASE_URL . '/sekunder/qc_bast.php'],
        ],
        'Keuangan & Tata Kelola' => [
            ['file' => 'settlement.php', 'label' => 'Invoice & Split-Ledger', 'url' => BASE_URL . '/sekunder/settlement.php'],
            ['file' => 'audit_logs.php', 'label' => 'Log Audit Intervensi', 'url' => BASE_URL . '/sekunder/audit_logs.php'],
        ],
    ];
} elseif ($role === ROLE_PRIMER) {
    $roleBadgeText = 'Koperasi Primer (' . ($currentUser['coop_code'] ?? '') . ')';
    $entityDisplayName = $currentUser['coop_name'] ?? 'Koperasi Primer';
    $menuGroups = [
        'Ringkasan' => [
            ['file' => 'dashboard.php', 'label' => 'Dashboard Primer', 'url' => BASE_URL . '/primer/dashboard.php'],
            ['file' => 'capabilities.php', 'label' => 'Profil & Kapabilitas Usaha', 'url' => BASE_URL . '/primer/capabilities.php'],
            ['file' => 'inventory_batches.php', 'label' => 'Stok Anggota & Batch HPP', 'url' => BASE_URL . '/primer/inventory_batches.php'],
        ],
        'Pasar & Pengiriman' => [
            ['file' => 'market_tickets.php', 'label' => 'Tiket Permintaan & Diskusi', 'url' => BASE_URL . '/primer/market_tickets.php'],
            ['file' => 'supply_push.php', 'label' => 'Ajukan Kapasitas Suplai', 'url' => BASE_URL . '/primer/supply_push.php'],
            ['file' => 'deliveries.php', 'label' => 'H-2 Check-In & Surat Jalan', 'url' => BASE_URL . '/primer/deliveries.php'],
            ['file' => 'payouts.php', 'label' => 'Hasil QC & Pencairan Dana', 'url' => BASE_URL . '/primer/payouts.php'],
        ],
    ];
} elseif ($role === ROLE_BUYER) {
    $roleBadgeText = 'Buyer Korporat (' . ($currentUser['buyer_masked_code'] ?? '') . ')';
    $entityDisplayName = $currentUser['buyer_company_name'] ?? 'Perusahaan Mitra';
    $menuGroups = [
        'Pengadaan B2B' => [
            ['file' => 'dashboard.php', 'label' => 'Ringkasan Akun & Plafon', 'url' => BASE_URL . '/buyer/dashboard.php'],
            ['file' => 'create_rfq.php', 'label' => 'Ajukan Permintaan (RFQ)', 'url' => BASE_URL . '/buyer/create_rfq.php'],
            ['file' => 'contracts.php', 'label' => 'Kontrak & Penerimaan BAST', 'url' => BASE_URL . '/buyer/contracts.php'],
            ['file' => 'invoices.php', 'label' => 'Tagihan & Pembayaran', 'url' => BASE_URL . '/buyer/invoices.php'],
        ],
    ];
}
?>
<div id="sidebarOverlay" class="sidebar-overlay"></div>
<aside id="appSidebar" class="sidebar">
  <div class="sidebar-brand">
    <div class="brand-mark">KS</div>
    <div class="brand-info">
      <span class="brand-title"><?= e(APP_NAME) ?></span>
      <span class="brand-sub"><?= e(APP_REGENCY) ?></span>
    </div>
  </div>

  <div class="sidebar-role-box">
    <span class="sidebar-role-tag"><?= e($roleBadgeText) ?></span>
    <div class="sidebar-entity-name"><?= e($entityDisplayName) ?></div>
  </div>

  <nav class="sidebar-nav" aria-label="Navigasi Utama">
    <?php foreach ($menuGroups as $groupLabel => $items): ?>
      <div class="nav-section-label"><?= e($groupLabel) ?></div>
      <?php foreach ($items as $item): ?>
        <?php $isActive = ($currentScript === $item['file']); ?>
        <a href="<?= e($item['url']) ?>" class="nav-link <?= $isActive ? 'active' : '' ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="12" r="3"></circle>
            <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
          </svg>
          <span><?= e($item['label']) ?></span>
        </a>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </nav>

  <div class="sidebar-footer">
    <a href="<?= e(BASE_URL . '/logout.php') ?>" class="btn btn-secondary" style="width: 100%;">
      Keluar Sesi
    </a>
  </div>
</aside>