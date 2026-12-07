<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_guard.php';

$db = getDB();
$flashError = '';

$old = [
    'company_name'      => '',
    'business_sector'   => 'Horeca (Hotel, Restoran & Katering)',
    'npwp'              => '',
    'nib'               => '',
    'drop_address'      => '',
    'drop_coordinates'  => '',
    'logistics_notes'   => '',
    'pic_name'          => '',
    'pic_phone'         => '',
    'finance_pic_name'  => '',
    'finance_pic_phone' => '',
    'email'             => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();

    foreach ($old as $key => $val) {
        $old[$key] = trim((string) ($_POST[$key] ?? ''));
    }
    $password = $_POST['password'] ?? '';
    $passwordConfirm = $_POST['password_confirm'] ?? '';

    try {
        if (
            $old['company_name'] === '' ||
            $old['business_sector'] === '' ||
            $old['npwp'] === '' ||
            $old['nib'] === '' ||
            $old['drop_address'] === '' ||
            $old['pic_name'] === '' ||
            $old['pic_phone'] === '' ||
            $old['finance_pic_name'] === '' ||
            $old['finance_pic_phone'] === '' ||
            $old['email'] === '' ||
            $password === ''
        ) {
            throw new RuntimeException('Seluruh kolom identitas perusahaan, legalitas, alamat bongkar, PIC pengadaan, dan PIC keuangan wajib diisi.');
        }

        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Format alamat email tidak valid.');
        }

        if (strlen($password) < 6) {
            throw new RuntimeException('Kata sandi minimal 6 karakter.');
        }

        if ($password !== $passwordConfirm) {
            throw new RuntimeException('Konfirmasi kata sandi tidak cocok.');
        }

        // Validasi dokumen legalitas KYB (NIB/NPWP/Akta)
        if (!isset($_FILES['legal_doc_file']) || $_FILES['legal_doc_file']['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Dokumen legalitas usaha (PDF/JPG/PNG) wajib diunggah untuk proses verifikasi KYB.');
        }

        $fileTmp = $_FILES['legal_doc_file']['tmp_name'];
        $fileSize = (int) $_FILES['legal_doc_file']['size'];
        $origName = (string) $_FILES['legal_doc_file']['name'];
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            throw new RuntimeException('Format dokumen legalitas harus PDF, JPG, atau PNG.');
        }
        if ($fileSize > 5 * 1024 * 1024) {
            throw new RuntimeException('Ukuran file dokumen legalitas maksimal 5 MB.');
        }

        $emailLower = strtolower($old['email']);
        $chkEmail = $db->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
        $chkEmail->execute([':email' => $emailLower]);
        if ($chkEmail->fetch()) {
            throw new RuntimeException('Alamat email ini sudah terdaftar di sistem. Silakan masuk melalui portal login.');
        }

        $chkNpwp = $db->prepare("SELECT id FROM buyers WHERE npwp = :npwp LIMIT 1");
        $chkNpwp->execute([':npwp' => $old['npwp']]);
        if ($chkNpwp->fetch()) {
            throw new RuntimeException('Nomor NPWP ini sudah terdaftar sebagai mitra Buyer.');
        }

        $uploadDir = __DIR__ . '/uploads/kyb';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0775, true);
        }
        $storedFilename = 'kyb_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $targetPath = $uploadDir . '/' . $storedFilename;
        if (!move_uploaded_file($fileTmp, $targetPath)) {
            throw new RuntimeException('Gagal menyimpan dokumen legalitas ke server.');
        }
        $relativeDocPath = 'uploads/kyb/' . $storedFilename;

        $db->beginTransaction();

        $maskedCode = 'BYR-GRT-' . strtoupper(bin2hex(random_bytes(3)));
        $defaultDpPct = defined('DEFAULT_MIN_DP_PCT') ? (float) constant('DEFAULT_MIN_DP_PCT') : 100.00;

        $insBuyer = $db->prepare("
            INSERT INTO buyers (
                masked_code, company_name, business_sector, npwp, nib, legal_doc_file,
                pic_name, pic_phone, finance_pic_name, finance_pic_phone,
                drop_address, drop_coordinates, logistics_notes,
                tier, min_dp_pct, credit_limit, current_exposure, top_days, verification_status
            ) VALUES (
                :mcode, :cname, :sector, :npwp, :nib, :docfile,
                :pname, :pphone, :fname, :fphone,
                :addr, :coords, :lnotes,
                'TIER_1_CBD_DP', :dp, 0.00, 0.00, 0, 'PENDING_VERIFICATION'
            )
        ");
        $insBuyer->execute([
            ':mcode'   => $maskedCode,
            ':cname'   => $old['company_name'],
            ':sector'  => $old['business_sector'],
            ':npwp'    => $old['npwp'],
            ':nib'     => $old['nib'],
            ':docfile' => $relativeDocPath,
            ':pname'   => $old['pic_name'],
            ':pphone'  => $old['pic_phone'],
            ':fname'   => $old['finance_pic_name'],
            ':fphone'  => $old['finance_pic_phone'],
            ':addr'    => $old['drop_address'],
            ':coords'  => $old['drop_coordinates'] !== '' ? $old['drop_coordinates'] : null,
            ':lnotes'  => $old['logistics_notes'] !== '' ? $old['logistics_notes'] : null,
            ':dp'      => $defaultDpPct,
        ]);
        $newBuyerId = (int) $db->lastInsertId();

        $insUser = $db->prepare("
            INSERT INTO users (
                cooperative_id, buyer_id, role, full_name, email, password_hash, phone, is_active
            ) VALUES (
                NULL, :bid, 'BUYER_PIC', :fname, :email, :phash, :phone, 1
            )
        ");
        $insUser->execute([
            ':bid'   => $newBuyerId,
            ':fname' => $old['pic_name'],
            ':email' => $emailLower,
            ':phash' => password_hash($password, PASSWORD_DEFAULT),
            ':phone' => $old['pic_phone'],
        ]);

        $db->commit();

        header('Location: ' . BASE_URL . '/index.php?registered=1');
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Registrasi Mitra Buyer B2B — <?= e(APP_NAME) ?> Garut</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg-page: #f8fafc;
      --bg-surface: #ffffff;
      --bg-subtle: #f1f5f9;
      --text-primary: #0f172a;
      --text-secondary: #475569;
      --text-muted: #64748b;
      --border-color: #e2e8f0;
      --brand-primary: #0f766e;
      --brand-hover: #115e59;
      --radius-sm: 8px;
      --radius-md: 12px;
    }

    * {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }

    body {
      font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
      background: var(--bg-page);
      color: var(--text-primary);
      line-height: 1.55;
      padding: 2rem 1rem;
    }

    .reg-wrap {
      max-width: 820px;
      margin: 0 auto;
    }

    .reg-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 1.25rem;
      gap: 1rem;
    }

    .back-link {
      font-size: 0.85rem;
      font-weight: 600;
      color: var(--brand-primary);
      text-decoration: none;
    }

    .card {
      background: var(--bg-surface);
      border: 1px solid var(--border-color);
      border-radius: var(--radius-md);
      padding: 1.75rem;
    }

    .card h1 {
      font-size: 1.35rem;
      font-weight: 700;
      margin-bottom: 0.35rem;
    }

    .card p.sub {
      font-size: 0.86rem;
      color: var(--text-secondary);
      margin-bottom: 1.35rem;
    }

    .alert-danger {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      padding: 0.75rem 1rem;
      border-radius: var(--radius-sm);
      font-size: 0.85rem;
      margin-bottom: 1.1rem;
    }

    .section-divider {
      font-size: 0.8rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--brand-primary);
      padding-bottom: 0.4rem;
      border-bottom: 1px solid var(--border-color);
      margin: 1.25rem 0 0.9rem 0;
    }

    .form-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 0.9rem;
    }

    .form-group {
      margin-bottom: 0.9rem;
    }

    .form-label {
      display: block;
      font-size: 0.82rem;
      font-weight: 600;
      margin-bottom: 0.35rem;
    }

    .form-control {
      width: 100%;
      padding: 0.6rem 0.8rem;
      border: 1px solid var(--border-color);
      border-radius: var(--radius-sm);
      font-family: inherit;
      font-size: 0.87rem;
      color: var(--text-primary);
      background: #ffffff;
    }

    .form-control:focus {
      outline: none;
      border-color: var(--brand-primary);
    }

    .btn-submit {
      width: 100%;
      padding: 0.72rem 1.2rem;
      background: var(--brand-primary);
      color: #ffffff;
      border: none;
      border-radius: var(--radius-sm);
      font-family: inherit;
      font-size: 0.9rem;
      font-weight: 600;
      cursor: pointer;
      margin-top: 0.5rem;
    }

    .btn-submit:hover {
      background: var(--brand-hover);
    }

    @media (max-width: 640px) {
      .form-grid {
        grid-template-columns: 1fr;
      }
      .card {
        padding: 1.25rem;
      }
    }
  </style>
