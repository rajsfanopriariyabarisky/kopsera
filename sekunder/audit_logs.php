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

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .filter-bar {
    display: flex;
    gap: 0.65rem;
    flex-wrap: wrap;
    align-items: center;
  }
  .json-box {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.75rem;
    background: var(--bg-subtle);
    padding: 0.45rem 0.6rem;
    border-radius: 4px;
    border: 1px solid var(--border-color);
    max-width: 310px;
    word-break: break-word;
    white-space: pre-wrap;
  }
</style>

<div class="alert alert-info">
  <strong>Jejak Audit Tidak Dapat Dihapus:</strong> Setiap penetapan harga kontrak, verifikasi KYB Buyer, pengalihan kuota Primer, pengesahan BAST QC, hingga pencairan dana Split-Ledger wajib menyertakan alasan tertulis dan terekam otomatis di bawah ini.
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Riwayat Aktivitas & Intervensi Sistem</h2>
    <form method="GET" action="" class="filter-bar">
      <select name="entity" class="form-control" style="width: auto;">
        <option value="">Semua Entitas</option>
        <?php foreach ($entityTypes as $et): ?>
          <option value="<?= e($et) ?>" <?= $filterEntity === $et ? 'selected' : '' ?>><?= e($et) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="text" name="q" class="form-control" style="width: 220px;" value="<?= e($searchQuery) ?>" placeholder="Cari aksi / alasan / aktor...">
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <?php if ($filterEntity !== '' || $searchQuery !== ''): ?>
        <a href="<?= e(BASE_URL . '/sekunder/audit_logs.php') ?>" class="btn btn-secondary btn-sm">Reset</a>
      <?php endif; ?>
    </form>
  </div>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Waktu (WIB)</th>
          <th>Aktor</th>
          <th>Entitas & Aksi</th>
          <th>Perubahan Data (Sebelum &rarr; Sesudah)</th>
          <th>Alasan / Catatan Wajib</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($logs)): ?>
          <tr>
            <td colspan="5" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada catatan log audit yang sesuai kriteria.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($logs as $lg): ?>
            <tr>
              <td style="white-space: nowrap;"><?= e($lg['created_at']) ?></td>
              <td>
                <strong><?= e($lg['actor_name']) ?></strong><br>
                <span class="badge badge-neutral"><?= e($lg['actor_role']) ?></span>
              </td>
              <td>
                <strong><?= e($lg['action']) ?></strong><br>
                <small style="color: var(--text-muted);"><?= e($lg['entity_type']) ?> #<?= (int) $lg['entity_id'] ?></small>
              </td>
              <td>
                <?php if (!empty($lg['old_value_json'])): ?>
                  <div class="json-box" style="margin-bottom: 0.35rem;">Sebelum: <?= e($lg['old_value_json']) ?></div>
                <?php endif; ?>
                <?php if (!empty($lg['new_value_json'])): ?>
                  <div class="json-box">Sesudah: <?= e($lg['new_value_json']) ?></div>
                <?php endif; ?>
              </td>
              <td style="max-width: 280px; font-size: 0.84rem;"><?= e($lg['reason']) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>