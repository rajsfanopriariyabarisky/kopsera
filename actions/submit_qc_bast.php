<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$currentUser = requireAuth([ROLE_SEKUNDER]);

header('Location: ' . BASE_URL . '/sekunder/qc_bast.php?err=' . urlencode('Gunakan modul QC/BAST kanonis untuk memproses alokasi.'));
exit;