</head>
<body>
  <div class="reg-wrap">
    <div class="reg-top">
      <a href="<?= e(BASE_URL . '/index.php') ?>" class="back-link">&larr; Kembali ke Beranda <?= e(APP_NAME) ?></a>
      <span style="font-size: 0.8rem; color: var(--text-muted);">Onboarding Mitra Buyer B2B (KYB)</span>
    </div>

    <div class="card">
      <h1>Registrasi Mitra Perusahaan / Buyer B2B</h1>
      <p class="sub">
        Lengkapi legalitas usaha (NPWP, NIB &amp; dokumen legal), titik bongkar gudang, serta kontak PIC Pengadaan dan Keuangan. Tim Koperasi Sekunder Kabupaten Garut akan memverifikasi dokumen KYB sebelum pengajuan kontrak dibuka.
      </p>

      <?php if ($flashError !== ''): ?>
        <div class="alert-danger"><?= e($flashError) ?></div>
      <?php endif; ?>

      <form method="POST" action="" enctype="multipart/form-data">
        <?= csrfField() ?>

        <div class="section-divider">1. Identitas &amp; Legalitas Perusahaan (KYB)</div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="company_name">Nama Resmi Perusahaan / Badan Usaha</label>
            <input type="text" name="company_name" id="company_name" class="form-control" value="<?= e($old['company_name']) ?>" required placeholder="Contoh: PT Boga Nusantara Sejahtera">
          </div>
          <div class="form-group">
            <label class="form-label" for="business_sector">Sektor Bisnis</label>
            <select name="business_sector" id="business_sector" class="form-control" required>
              <?php
                $sectors = [
                    'Horeca (Hotel, Restoran & Katering)',
                    'Retail Modern & Supermarket',
                    'Industri Pengolahan Pangan / Manufaktur',
                    'Distributor & Pedagang Besar Komoditas',
                    'Eksportir Produk Agribisnis',
                ];
                foreach ($sectors as $sec):
              ?>
                <option value="<?= e($sec) ?>" <?= $old['business_sector'] === $sec ? 'selected' : '' ?>><?= e($sec) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="npwp">Nomor Pokok Wajib Pajak (NPWP)</label>
            <input type="text" name="npwp" id="npwp" class="form-control" value="<?= e($old['npwp']) ?>" required placeholder="Contoh: 02.451.889.1-423.000">
          </div>
          <div class="form-group">
            <label class="form-label" for="nib">Nomor Induk Berusaha (NIB)</label>
            <input type="text" name="nib" id="nib" class="form-control" value="<?= e($old['nib']) ?>" required placeholder="Contoh: 1209000458123">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label" for="legal_doc_file">Unggah Dokumen Legalitas Usaha (NIB / NPWP / Akta — PDF, JPG, PNG maks. 5 MB)</label>
          <input type="file" name="legal_doc_file" id="legal_doc_file" class="form-control" accept=".pdf,.jpg,.jpeg,.png" required>
        </div>

        <div class="section-divider">2. Titik Bongkar &amp; Catatan Logistik</div>

        <div class="form-group">
          <label class="form-label" for="drop_address">Alamat Lengkap Titik Bongkar / Gudang Penerima</label>
          <textarea name="drop_address" id="drop_address" class="form-control" rows="2" required placeholder="Cantumkan jalan, kecamatan, kota/kabupaten"><?= e($old['drop_address']) ?></textarea>
        </div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="drop_coordinates">Koordinat Lokasi Gudang (Opsional)</label>
            <input type="text" name="drop_coordinates" id="drop_coordinates" class="form-control" value="<?= e($old['drop_coordinates']) ?>" placeholder="Contoh: -6.917464, 107.619123">
          </div>
          <div class="form-group">
            <label class="form-label" for="logistics_notes">Catatan Akses Armada &amp; Jam Bongkar (Opsional)</label>
            <input type="text" name="logistics_notes" id="logistics_notes" class="form-control" value="<?= e($old['logistics_notes']) ?>" placeholder="Contoh: Masuk truk engkel/CDD pukul 07.00-15.00 WIB">
          </div>
        </div>

        <div class="section-divider">3. Penanggung Jawab (PIC Pengadaan &amp; Keuangan)</div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="pic_name">Nama Lengkap PIC Pengadaan</label>
            <input type="text" name="pic_name" id="pic_name" class="form-control" value="<?= e($old['pic_name']) ?>" required placeholder="Nama lengkap PIC procurement">
          </div>
          <div class="form-group">
            <label class="form-label" for="pic_phone">Nomor Telepon / WhatsApp PIC Pengadaan</label>
            <input type="text" name="pic_phone" id="pic_phone" class="form-control" value="<?= e($old['pic_phone']) ?>" required placeholder="Contoh: 0812-3456-7890">
          </div>
        </div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="finance_pic_name">Nama Lengkap PIC Keuangan / Finance</label>
            <input type="text" name="finance_pic_name" id="finance_pic_name" class="form-control" value="<?= e($old['finance_pic_name']) ?>" required placeholder="Nama lengkap PIC bagian pembayaran">
          </div>
          <div class="form-group">
            <label class="form-label" for="finance_pic_phone">Nomor Telepon / WhatsApp PIC Keuangan</label>
            <input type="text" name="finance_pic_phone" id="finance_pic_phone" class="form-control" value="<?= e($old['finance_pic_phone']) ?>" required placeholder="Contoh: 0812-9876-5432">
          </div>
        </div>

        <div class="section-divider">4. Kredensial Login Portal</div>

        <div class="form-group">
          <label class="form-label" for="email">Alamat Email Perusahaan (Untuk Login)</label>
          <input type="email" name="email" id="email" class="form-control" value="<?= e($old['email']) ?>" required placeholder="procurement@perusahaan.co.id">
        </div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="password">Kata Sandi</label>
            <input type="password" name="password" id="password" class="form-control" minlength="6" required placeholder="Minimal 6 karakter">
          </div>
          <div class="form-group">
            <label class="form-label" for="password_confirm">Ulangi Kata Sandi</label>
            <input type="password" name="password_confirm" id="password_confirm" class="form-control" minlength="6" required placeholder="Ketik ulang kata sandi">
          </div>
        </div>

        <button type="submit" class="btn-submit">Kirim Pengajuan Registrasi Mitra Buyer</button>
      </form>
    </div>
  </div>
</body>
</html>