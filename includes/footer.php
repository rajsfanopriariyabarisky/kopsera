<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('403 Forbidden - Direct access is not allowed.');
}
?>
    </main>
  </div>
</div>

<div id="toastContainer" class="toast-container" aria-live="polite"></div>
</body>
</html>