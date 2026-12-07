<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Log Audit Intervensi & Tata Kelola';

$filterEntity = trim($_GET['entity'] ?? '');
$searchQuery = trim($_GET['q'] ?? '');

$sql = "
    SELECT
        al.*,
        u.full_name AS actor_name,
        u.role AS actor_role
    FROM audit_logs al
    INNER JOIN users u ON al.actor_user_id = u.id
    WHERE 1=1
";
$params = [];

if ($filterEntity !== '') {
    $sql .= " AND al.entity_type = :entity ";
    $params[':entity'] = $filterEntity;
}
if ($searchQuery !== '') {
    $sql .= " AND (al.action LIKE :q1 OR al.reason LIKE :q2 OR u.full_name LIKE :q3) ";
    $like = '%' . $searchQuery . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}

$sql .= " ORDER BY al.created_at DESC LIMIT 100";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

$entityTypes = $db->query("SELECT DISTINCT entity_type FROM audit_logs ORDER BY entity_type ASC")->fetchAll(PDO::FETCH_COLUMN);

// Ringkasan KPI Log Audit
$totalDisplayedLogs = count($logs);
$totalEntityTypes = count($entityTypes);
$todayDatePrefix = date('Y-m-d');
$todayLogsCount = 0;
$uniqueActors = [];

foreach ($logs as $lgStat) {
    $createdAtStr = (string) ($lgStat['created_at'] ?? '');
    if ($createdAtStr !== '' && str_starts_with($createdAtStr, $todayDatePrefix)) {
        $todayLogsCount++;
    }
    if (!empty($lgStat['actor_user_id'])) {
        $uniqueActors[(int) $lgStat['actor_user_id']] = true;
    }
}
$uniqueActorsCount = count($uniqueActors);

