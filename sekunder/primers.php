<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Jaringan Koperasi Primer Garut';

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

            $oldStmt = $db->prepare("SELECT * FROM cooperatives WHERE id = :id AND type = 'PRIMER' LIMIT 1");
            $oldStmt->execute([':id' => $primerId]);
            $oldPrimer = $oldStmt->fetch();
            if (!$oldPrimer) {
                throw new RuntimeException('Data Koperasi Primer tidak ditemukan.');
            }

            $db->beginTransaction();

            $upd = $db->prepare("
                UPDATE cooperatives
                SET verification_status = :status,
                    bank_name = :bank_name,
                    bank_account_number = :bank_no,
                    bank_account_holder = :bank_holder,
                    verified_at = IF(:status_chk = 'VERIFIED' AND verified_at IS NULL, NOW(), verified_at)
                WHERE id = :id AND type = 'PRIMER'
            ");
            $upd->execute([
                ':status'      => $newStatus,
                ':bank_name'   => $bankName !== '' ? $bankName : null,
                ':bank_no'     => $bankAccNo !== '' ? $bankAccNo : null,
                ':bank_holder' => $bankAccHolder !== '' ? $bankAccHolder : null,
                ':status_chk'  => $newStatus,
                ':id'          => $primerId,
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
                    district, regency, address, contact_phones, email, verification_status, verified_at
                ) VALUES (
                    :code, :name, 'PRIMER', :members, :legal, :nib,
                    :district, 'Kabupaten Garut', :address, :phones, :email, 'VERIFIED', NOW()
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
$primers = $db->query("
    SELECT *
    FROM cooperatives
    WHERE type = 'PRIMER'
    ORDER BY id ASC
")->fetchAll();

$capStmt = $db->query("
    SELECT
        ppc.*,
        pc.name AS product_name,
        pc.category_type,
        pc.unit
    FROM primer_product_capabilities ppc
    INNER JOIN products_catalog pc ON ppc.product_id = pc.id
    WHERE ppc.is_active = 1
    ORDER BY ppc.primer_id ASC, pc.category_type ASC
");
$capabilitiesByPrimer = [];
foreach ($capStmt->fetchAll() as $cap) {
    $capabilitiesByPrimer[(int) $cap['primer_id']][] = $cap;
}

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .primer-card {
    background: var(--bg-surface);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-md);
    padding: 1.25rem;
    margin-bottom: 1.25rem;
    box-shadow: var(--shadow-xs);
  }
  .primer-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1rem;
    flex-wrap: wrap;
    padding-bottom: 0.9rem;
    border-bottom: 1px solid var(--border-color);
  }
  .primer-meta-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 0.75rem;
    margin: 0.9rem 0;
    padding: 0.85rem;
    background: var(--bg-subtle);
    border-radius: var(--radius-sm);
    font-size: 0.83rem;
  }
  .meta-label {
    color: var(--text-muted);
    font-size: 0.74rem;
    display: block;
  }
  .cap-list {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: 0.75rem;
    margin-top: 0.75rem;
  }
  .cap-item {
    border: 1px solid var(--border-color);
    border-radius: var(--radius-sm);
    padding: 0.75rem;
    font-size: 0.82rem;
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="card" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
  <div>
    <strong>Jaringan Koperasi Primer Kabupaten Garut</strong><br>
    <span style="font-size: 0.84rem; color: var(--text-secondary);">
      Syarat minimal operasional: <?= MIN_VERIFIED_PRIMERS ?> Primer terverifikasi. Saat ini aktif: <strong><?= getVerifiedPrimerCount($db) ?> Primer</strong>.
    </span>
  </div>
  <button type="button" class="btn btn-primary" onclick="Kopsera.openModal('modalAddPrimer')">+ Tambah Koperasi Primer</button>
</div>

<?php foreach ($primers as $p): ?>
  <?php
    $pid = (int) $p['id'];
    $caps = $capabilitiesByPrimer[$pid] ?? [];
  ?>
  <div class="primer-card">
    <div class="primer-top">
      <div>
        <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.25rem;">
          <span class="badge badge-neutral"><?= e($p['coop_code']) ?></span>
          <?php if ($p['verification_status'] === 'VERIFIED'): ?>
            <span class="badge badge-success">VERIFIED</span>
          <?php elseif ($p['verification_status'] === 'PENDING'): ?>
            <span class="badge badge-warning">PENDING</span>
          <?php else: ?>
            <span class="badge badge-danger">SUSPENDED</span>
          <?php endif; ?>
          <span class="badge badge-info">Skor: <?= number_format((float) $p['reliability_score'], 0) ?>/100</span>
        </div>
        <h3 style="font-size: 1.05rem; font-weight: 700;"><?= e($p['name']) ?></h3>
        <p style="font-size: 0.83rem; color: var(--text-secondary); margin-top: 0.2rem;"><?= e($p['address']) ?></p>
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
        Atur Rekening & Status
      </button>
    </div>

    <div class="primer-meta-grid">
      <div>
        <span class="meta-label">Nomor Badan Hukum (AHU)</span>
        <strong><?= e($p['legal_doc_number']) ?></strong>
      </div>
      <div>
        <span class="meta-label">NIB & Jumlah Anggota</span>
        <strong><?= e($p['nib']) ?></strong> (<?= number_format((int) $p['member_count'], 0, ',', '.') ?> anggota)
      </div>
      <div>
        <span class="meta-label">Kontak & Email Operasional</span>
        <strong><?= e($p['contact_phones']) ?></strong><br>
        <span><?= e($p['email']) ?></span>
      </div>
      <div>
        <span class="meta-label">Rekening Kliring Pencairan</span>
        <?php if (!empty($p['bank_account_number'])): ?>
          <strong><?= e($p['bank_name']) ?> — <?= e($p['bank_account_number']) ?></strong><br>
          <span>a.n. <?= e($p['bank_account_holder']) ?></span>
        <?php else: ?>
          <span style="color: var(--warning-text); font-weight: 600;">Belum dilengkapi (pencairan dana ditahan otomatis)</span>
        <?php endif; ?>
      </div>
    </div>

    <div style="font-size: 0.8rem; font-weight: 600; color: var(--text-secondary);">Kapabilitas Komoditas & Produk Olahan (<?= count($caps) ?> Item):</div>
    <div class="cap-list">
      <?php foreach ($caps as $c): ?>
        <div class="cap-item">
          <div style="display: flex; justify-content: space-between; gap: 0.5rem; margin-bottom: 0.3rem;">
            <strong><?= e($c['product_name']) ?></strong>
            <span class="badge <?= $c['category_type'] === 'RAW_COMMODITY' ? 'badge-neutral' : 'badge-info' ?>">
              <?= $c['category_type'] === 'RAW_COMMODITY' ? 'Mentah' : 'Olahan' ?>
            </span>
          </div>
          <div style="color: var(--text-secondary);">
            Grade/Varian: <?= e($c['grade_available']) ?><br>
            Kapasitas: <strong><?= e($c['supply_capacity_text']) ?></strong> | MOQ: <?= e($c['min_order_note'] ?? '-') ?><br>
            Izin/Sertifikasi: <?= e($c['permits_certifications'] ?? '-') ?> | Daluwarsa: <?= e($c['shelf_life_info'] ?? '-') ?><br>
            Harga Dasar:
            <?php if ((float) $c['base_price_min'] === (float) $c['base_price_max']): ?>
              <strong><?= formatRupiah($c['base_price_min']) ?> / <?= e($c['unit']) ?></strong>
            <?php else: ?>
              <strong><?= formatRupiah($c['base_price_min']) ?> – <?= formatRupiah($c['base_price_max']) ?> / <?= e($c['unit']) ?></strong>
            <?php endif; ?>
            (<?= e($c['pricing_mode']) ?>)
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
<?php endforeach; ?>

<!-- Modal Edit Rekening & Status Primer -->
<div id="modalEditPrimer" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="editPrimerTitle">Atur Rekening & Status Primer</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalEditPrimer">Tutup</button>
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
        <button type="button" class="btn btn-secondary" data-close-modal="modalEditPrimer">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan & Catat Audit</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Tambah Koperasi Primer Baru -->
<div id="modalAddPrimer" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title">Daftarkan Koperasi Primer Baru</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalAddPrimer">Tutup</button>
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
        <button type="button" class="btn btn-secondary" data-close-modal="modalAddPrimer">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan & Buat Akun</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openEditPrimerModal(data) {
    document.getElementById('editPrimerTitle').textContent = 'Atur Rekening & Status: ' + data.name;
    document.getElementById('edit_primer_id').value = data.id;
    document.getElementById('edit_status').value = data.status;
    document.getElementById('edit_bank_name').value = data.bank_name;
    document.getElementById('edit_bank_no').value = data.bank_no;
    document.getElementById('edit_bank_holder').value = data.bank_holder;
    document.getElementById('edit_reason').value = '';
    Kopsera.openModal('modalEditPrimer');
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>