<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';
require_once dirname(__DIR__) . '/includes/masking_helper.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER, ROLE_SEKUNDER]);

// 1. Proses POST: Catat Pemberangkatan Armada & Terbitkan Surat Jalan
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();

    $allocationId = (int) ($_POST['allocation_id'] ?? 0);
    $waybillNo = trim($_POST['waybill_number'] ?? '');
    $driverInfo = trim($_POST['driver_info'] ?? '');
    $autoPrint = (($_POST['auto_print'] ?? '0') === '1');

    try {
        if ($allocationId <= 0 || $waybillNo === '' || $driverInfo === '') {
            throw new RuntimeException('Nomor surat jalan dan identitas armada/sopir wajib diisi.');
        }

        $db->beginTransaction();

        if ($currentUser['role'] === ROLE_PRIMER) {
            $stmt = $db->prepare("
                SELECT ta.*, dt.id AS ticket_id
                FROM ticket_allocations ta
                INNER JOIN demand_tickets dt ON ta.ticket_id = dt.id
                WHERE ta.id = :id AND ta.primer_id = :pid
                FOR UPDATE
            ");
            $stmt->execute([
                ':id'  => $allocationId,
                ':pid' => (int) $currentUser['cooperative_id'],
            ]);
        } else {
            $stmt = $db->prepare("
                SELECT ta.*, dt.id AS ticket_id
                FROM ticket_allocations ta
                INNER JOIN demand_tickets dt ON ta.ticket_id = dt.id
                WHERE ta.id = :id
                FOR UPDATE
            ");
            $stmt->execute([':id' => $allocationId]);
        }

        $alloc = $stmt->fetch();
        if (!$alloc || !in_array($alloc['status'], ['APPROVED_BY_SEKUNDER', 'READY_TO_SHIP_H2'], true)) {
            throw new RuntimeException('Alokasi tidak valid atau belum siap diberangkatkan.');
        }

        $upd = $db->prepare("
            UPDATE ticket_allocations
            SET status = 'DISPATCHED',
                waybill_number = :wb,
                driver_info = :drv,
                h2_checked_in_at = COALESCE(h2_checked_in_at, NOW())
            WHERE id = :id
        ");
        $upd->execute([
            ':wb'  => $waybillNo,
            ':drv' => $driverInfo,
            ':id'  => $allocationId,
        ]);

        $db->prepare("
            UPDATE demand_tickets
            SET status = 'IN_DELIVERY'
            WHERE id = :tid
              AND status IN ('OPEN', 'PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER')
        ")->execute([':tid' => (int) $alloc['ticket_id']]);

        $db->commit();

        if ($autoPrint) {
            header('Location: ' . BASE_URL . '/actions/generate_surat_jalan.php?allocation_id=' . $allocationId . '&autoprint=1');
            exit;
        }

        $redirectBase = ($currentUser['role'] === ROLE_PRIMER)
            ? BASE_URL . '/primer/deliveries.php'
            : BASE_URL . '/sekunder/ticket_allocation.php';
        header('Location: ' . $redirectBase . '?msg=' . urlencode('Surat jalan ' . $waybillNo . ' berhasil diterbitkan.'));
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $redirectBase = ($currentUser['role'] === ROLE_PRIMER)
            ? BASE_URL . '/primer/deliveries.php'
            : BASE_URL . '/sekunder/ticket_allocation.php';
        header('Location: ' . $redirectBase . '?err=' . urlencode($e->getMessage()));
        exit;
    }
}

// 2. Proses GET: Render Dokumen Surat Jalan Siap Cetak
$allocationId = (int) ($_GET['allocation_id'] ?? 0);
if ($allocationId <= 0) {
    http_response_code(400);
    echo 'Parameter allocation_id tidak valid.';
    exit;
}

$sql = "
    SELECT
        ta.*,
        dt.ticket_code,
        dt.delivery_date,
        dt.delivery_mode,
        c.contract_number,
        c.selected_grade,
        b.masked_code,
        b.company_name,
        b.business_sector,
        b.drop_address,
        coop.coop_code AS primer_code,
        coop.name AS primer_name,
        coop.address AS primer_address,
        coop.contact_phones AS primer_phones,
        p.sku,
        p.name AS product_name,
        p.unit
    FROM ticket_allocations ta
    INNER JOIN demand_tickets dt ON ta.ticket_id = dt.id
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN cooperatives coop ON ta.primer_id = coop.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE ta.id = :id
";
$params = [':id' => $allocationId];
if ($currentUser['role'] === ROLE_PRIMER) {
    $sql .= " AND ta.primer_id = :pid";
    $params[':pid'] = (int) $currentUser['cooperative_id'];
}
$sql .= " LIMIT 1";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$doc = $stmt->fetch();

if (!$doc) {
    http_response_code(404);
    echo 'Dokumen Surat Jalan tidak ditemukan atau Anda tidak memiliki akses.';
    exit;
}

$isWhiteLabel = ($doc['delivery_mode'] === 'DIRECT_DROP_WHITELABEL');
$waybillNumber = !empty($doc['waybill_number']) ? $doc['waybill_number'] : ('DRAFT-' . $doc['allocation_code']);
$autoPrint = (($_GET['autoprint'] ?? '0') === '1');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Surat Jalan — <?= e($waybillNumber) ?></title>
  <style>
    * {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }
    body {
      font-family: "Times New Roman", Times, serif;
      color: #000;
      background: #f3f4f6;
      padding: 20px;
      font-size: 12pt;
      line-height: 1.45;
    }
    .toolbar {
      max-width: 800px;
      margin: 0 auto 14px auto;
      display: flex;
      justify-content: space-between;
      align-items: center;
      background: #fff;
      border: 1px solid #d1d5db;
      padding: 10px 14px;
      font-family: sans-serif;
      font-size: 13px;
    }
    .btn {
      padding: 6px 12px;
      border: 1px solid #111827;
      background: #111827;
      color: #fff;
      text-decoration: none;
      cursor: pointer;
      font-size: 13px;
    }
    .btn-outline {
      background: #fff;
      color: #111827;
    }
    .sheet {
      max-width: 800px;
      margin: 0 auto;
      background: #fff;
      padding: 36px 42px;
      border: 1px solid #000;
    }
    .letterhead {
      border-bottom: 3px double #000;
      padding-bottom: 12px;
      margin-bottom: 18px;
      text-align: center;
    }
    .letterhead h1 {
      font-size: 15pt;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      margin-bottom: 4px;
    }
    .letterhead p {
      font-size: 10pt;
    }
    .doc-title {
      text-align: center;
      margin-bottom: 18px;
    }
    .doc-title h2 {
      font-size: 13pt;
      text-decoration: underline;
      text-transform: uppercase;
    }
    .meta-table {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 18px;
      font-size: 11pt;
    }
    .meta-table td {
      vertical-align: top;
      padding: 3px 6px;
    }
    .items-table {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 20px;
      font-size: 11pt;
    }
    .items-table th,
    .items-table td {
      border: 1px solid #000;
      padding: 8px 10px;
      text-align: left;
    }
    .items-table th {
      background: #f2f2f2;
      font-weight: bold;
    }
    .note-box {
      border: 1px solid #000;
      padding: 10px 12px;
      font-size: 10pt;
      margin-bottom: 28px;
    }
    .sign-grid {
      width: 100%;
      border-collapse: collapse;
      margin-top: 24px;
      text-align: center;
      font-size: 11pt;
    }
    .sign-grid td {
      width: 33.33%;
      vertical-align: top;
      padding: 0 8px;
    }
    .sign-space {
      height: 68px;
    }
    @media print {
      body {
        background: #fff;
        padding: 0;
      }
      .toolbar {
        display: none;
      }
      .sheet {
        border: none;
        padding: 0;
        max-width: 100%;
      }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <div>
      <strong>Pratinjau Dokumen Logistik</strong> — Mode: <?= e($doc['delivery_mode']) ?>
    </div>
    <div style="display: flex; gap: 8px;">
      <a href="<?= e($currentUser['role'] === ROLE_PRIMER ? BASE_URL . '/primer/deliveries.php' : BASE_URL . '/sekunder/ticket_allocation.php') ?>" class="btn btn-outline">Kembali</a>
      <button type="button" class="btn" onclick="window.print()">Cetak Surat Jalan</button>
    </div>
  </div>

  <div class="sheet">
    <div class="letterhead">
      <?php if ($isWhiteLabel): ?>
        <h1><?= e(APP_FULL_NAME) ?></h1>
        <p>Pusat Konsolidasi Rantai Pasok Agribisnis &amp; Olahan Pangan — Kabupaten Garut, Jawa Barat</p>
        <p>Dokumen Pengiriman Resmi Terkonsolidasi (White-Label Delivery Order)</p>
      <?php else: ?>
        <h1><?= e($doc['primer_name']) ?> (<?= e($doc['primer_code']) ?>)</h1>
        <p><?= e($doc['primer_address']) ?> | Telp: <?= e($doc['primer_phones']) ?></p>
        <p>Mitra Koperasi Primer di bawah Koordinasi <?= e(APP_FULL_NAME) ?></p>
      <?php endif; ?>
    </div>

    <div class="doc-title">
      <h2>SURAT JALAN PENGIRIMAN BARANG</h2>
      <div>Nomor: <strong><?= e($waybillNumber) ?></strong></div>
    </div>

    <table class="meta-table">
      <tr>
        <td style="width: 52%;">
          <strong>Kepada Yth. Penerima / Tujuan Bongkar:</strong><br>
          <?php if ($isWhiteLabel): ?>
            <strong><?= e($doc['company_name']) ?></strong> (<?= e($doc['business_sector']) ?>)<br>
            Alamat Bongkar: <?= e($doc['drop_address']) ?>
          <?php else: ?>
            <strong>Gudang Hub Konsolidasi <?= e(APP_FULL_NAME) ?></strong><br>
            Referensi Kontrak: <?= e($doc['contract_number']) ?> (<?= e($doc['masked_code']) ?>)
          <?php endif; ?>
        </td>
        <td style="width: 48%;">
          <strong>Detail Pengiriman:</strong><br>
          Kode Alokasi: <?= e($doc['allocation_code']) ?><br>
          Kode Tiket: <?= e($doc['ticket_code']) ?><br>
          Tanggal Kirim: <?= e($doc['delivery_date']) ?><br>
          Armada / Sopir: <?= e($doc['driver_info'] ?? '-') ?>
        </td>
      </tr>
    </table>

    <table class="items-table">
      <thead>
        <tr>
          <th style="width: 45px;">No.</th>
          <th>SKU &amp; Nama Komoditas / Produk</th>
          <th>Spesifikasi Grade</th>
          <th style="text-align: right;">Volume Muatan</th>
          <th>Keterangan</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td>1</td>
          <td>
            <strong><?= e($doc['product_name']) ?></strong><br>
            <small>SKU: <?= e($doc['sku']) ?></small>
          </td>
          <td><?= e($doc['selected_grade']) ?></td>
          <td style="text-align: right;">
            <strong><?= number_format((float) $doc['allocated_qty'], 2, ',', '.') ?> <?= e($doc['unit']) ?></strong>
          </td>
          <td>
            <?= $isWhiteLabel ? 'Pengiriman Langsung Terkonsolidasi' : 'Serah Terima ke Gudang Hub QC Sekunder' ?>
          </td>
        </tr>
      </tbody>
    </table>

    <div class="note-box">
      <strong>Catatan Pemeriksaan Serah Terima:</strong><br>
      1. Barang yang dikirim telah melalui proses sortasi awal sesuai spesifikasi kontrak.<br>
      2. Penimbangan resmi dan verifikasi mutu akhir menjadi dasar penerbitan Berita Acara Serah Terima (BAST).<br>
      3. Dokumen ini sah sebagai bukti pengangkutan fisik barang dari titik muat hingga titik serah tujuan.
    </div>

    <table class="sign-grid">
      <tr>
        <td>
          Pengirim / Koordinator Muat,
          <div class="sign-space"></div>
          ( ________________________ )<br>
          <small><?= $isWhiteLabel ? e(APP_FULL_NAME) : e($doc['primer_name']) ?></small>
        </td>
        <td>
          Pengemudi / Pembawa Muatan,
          <div class="sign-space"></div>
          ( ________________________ )<br>
          <small><?= e($doc['driver_info'] ?? 'Armada Logistik') ?></small>
        </td>
        <td>
          Penerima / Petugas QC,
          <div class="sign-space"></div>
          ( ________________________ )<br>
          <small>Cap &amp; Tanda Tangan Penerima</small>
        </td>
      </tr>
    </table>
  </div>

  <?php if ($autoPrint): ?>
    <script>
      window.addEventListener('load', function () {
        window.print();
      });
    </script>
  <?php endif; ?>
</body>
</html>