$formatAuditJson = static function (?string $raw): string {
    if ($raw === null || trim($raw) === '') {
        return '';
    }
    $decoded = json_decode($raw, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        $pretty = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $pretty !== false ? $pretty : $raw;
    }
    return $raw;
};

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

  /* Governance Notice Banner */
  .audit-notice-banner {
    background: #f2f8f4;
    border: 1px solid #cde2d3;
    border-left: 4px solid var(--kp-forest-800);
    color: var(--kp-forest-900);
    border-radius: 12px;
    padding: 0.95rem 1.15rem;
    margin-bottom: 1.25rem;
    font-size: 0.85rem;
    line-height: 1.55;
  }

  /* KPI Strip */
  .aud-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(215px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .aud-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .aud-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .aud-kpi-card.accent::after {
    background: var(--kp-lime);
  }

  .aud-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .aud-kpi-val {
    font-size: 1.26rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .aud-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
  }

  /* Card & Filter Toolbar */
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

  .filter-bar {
    display: flex;
    gap: 0.6rem;
    flex-wrap: wrap;
    align-items: center;
  }

  .aud-filter-select,
  .aud-filter-input {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .aud-filter-input {
    min-width: 235px;
  }

  .aud-filter-select:focus,
  .aud-filter-input:focus {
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

  .col-nowrap {
    white-space: nowrap;
  }

  .col-actor {
    min-width: 175px;
  }

  .col-action {
    min-width: 215px;
  }

  .col-diff {
    min-width: 280px;
    max-width: 360px;
  }

  .col-reason {
    min-width: 235px;
    max-width: 310px;
    font-size: 0.84rem;
    color: var(--kp-text-main);
  }

  .action-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.2rem 0.62rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.71rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
    margin-bottom: 0.3rem;
  }

  .entity-ref-tag {
    display: inline-flex;
    align-items: center;
    padding: 0.14rem 0.52rem;
    border-radius: 6px;
    background: #eef5f0;
    border: 1px solid #d1e0d5;
    color: var(--kp-forest-900);
    font-size: 0.72rem;
    font-weight: 700;
    white-space: nowrap;
  }

  .json-box {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.74rem;
    line-height: 1.45;
    background: #f6f9f7;
    color: var(--kp-forest-900);
    padding: 0.5rem 0.68rem;
    border-radius: 8px;
    border: 1px solid #d8e3dc;
    max-width: 340px;
    word-break: break-word;
    white-space: pre-wrap;
  }

  .json-box.is-before {
    background: #fdf8f6;
    border-color: #ebd6cf;
    color: #5c2b1d;
    margin-bottom: 0.4rem;
  }

  .json-box.is-after {
    background: #f2f8f4;
    border-color: #cde2d3;
    color: var(--kp-forest-900);
  }

  .json-tag-label {
    display: inline-block;
    font-family: inherit;
    font-size: 0.66rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    margin-bottom: 0.2rem;
    opacity: 0.85;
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
    .filter-bar,
    .aud-filter-select,
    .aud-filter-input {
      width: 100%;
    }
  }
</style>

<div class="audit-notice-banner">
  <strong>Jejak Audit Tidak Dapat Dihapus (Immutable Governance Trail):</strong> Setiap penetapan harga kontrak, verifikasi KYB Buyer, pengalihan kuota Primer, pengesahan BAST QC, hingga pencairan dana Split-Ledger wajib menyertakan alasan tertulis dan terekam otomatis di bawah ini.
</div>

<div class="aud-kpi-grid">
  <div class="aud-kpi-card">
    <div class="aud-kpi-label">Catatan Log Ditampilkan</div>
    <div class="aud-kpi-val"><?= number_format($totalDisplayedLogs, 0, ',', '.') ?> Entri</div>
    <div class="aud-kpi-sub">Maksimal 100 aktivitas terbaru sesuai filter</div>
  </div>
  <div class="aud-kpi-card accent">
    <div class="aud-kpi-label">Aktivitas Hari Ini</div>
    <div class="aud-kpi-val"><?= number_format($todayLogsCount, 0, ',', '.') ?> Log</div>
    <div class="aud-kpi-sub">Tercatat pada tanggal <?= e($todayDatePrefix) ?></div>
  </div>
  <div class="aud-kpi-card">
    <div class="aud-kpi-label">Entitas Terpantau</div>
    <div class="aud-kpi-val"><?= number_format($totalEntityTypes, 0, ',', '.') ?> Modul</div>
    <div class="aud-kpi-sub">Tabel operasional dengan jejak intervensi</div>
  </div>
  <div class="aud-kpi-card accent">
    <div class="aud-kpi-label">Aktor Terlibat</div>
    <div class="aud-kpi-val"><?= number_format($uniqueActorsCount, 0, ',', '.') ?> Pengguna</div>
    <div class="aud-kpi-sub">Operator &amp; verifikator aktif pada daftar ini</div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Riwayat Aktivitas &amp; Intervensi Sistem</h2>
      <p class="card-subtitle">Telusuri riwayat perubahan status, selisih nilai sebelum-sesudah, serta catatan otorisasi operator</p>
    </div>
    <form method="GET" action="" class="filter-bar">
      <select name="entity" class="aud-filter-select">
        <option value="">Semua Entitas</option>
        <?php foreach ($entityTypes as $et): ?>
          <option value="<?= e((string) $et) ?>" <?= $filterEntity === (string) $et ? 'selected' : '' ?>>
            <?= e((string) $et) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <input
        type="text"
        name="q"
        class="aud-filter-input"
        value="<?= e($searchQuery) ?>"
        placeholder="Cari aksi / alasan / aktor...">
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <?php if ($filterEntity !== '' || $searchQuery !== ''): ?>
        <a href="<?= e(BASE_URL . '/sekunder/audit_logs.php') ?>" class="btn btn-secondary btn-sm">Reset</a>
      <?php endif; ?>
    </form>
  </div>

  <div class="table-wrap">
    <table id="auditLogsTable">
      <thead>
        <tr>
          <th>Waktu (WIB)</th>
          <th>Aktor</th>
          <th>Entitas &amp; Aksi</th>
          <th>Perubahan Data (Sebelum &rarr; Sesudah)</th>
          <th>Alasan / Catatan Wajib</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($logs)): ?>
          <tr data-empty-row="true">
            <td colspan="5" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada catatan log audit yang sesuai kriteria.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($logs as $lg): ?>
            <?php
              $oldFormatted = $formatAuditJson($lg['old_value_json'] ?? null);
              $newFormatted = $formatAuditJson($lg['new_value_json'] ?? null);
            ?>
            <tr>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-900); font-size: 0.83rem;"><?= e((string) ($lg['created_at'] ?? '-')) ?></strong>
              </td>
              <td class="col-actor">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($lg['actor_name'] ?? '-')) ?></strong><br>
                <span class="badge badge-neutral" style="margin-top: 0.25rem;"><?= e((string) ($lg['actor_role'] ?? '-')) ?></span>
              </td>
              <td class="col-action">
                <span class="action-code-pill"><?= e((string) ($lg['action'] ?? '-')) ?></span><br>
                <span class="entity-ref-tag"><?= e((string) ($lg['entity_type'] ?? '-')) ?> #<?= (int) ($lg['entity_id'] ?? 0) ?></span>
              </td>
              <td class="col-diff">
                <?php if ($oldFormatted !== ''): ?>
                  <div class="json-box is-before"><span class="json-tag-label">Sebelum:</span><br><?= e($oldFormatted) ?></div>
                <?php endif; ?>
                <?php if ($newFormatted !== ''): ?>
                  <div class="json-box is-after"><span class="json-tag-label">Sesudah:</span><br><?= e($newFormatted) ?></div>
                <?php endif; ?>
                <?php if ($oldFormatted === '' && $newFormatted === ''): ?>
                  <span style="color: var(--kp-text-muted); font-size: 0.8rem;">&mdash;</span>
                <?php endif; ?>
              </td>
              <td class="col-reason"><?= e((string) ($lg['reason'] ?? '-')) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="audPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="audPaginationInfo" class="kp-pagination-info"></div>
      <div id="audPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<script>
  document.addEventListener('DOMContentLoaded', function () {
    const table = document.getElementById('auditLogsTable');
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const bar = document.getElementById('audPaginationBar');
    const info = document.getElementById('audPaginationInfo');
    const controls = document.getElementById('audPaginationControls');

    const PER_PAGE = 8;
    if (allRows.length <= PER_PAGE) return;

    let currentPage = 1;
    const total = allRows.length;
    const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));

    function renderAuditPage(page) {
      currentPage = Math.min(Math.max(1, page), totalPages);
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      allRows.forEach(function (row, idx) {
        row.style.display = (idx >= start && idx < end) ? '' : 'none';
      });

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> catatan audit (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

      controls.innerHTML = '';

      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'kp-page-btn';
      prevBtn.innerHTML = '&lsaquo;';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', function () {
        if (currentPage > 1) renderAuditPage(currentPage - 1);
      });
      controls.appendChild(prevBtn);

      for (let i = 1; i <= totalPages; i++) {
        const numBtn = document.createElement('button');
        numBtn.type = 'button';
        numBtn.className = 'kp-page-btn' + (i === currentPage ? ' active' : '');
        numBtn.textContent = String(i);
        numBtn.addEventListener('click', function () {
          renderAuditPage(i);
        });
        controls.appendChild(numBtn);
      }

      const nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'kp-page-btn';
      nextBtn.innerHTML = '&rsaquo;';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', function () {
        if (currentPage < totalPages) renderAuditPage(currentPage + 1);
      });
      controls.appendChild(nextBtn);
    }

    renderAuditPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>