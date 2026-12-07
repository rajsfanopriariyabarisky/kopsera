<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$currentUser = requireAuth([ROLE_SEKUNDER]);

header('Location: ' . BASE_URL . '/sekunder/demand_tickets.php?err=' . urlencode('Pengalihan suplai dilakukan melalui moderasi alokasi kanonis.'));
exit;
