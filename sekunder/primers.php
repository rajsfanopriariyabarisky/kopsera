<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Jaringan Koperasi Primer Garut';

$sekunderCoopId = (int) ($currentUser['cooperative_id'] ?? 0);
$sekunderStmt = $db->prepare("
    SELECT id
    FROM cooperatives
    WHERE id = :id
      AND type = 'SEKUNDER'
      AND verification_status = 'VERIFIED'
    LIMIT 1
");
$sekunderStmt->execute([':id' => $sekunderCoopId]);
if (!$sekunderStmt->fetchColumn()) {
    http_response_code(403);
    exit('403 Forbidden - Identitas Koperasi Sekunder tidak valid.');
}

$flashSuccess = '';
$flashError = '';

// Proses Aksi POST (Tambah Primer Baru / Update Rekening & Status Primer)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'update_primer') {
            $primerId = (int) ($_POST['primer_id'] ?? 0);
            $newStatus = $_POST['verification_status'] ?? 'VERIFIED';
            $bankName = trim($_POST['bank_name'] ?? '');
            $bankAccNo = trim($_POST['bank_account_number'] ?? '');
            $bankAccHolder = trim($_POST['bank_account_holder'] ?? '');
            $reason = trim($_POST['audit_reason'] ?? '');

            if (!in_array($newStatus, ['PENDING', 'VERIFIED', 'SUSPENDED'], true)) {
                throw new RuntimeException('Status verifikasi tidak valid.');
            }
            if ($reason === '') {
                throw new RuntimeException('Alasan perubahan wajib diisi untuk jejak audit.');
            }

            $db->beginTransaction();

            $oldStmt = $db->prepare("
                SELECT *
                FROM cooperatives
                WHERE id = :id
                  AND type = 'PRIMER'
                  AND parent_sekunder_id = :sid
                LIMIT 1
                FOR UPDATE
            ");
            $oldStmt->execute([
                ':id' => $primerId,
                ':sid' => $sekunderCoopId,
            ]);
            $oldPrimer = $oldStmt->fetch();
            if (!$oldPrimer) {
                throw new RuntimeException('Data Koperasi Primer tidak ditemukan atau bukan milik Koperasi Sekunder Anda.');
            }

            $upd = $db->prepare("
                UPDATE cooperatives
                SET verification_status = :status,
                    bank_name = :bank_name,
                    bank_account_number = :bank_no,
                    bank_account_holder = :bank_holder,
                    verified_at = IF(:status_chk = 'VERIFIED' AND verified_at IS NULL, NOW(), verified_at)
                WHERE id = :id AND type = 'PRIMER'
                  AND parent_sekunder_id = :sid
            ");
            $upd->execute([
                ':status'      => $newStatus,
                ':bank_name'   => $bankName !== '' ? $bankName : null,
                ':bank_no'     => $bankAccNo !== '' ? $bankAccNo : null,
                ':bank_holder' => $bankAccHolder !== '' ? $bankAccHolder : null,
                ':status_chk'  => $newStatus,
                ':id'          => $primerId,
                ':sid'         => $sekunderCoopId,
            ]);

            // Jika rekening kliring baru dilengkapi, ubah status settlement PENDING_BANK_DATA menjadi PENDING_TRANSFER
            if ($bankName !== '' && $bankAccNo !== '' && $bankAccHolder !== '') {
                $unlockLedger = $db->prepare("
                    UPDATE settlement_ledgers
                    SET disbursement_status = 'PENDING_TRANSFER'
                    WHERE cooperative_id = :coop_id
                      AND recipient_type = 'PRIMER_NET'
                      AND disbursement_status = 'PENDING_BANK_DATA'
                ");
                $unlockLedger->execute([':coop_id' => $primerId]);
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'cooperatives',
                $primerId,
                'UPDATE_PRIMER_PROFILE_STATUS',
                [
                    'verification_status' => $oldPrimer['verification_status'],
                    'bank_name'           => $oldPrimer['bank_name'],
                    'bank_account_number' => $oldPrimer['bank_account_number'],
                ],
                [
                    'verification_status' => $newStatus,
                    'bank_name'           => $bankName,
                    'bank_account_number' => $bankAccNo,
                ],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Data ' . $oldPrimer['name'] . ' berhasil diperbarui dan dicatat di log audit.';
        } elseif ($action === 'create_primer') {
            $coopCode = strtoupper(trim($_POST['coop_code'] ?? ''));
            $name = trim($_POST['name'] ?? '');
            $memberCount = max(1, (int) ($_POST['member_count'] ?? 1));
            $legalDoc = trim($_POST['legal_doc_number'] ?? '');
            $nib = trim($_POST['nib'] ?? '');
            $district = trim($_POST['district'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $phones = trim($_POST['contact_phones'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $adminName = trim($_POST['admin_full_name'] ?? '');
            $adminPass = $_POST['admin_password'] ?? '';

            if ($coopCode === '' || $name === '' || $legalDoc === '' || $nib === '' || $district === '' || $email === '' || strlen($adminPass) < 8) {
                throw new RuntimeException('Lengkapi seluruh field wajib dan pastikan password admin minimal 8 karakter.');
            }

            $db->beginTransaction();

            $insCoop = $db->prepare("
                INSERT INTO cooperatives (
                    coop_code, name, type, member_count, legal_doc_number, nib,
                    district, regency, address, contact_phones, email, parent_sekunder_id,
                    verification_status, verified_at
                ) VALUES (
                    :code, :name, 'PRIMER', :members, :legal, :nib,
                    :district, 'Kabupaten Garut', :address, :phones, :email, :sid, 'VERIFIED', NOW()
                )
            ");
            $insCoop->execute([
                ':code'     => $coopCode,
                ':name'     => $name,
                ':members'  => $memberCount,
                ':legal'    => $legalDoc,
                ':nib'      => $nib,
                ':district' => $district,
                ':address'  => $address,
                ':phones'   => $phones,
                ':email'    => $email,
                ':sid'      => $sekunderCoopId,
            ]);
            $newCoopId = (int) $db->lastInsertId();

            $insUser = $db->prepare("
                INSERT INTO users (cooperative_id, role, full_name, email, password_hash, phone)
                VALUES (:coop_id, 'PRIMER_ADMIN', :full_name, :email, :hash, :phone)
            ");
            $insUser->execute([
                ':coop_id'   => $newCoopId,
                ':full_name' => $adminName !== '' ? $adminName : ('Admin ' . $name),
                ':email'     => $email,
                ':hash'      => password_hash($adminPass, PASSWORD_BCRYPT),
                ':phone'     => $phones,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'cooperatives',
                $newCoopId,
                'REGISTER_NEW_PRIMER',
                null,
                ['coop_code' => $coopCode, 'name' => $name, 'nib' => $nib],
                'Pendaftaran Koperasi Primer anggota baru ke jaringan Kopsera Kabupaten Garut.'
            );

            $db->commit();
            $flashSuccess = 'Koperasi Primer baru (' . $name . ') beserta akun adminnya berhasil didaftarkan.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

// Ambil Daftar Primer + Kapabilitas Produknya
$primerStmt = $db->prepare("
    SELECT *
    FROM cooperatives
    WHERE type = 'PRIMER'
      AND parent_sekunder_id = :sid
    ORDER BY id ASC
");
$primerStmt->execute([':sid' => $sekunderCoopId]);
$primers = $primerStmt->fetchAll();

$capStmt = $db->prepare("
    SELECT
        ppc.*,
        pc.name AS product_name,
        pc.category_type,
        pc.unit
    FROM primer_product_capabilities ppc
    INNER JOIN products_catalog pc ON ppc.product_id = pc.id
    INNER JOIN cooperatives primer ON primer.id = ppc.primer_id
       AND primer.type = 'PRIMER'
       AND primer.parent_sekunder_id = :sid
    WHERE ppc.is_active = 1
    ORDER BY ppc.primer_id ASC, pc.category_type ASC
");
$capStmt->execute([':sid' => $sekunderCoopId]);
$capabilitiesByPrimer = [];
foreach ($capStmt->fetchAll() as $cap) {
    $capabilitiesByPrimer[(int) $cap['primer_id']][] = $cap;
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

  /* Tombol & Badge Anti-Potong */
  .btn-primary {
    background: var(--kp-forest-800);
    border-color: var(--kp-forest-800);
    color: #ffffff;
    font-weight: 700;
    border-radius: 10px;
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
  }

  .btn-secondary:hover:not(:disabled) {
    background: #ecf4ee;
    border-color: var(--kp-forest-800);
  }

  .badge {
    white-space: nowrap;
    flex-shrink: 0;
  }

  /* Toolbar Header */
  .primer-toolbar {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.25rem 1.4rem;
    margin-bottom: 1.3rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 1rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
  }

  .primer-toolbar-actions {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    flex-wrap: wrap;
  }

  .primer-search-input {
    min-width: 240px;
    height: 40px;
    padding: 0 0.9rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.84rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .primer-search-input:focus {
    outline: none;
    background: #ffffff;
    border-color: var(--kp-forest-800);
    box-shadow: 0 0 0 3px rgba(22, 43, 30, 0.1);
  }

  /* Kartu Koperasi Primer */
  .primer-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.35rem 1.45rem;
    margin-bottom: 1.25rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
    position: relative;
    overflow: hidden;
  }

  .primer-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    bottom: 0;
    width: 4px;
    background: linear-gradient(180deg, var(--kp-forest-800) 0%, var(--kp-lime) 100%);
  }

  .primer-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1rem;
    flex-wrap: wrap;
    padding-bottom: 0.95rem;
    border-bottom: 1px solid var(--kp-border);
  }

  .primer-badges {
    display: flex;
    align-items: center;
    gap: 0.45rem;
    flex-wrap: wrap;
    margin-bottom: 0.45rem;
  }

  .primer-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.24rem 0.68rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.73rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
  }

  .primer-title {
    font-size: 1.08rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.35;
  }

  .primer-address {
    font-size: 0.83rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
    line-height: 1.48;
  }

  .primer-meta-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(225px, 1fr));
    gap: 0.85rem;
    margin: 1rem 0;
    padding: 0.95rem 1rem;
    background: var(--kp-subtle);
    border: 1px solid var(--kp-border);
    border-radius: 12px;
    font-size: 0.83rem;
  }

  .primer-meta-grid > div {
    min-width: 0;
    overflow-wrap: break-word;
  }

  .meta-label {
    color: var(--kp-text-muted);
    font-size: 0.73rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    display: block;
    margin-bottom: 0.2rem;
  }

  .cap-section-title {
    font-size: 0.81rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    margin-bottom: 0.6rem;
  }

  .cap-list {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(290px, 1fr));
    gap: 0.8rem;
  }

  .cap-item {
    background: #fcfdfc;
    border: 1px solid var(--kp-border);
    border-radius: 12px;
    padding: 0.85rem 0.95rem;
    font-size: 0.82rem;
    line-height: 1.5;
  }

  .cap-item-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 0.5rem;
    margin-bottom: 0.4rem;
  }

  .cap-item-name {
    font-weight: 800;
    color: var(--kp-forest-900);
    font-size: 0.87rem;
  }

  /* Pagination Bar (1, 2, 3, dst.) */
  .kp-pagination-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.85rem;
    flex-wrap: wrap;
    padding: 0.9rem 1.2rem;
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    margin-top: 0.5rem;
  }

  .kp-pagination-info {
    font-size: 0.8rem;
    color: var(--kp-text-muted);
    font-weight: 500;
  }

  .kp-pagination-info strong {
    color: var(--kp-forest-900);
  }

  .kp-pagination-controls {
    display: flex;
    align-items: center;
    gap: 0.38rem;
    flex-wrap: wrap;
  }

  .kp-page-btn {
    min-width: 34px;
    height: 34px;
    padding: 0 0.68rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.8rem;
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
    box-shadow: 0 3px 10px rgba(15, 29, 20, 0.18);
  }

  .kp-page-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
  }

  @media (max-width: 640px) {
    .primer-search-input {
      width: 100%;
    }
    .primer-toolbar-actions {
      width: 100%;
    }
    .primer-toolbar-actions .btn {
      width: 100%;
    }
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="primer-toolbar">
  <div>
    <strong style="font-size: 1rem; color: var(--kp-forest-900);">Jaringan Koperasi Primer Kabupaten Garut</strong><br>
    <span style="font-size: 0.84rem; color: var(--kp-text-sub);">
      Syarat minimal operasional: <?= MIN_VERIFIED_PRIMERS ?> Primer terverifikasi. Saat ini aktif: <strong style="color: var(--kp-forest-900);"><?= getVerifiedPrimerCount($db) ?> Primer</strong>.
    </span>
  </div>
  <div class="primer-toolbar-actions">
    <input type="text" id="primerSearchInput" class="primer-search-input" placeholder="Cari kode, nama, atau kecamatan...">
    <button type="button" class="btn btn-primary" onclick="openAddPrimerModal()">+ Tambah Koperasi Primer</button>
  </div>
</div>

<div id="primerListContainer">
  <?php if (empty($primers)): ?>
    <div class="card" style="text-align: center; color: var(--kp-text-muted); padding: 2rem;">
      Belum ada data Koperasi Primer yang terdaftar.
    </div>
  <?php else: ?>
    <?php foreach ($primers as $p): ?>
      <?php
        $pid = (int) $p['id'];
        $caps = $capabilitiesByPrimer[$pid] ?? [];
        $searchIndex = strtolower($p['coop_code'] . ' ' . $p['name'] . ' ' . $p['district']);
      ?>
      <div class="primer-card" data-search="<?= e($searchIndex) ?>">
        <div class="primer-top">
          <div style="min-width: 0; flex: 1;">
            <div class="primer-badges">
              <span class="primer-code-pill"><?= e($p['coop_code']) ?></span>
              <?php if ($p['verification_status'] === 'VERIFIED'): ?>
                <span class="badge badge-success">VERIFIED</span>
              <?php elseif ($p['verification_status'] === 'PENDING'): ?>
                <span class="badge badge-warning">PENDING</span>
              <?php else: ?>
                <span class="badge badge-danger">SUSPENDED</span>
              <?php endif; ?>
              <span class="badge badge-info">Skor Reputasi: <?= number_format((float) $p['reliability_score'], 0) ?>/100</span>
            </div>
            <h3 class="primer-title"><?= e($p['name']) ?></h3>
            <p class="primer-address"><?= e($p['address']) ?></p>
          </div>
          <button
            type="button"
            class="btn btn-secondary btn-sm"
            onclick='openEditPrimerModal(<?= json_encode([
                "id"          => $pid,
                "name"        => $p["name"],
                "status"      => $p["verification_status"],
                "bank_name"   => $p["bank_name"] ?? "",
                "bank_no"     => $p["bank_account_number"] ?? "",
                "bank_holder" => $p["bank_account_holder"] ?? "",
            ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
            Atur Rekening &amp; Status
          </button>
        </div>

        <div class="primer-meta-grid">
          <div>
            <span class="meta-label">Nomor Badan Hukum (AHU)</span>
            <strong><?= e($p['legal_doc_number']) ?></strong>
          </div>
          <div>
            <span class="meta-label">NIB &amp; Jumlah Anggota</span>
            <strong><?= e($p['nib']) ?></strong><br>
            <span><?= number_format((int) $p['member_count'], 0, ',', '.') ?> anggota aktif</span>
          </div>
          <div>
            <span class="meta-label">Kontak &amp; Email Operasional</span>
            <strong><?= e($p['contact_phones']) ?></strong><br>
            <span><?= e($p['email']) ?></span>
          </div>
          <div>
            <span class="meta-label">Rekening Kliring Pencairan</span>
            <?php if (!empty($p['bank_account_number'])): ?>
              <strong><?= e($p['bank_name']) ?> &mdash; <?= e($p['bank_account_number']) ?></strong><br>
              <span>a.n. <?= e($p['bank_account_holder']) ?></span>
            <?php else: ?>
              <span style="color: var(--warning-text); font-weight: 700;">Belum dilengkapi (pencairan dana ditahan otomatis)</span>
            <?php endif; ?>
          </div>
        </div>

        <div class="cap-section-title">Kapabilitas Komoditas &amp; Produk Olahan (<?= count($caps) ?> Item):</div>
        <div class="cap-list">
          <?php if (empty($caps)): ?>
            <div class="cap-item" style="color: var(--kp-text-muted);">
              Belum ada komoditas atau produk olahan yang didaftarkan oleh Koperasi Primer ini.
            </div>
          <?php else: ?>
            <?php foreach ($caps as $c): ?>
              <div class="cap-item">
                <div class="cap-item-head">
                  <span class="cap-item-name"><?= e($c['product_name']) ?></span>
                  <span class="badge <?= $c['category_type'] === 'RAW_COMMODITY' ? 'badge-neutral' : 'badge-info' ?>">
                    <?= $c['category_type'] === 'RAW_COMMODITY' ? 'Mentah' : 'Olahan' ?>
                  </span>
                </div>
                <div style="color: var(--kp-text-sub);">
                  Grade/Varian: <strong><?= e($c['grade_available']) ?></strong><br>
                  Kapasitas: <strong><?= e($c['supply_capacity_text']) ?></strong> | MOQ: <?= e($c['min_order_note'] ?? '-') ?><br>
                  Izin/Sertifikasi: <?= e($c['permits_certifications'] ?? '-') ?> | Daluwarsa: <?= e($c['shelf_life_info'] ?? '-') ?><br>
                  Harga Dasar:
                  <?php if ((float) $c['base_price_min'] === (float) $c['base_price_max']): ?>
                    <strong style="color: var(--kp-forest-900);"><?= formatRupiah($c['base_price_min']) ?> / <?= e($c['unit']) ?></strong>
                  <?php else: ?>
                    <strong style="color: var(--kp-forest-900);"><?= formatRupiah($c['base_price_min']) ?> &ndash; <?= formatRupiah($c['base_price_max']) ?> / <?= e($c['unit']) ?></strong>
                  <?php endif; ?>
                  <span style="color: var(--kp-text-muted);">(<?= e($c['pricing_mode']) ?>)</span>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<div id="primerEmptyFilter" class="card" style="display: none; text-align: center; color: var(--kp-text-muted); padding: 2rem;">
  Tidak ada Koperasi Primer yang cocok dengan kata kunci pencarian Anda.
</div>

<div id="primerPaginationBar" class="kp-pagination-bar" style="display: none;">
  <div id="primerPaginationInfo" class="kp-pagination-info"></div>
  <div id="primerPaginationControls" class="kp-pagination-controls"></div>
</div>

<!-- Modal Edit Rekening & Status Primer -->
<div id="modalEditPrimer" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="editPrimerTitle">Atur Rekening &amp; Status Primer</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closePrimerModal('modalEditPrimer')">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="update_primer">
      <input type="hidden" name="primer_id" id="edit_primer_id">

      <div class="form-group">
        <label class="form-label" for="edit_status">Status Verifikasi Jaringan</label>
        <select name="verification_status" id="edit_status" class="form-control" required>
          <option value="VERIFIED">VERIFIED (Aktif Suplai)</option>
          <option value="PENDING">PENDING (Menunggu Verifikasi)</option>
          <option value="SUSPENDED">SUSPENDED (Dibekukan Sementara)</option>
        </select>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" for="edit_bank_name">Nama Bank Kliring</label>
          <input type="text" name="bank_name" id="edit_bank_name" class="form-control" placeholder="Contoh: Bank BJB / BRI">
        </div>
        <div class="form-group">
          <label class="form-label" for="edit_bank_no">Nomor Rekening Koperasi</label>
          <input type="text" name="bank_account_number" id="edit_bank_no" class="form-control" placeholder="Nomor rekening resmi koperasi">
        </div>
      </div>

      <div class="form-group">
        <label class="form-label" for="edit_bank_holder">Nama Pemilik Rekening (Atas Nama Badan Hukum Koperasi)</label>
        <input type="text" name="bank_account_holder" id="edit_bank_holder" class="form-control" placeholder="Wajib atas nama koperasi, bukan rekening pribadi">
      </div>

      <div class="form-group">
        <label class="form-label" for="edit_reason">Alasan Perubahan (Wajib Tercatat di Audit Log)</label>
        <textarea name="audit_reason" id="edit_reason" class="form-control" rows="2" required placeholder="Contoh: Input rekening kliring BJB resmi sesuai surat pengurus"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closePrimerModal('modalEditPrimer')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan &amp; Catat Audit</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Tambah Koperasi Primer Baru -->
<div id="modalAddPrimer" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title">Daftarkan Koperasi Primer Baru</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closePrimerModal('modalAddPrimer')">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="create_primer">

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Kode Primer</label>
          <input type="text" name="coop_code" class="form-control" required placeholder="PRM-GRT-06">
        </div>
        <div class="form-group">
          <label class="form-label">Kecamatan (Kab. Garut)</label>
          <input type="text" name="district" class="form-control" required placeholder="Contoh: Cikajang">
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Nama Resmi Koperasi Primer</label>
        <input type="text" name="name" class="form-control" required placeholder="Koperasi Produsen ...">
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">No. Badan Hukum (AHU)</label>
          <input type="text" name="legal_doc_number" class="form-control" required>
        </div>
        <div class="form-group">
          <label class="form-label">Nomor Induk Berusaha (NIB)</label>
          <input type="text" name="nib" class="form-control" required>
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Jumlah Anggota Petani/Peternak</label>
          <input type="number" name="member_count" class="form-control" min="1" value="50" required>
        </div>
        <div class="form-group">
          <label class="form-label">No. Kontak Pengurus</label>
          <input type="text" name="contact_phones" class="form-control" required>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Alamat Lengkap Koperasi</label>
        <textarea name="address" class="form-control" rows="2" required></textarea>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Email Login Admin Primer</label>
          <input type="email" name="email" class="form-control" required>
        </div>
        <div class="form-group">
          <label class="form-label">Password Awal (Min. 8 Karakter)</label>
          <input type="password" name="admin_password" class="form-control" minlength="8" required>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Nama Lengkap PIC Admin Primer</label>
        <input type="text" name="admin_full_name" class="form-control" required>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closePrimerModal('modalAddPrimer')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan &amp; Buat Akun</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openPrimerModal(id) {
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal(id);
    } else {
      document.getElementById(id).classList.add('open');
    }
  }

  function closePrimerModal(id) {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal(id);
    } else {
      document.getElementById(id).classList.remove('open');
    }
  }

  function openAddPrimerModal() {
    openPrimerModal('modalAddPrimer');
  }

  function openEditPrimerModal(data) {
    document.getElementById('editPrimerTitle').textContent = 'Atur Rekening & Status: ' + data.name;
    document.getElementById('edit_primer_id').value = data.id;
    document.getElementById('edit_status').value = data.status;
    document.getElementById('edit_bank_name').value = data.bank_name;
    document.getElementById('edit_bank_no').value = data.bank_no;
    document.getElementById('edit_bank_holder').value = data.bank_holder;
    document.getElementById('edit_reason').value = '';
    openPrimerModal('modalEditPrimer');
  }

  document.addEventListener('DOMContentLoaded', function () {
    const allCards = Array.from(document.querySelectorAll('#primerListContainer .primer-card'));
    const searchInput = document.getElementById('primerSearchInput');
    const emptyNotice = document.getElementById('primerEmptyFilter');
    const bar = document.getElementById('primerPaginationBar');
    const info = document.getElementById('primerPaginationInfo');
    const controls = document.getElementById('primerPaginationControls');

    if (allCards.length === 0) return;

    const PER_PAGE = 3;
    let currentPage = 1;
    let filteredCards = allCards.slice();

    function renderPrimerPage(page) {
      const total = filteredCards.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      allCards.forEach(function (card) {
        card.style.display = 'none';
      });

      if (total === 0) {
        emptyNotice.style.display = 'block';
        bar.style.display = 'none';
        return;
      }

      emptyNotice.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredCards.slice(start, end).forEach(function (card) {
        card.style.display = '';
      });

      if (total <= PER_PAGE) {
        bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> Koperasi Primer (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

      controls.innerHTML = '';

      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'kp-page-btn';
      prevBtn.innerHTML = '&lsaquo;';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', function () {
        if (currentPage > 1) renderPrimerPage(currentPage - 1);
      });
      controls.appendChild(prevBtn);

      for (let i = 1; i <= totalPages; i++) {
        const numBtn = document.createElement('button');
        numBtn.type = 'button';
        numBtn.className = 'kp-page-btn' + (i === currentPage ? ' active' : '');
        numBtn.textContent = String(i);
        numBtn.addEventListener('click', function () {
          renderPrimerPage(i);
        });
        controls.appendChild(numBtn);
      }

      const nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'kp-page-btn';
      nextBtn.innerHTML = '&rsaquo;';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', function () {
        if (currentPage < totalPages) renderPrimerPage(currentPage + 1);
      });
      controls.appendChild(nextBtn);
    }

    if (searchInput) {
      searchInput.addEventListener('input', function () {
        const q = searchInput.value.trim().toLowerCase();
        filteredCards = q === ''
          ? allCards.slice()
          : allCards.filter(function (c) {
              return (c.getAttribute('data-search') || '').includes(q);
            });
        renderPrimerPage(1);
      });
    }

    renderPrimerPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>