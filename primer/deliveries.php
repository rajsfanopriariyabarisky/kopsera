<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_PRIMER]);
$pageTitle = 'Konfirmasi Kesiapan H-2 & Pengiriman';

$primerId = (int) ($currentUser['cooperative_id'] ?? 0);
if ($primerId <= 0) {
    throw new RuntimeException('Akun pengguna tidak terhubung dengan Koperasi Primer.');
}

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'h2_checkin') {
            $allocId = (int) ($_POST['allocation_id'] ?? 0);
            if ($allocId <= 0) {
                throw new RuntimeException('Data alokasi pengiriman tidak valid.');
            }

            $proofPath = null;
            if (!empty($_FILES['h2_proof']['name'])) {
                $proofPath = validateAndStoreUpload($_FILES['h2_proof'], 'h2_proofs', ['jpg', 'jpeg', 'png', 'webp', 'pdf']);
            }

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT * FROM demand_allocations
                WHERE id = :id AND primer_id = :pid
                FOR UPDATE
            ");
            $stmt->execute([':id' => $allocId, ':pid' => $primerId]);
            $alloc = $stmt->fetch();

            if (!$alloc) {
                throw new RuntimeException('Data alokasi pengiriman tidak ditemukan.');
            }
            if (($alloc['status'] ?? '') !== 'APPROVED_BY_SEKUNDER') {
                throw new RuntimeException('Konfirmasi H-2 hanya dapat dilakukan setelah alokasi disetujui Koperasi Sekunder.');
            }
            if (($alloc['h2_checkin_status'] ?? '') === 'CONFIRMED') {
                throw new RuntimeException('Konfirmasi kesiapan H-2 untuk lot ini sudah tercatat.');
            }

            $upd = $db->prepare("
                UPDATE demand_allocations
                SET h2_checkin_status = 'CONFIRMED',
                    h2_checkin_at = NOW(),
                    h2_proof_photo = COALESCE(:photo, h2_proof_photo)
                WHERE id = :id
            ");
            $upd->execute([
                ':photo' => $proofPath,
                ':id'    => $allocId,
            ]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $allocId,
                'PRIMER_H2_CHECKIN_CONFIRMED',
                ['h2_checkin_status' => $alloc['h2_checkin_status']],
                ['h2_checkin_status' => 'CONFIRMED', 'allocation_lot_code' => $alloc['allocation_lot_code']],
                'Konfirmasi kesiapan barang H-2 oleh Koperasi Primer.'
            );

            $db->commit();
            $flashSuccess = 'Check-In kesiapan H-2 untuk lot ' . $alloc['allocation_lot_code'] . ' berhasil dikonfirmasi.';
        } elseif ($action === 'dispatch_shipment') {
            $allocId = (int) ($_POST['allocation_id'] ?? 0);
            $dispatchNote = trim($_POST['dispatch_note'] ?? '');

            if ($allocId <= 0) {
                throw new RuntimeException('Data alokasi pengiriman tidak valid.');
            }
            if ($dispatchNote === '') {
                throw new RuntimeException('Catatan armada, nomor polisi, atau nama sopir wajib diisi.');
            }

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT * FROM demand_allocations
                WHERE id = :id AND primer_id = :pid
                FOR UPDATE
            ");
            $stmt->execute([':id' => $allocId, ':pid' => $primerId]);
            $alloc = $stmt->fetch();

            if (!$alloc) {
                throw new RuntimeException('Data alokasi tidak ditemukan.');
            }
            if (($alloc['status'] ?? '') !== 'APPROVED_BY_SEKUNDER' || ($alloc['h2_checkin_status'] ?? '') !== 'CONFIRMED') {
                throw new RuntimeException('Pastikan alokasi sudah disetujui Sekunder dan Check-In H-2 telah dikonfirmasi sebelum mengirim.');
            }

            // Jika tertaut dengan batch stok, pindahkan dari reserved_qty ke dispatched_qty
            if (!empty($alloc['batch_id'])) {
                $bStmt = $db->prepare("
                    SELECT id, available_qty, reserved_qty
                    FROM primer_inventory_batches
                    WHERE id = :bid AND primer_id = :pid
                    FOR UPDATE
                ");
                $bStmt->execute([
                    ':bid' => (int) $alloc['batch_id'],
                    ':pid' => $primerId,
                ]);
                $batch = $bStmt->fetch();
                if (!$batch) {
                    throw new RuntimeException('Batch stok untuk alokasi ini tidak ditemukan.');
                }

                $qty = round((float) $alloc['committed_qty'], 2);
                $reservedQty = round((float) $batch['reserved_qty'], 2);
                if ($reservedQty < $qty) {
                    throw new RuntimeException('Reservasi batch tidak mencukupi untuk kuantitas alokasi.');
                }

                $newReserved = round($reservedQty - $qty, 2);
                $newStatus = ((float) $batch['available_qty'] <= 0 && $newReserved <= 0) ? 'DEPLETED' : 'AVAILABLE';

                $updBatch = $db->prepare("
                    UPDATE primer_inventory_batches
                    SET reserved_qty = :res,
                        dispatched_qty = dispatched_qty + :disp,
                        status = :st
                    WHERE id = :bid
                      AND primer_id = :pid
                      AND reserved_qty >= :required_qty
                ");
                $updBatch->execute([
                    ':res'          => $newReserved,
                    ':disp'         => $qty,
                    ':st'           => $newStatus,
                    ':bid'          => (int) $batch['id'],
                    ':pid'          => $primerId,
                    ':required_qty' => $qty,
                ]);
                if ($updBatch->rowCount() !== 1) {
                    throw new RuntimeException('Reservasi batch berubah atau tidak mencukupi; dispatch dibatalkan.');
                }
            }

            $db->prepare("UPDATE demand_allocations SET status = 'DISPATCHED' WHERE id = :id")
               ->execute([':id' => $allocId]);

            $db->prepare("
                UPDATE demand_tickets
                SET status = 'IN_DELIVERY'
                WHERE id = :tid
                  AND status IN ('PARTIALLY_ALLOCATED', 'FULLY_ALLOCATED', 'APPROVED_BY_SEKUNDER')
            ")->execute([':tid' => (int) $alloc['ticket_id']]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'demand_allocations',
                $allocId,
                'PRIMER_DISPATCH_SHIPMENT',
                ['status' => $alloc['status']],
                ['status' => 'DISPATCHED', 'note' => $dispatchNote],
                $dispatchNote !== '' ? $dispatchNote : 'Armada pengiriman diberangkatkan oleh Koperasi Primer.'
            );

            $db->commit();
            $flashSuccess = 'Status lot ' . $alloc['allocation_lot_code'] . ' diperbarui menjadi DISPATCHED (Dalam Perjalanan).';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$allocStmt = $db->prepare("
    SELECT
        da.*,
        dt.ticket_code,
        dt.delivery_date,
        dt.delivery_mode,
        dt.primer_unit_price,
        c.contract_number,
        c.selected_grade,
        b.masked_code AS buyer_masked_code,
        p.name AS product_name,
        p.unit,
        pib.batch_code
    FROM demand_allocations da
    INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    LEFT JOIN primer_inventory_batches pib ON da.batch_id = pib.id
    WHERE da.primer_id = :pid
    ORDER BY FIELD(da.status, 'APPROVED_BY_SEKUNDER', 'LOCKED_BY_PRIMER', 'STANDBY_QUEUE', 'DISPATCHED', 'DELIVERED', 'VETOED', 'REASSIGNED', 'DEFAULTED'), dt.delivery_date ASC
");
$allocStmt->execute([':pid' => $primerId]);
$allocations = $allocStmt->fetchAll();

// Hitung Ringkasan KPI Pengiriman
$needH2Count = 0;
$urgentH2Count = 0;
$readyDispatchCount = 0;
$dispatchedCount = 0;
$dispatchedQty = 0.0;
$deliveredCount = 0;
$deliveredQty = 0.0;
$todayStr = date('Y-m-d');

foreach ($allocations as $aStat) {
    $st = (string) ($aStat['status'] ?? '');
    $h2 = (string) ($aStat['h2_checkin_status'] ?? 'PENDING');
    $qty = (float) ($aStat['committed_qty'] ?? 0);
    $delDate = (string) ($aStat['delivery_date'] ?? '');
    $h2Deadline = $delDate !== '' ? date('Y-m-d', strtotime($delDate . ' -2 days')) : '';

    if ($st === 'APPROVED_BY_SEKUNDER' && $h2 === 'PENDING') {
        $needH2Count++;
        if ($h2Deadline !== '' && $todayStr >= $h2Deadline) {
            $urgentH2Count++;
        }
    } elseif ($st === 'APPROVED_BY_SEKUNDER' && $h2 === 'CONFIRMED') {
        $readyDispatchCount++;
    } elseif ($st === 'DISPATCHED') {
        $dispatchedCount++;
        $dispatchedQty += $qty;
    } elseif ($st === 'DELIVERED') {
        $deliveredCount++;
        $deliveredQty += $qty;
    }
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

  /* KPI Strip */
  .del-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .del-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .del-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .del-kpi-card.is-lime::after {
    background: var(--kp-lime);
  }

  .del-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .del-kpi-val {
    font-size: 1.26rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .del-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
  }

  /* Panduan Logistik & White-Label */
  .del-sop-strip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.9rem 1.15rem;
    border-radius: 14px;
    margin-bottom: 1.25rem;
    background: #f1f7f3;
    border: 1px solid #cde0d3;
    border-left: 4px solid var(--kp-forest-800);
    font-size: 0.83rem;
    color: var(--kp-text-sub);
    line-height: 1.5;
  }

  .del-steps-row {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.85rem;
    margin-bottom: 1.3rem;
  }

  .del-step-box {
    display: flex;
    align-items: flex-start;
    gap: 0.7rem;
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 0.95rem 1.05rem;
    box-shadow: 0 3px 10px rgba(15, 29, 20, 0.03);
  }

  .del-step-num {
    width: 28px;
    height: 28px;
    border-radius: 8px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.76rem;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }

  .del-step-title {
    font-size: 0.84rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    margin-bottom: 0.18rem;
  }

  .del-step-desc {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    line-height: 1.45;
  }

  /* Card & Toolbar */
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

  .card-subtitle {
    font-size: 0.8rem;
    color: var(--kp-text-muted);
    margin-top: 0.18rem;
  }

  .del-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.55rem;
    flex-wrap: wrap;
  }

  .del-search-input,
  .del-filter-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .del-search-input {
    min-width: 230px;
  }

  .del-search-input:focus,
  .del-filter-select:focus {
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

  .lot-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.16rem 0.58rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.7rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
    margin-bottom: 0.25rem;
  }

  .col-nowrap {
    white-space: nowrap;
  }

  .col-lot {
    min-width: 205px;
  }

  .col-item {
    min-width: 190px;
  }

  .col-schedule {
    min-width: 185px;
  }

  .h2-deadline-chip {
    display: inline-block;
    font-size: 0.71rem;
    font-weight: 700;
    padding: 0.14rem 0.48rem;
    border-radius: 6px;
    margin-top: 0.25rem;
    background: #fef3c7;
    color: #92400e;
  }

  .h2-deadline-chip.is-safe {
    background: #eef5f0;
    color: var(--kp-forest-800);
  }

  .proof-link {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    margin-top: 0.28rem;
    font-size: 0.76rem;
    font-weight: 700;
    color: var(--kp-forest-800);
    text-decoration: underline;
  }

  /* Pagination Bar */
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
  }

  .kp-pagination-controls {
    display: flex;
    align-items: center;
    gap: 0.35rem;
  }

  .kp-page-btn {
    min-width: 32px;
    height: 32px;
    padding: 0 0.62rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.78rem;
    font-weight: 700;
    cursor: pointer;
  }

  .kp-page-btn.active {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
  }

  .kp-page-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
  }

  @media (max-width: 900px) {
    .del-steps-row {
      grid-template-columns: 1fr;
    }
  }

  @media (max-width: 640px) {
    .del-toolbar-right,
    .del-search-input,
    .del-filter-select {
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

<!-- 1. KPI Strip Logistik & Check-In H-2 -->
<div class="del-kpi-grid">
  <div class="del-kpi-card is-lime">
    <div class="del-kpi-label">Wajib Check-In H-2</div>
    <div class="del-kpi-val"><?= number_format($needH2Count, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Lot</small></div>
    <div class="del-kpi-sub">
      <?= $urgentH2Count > 0
          ? '<strong style="color:#b45309;">' . $urgentH2Count . ' lot</strong> sudah masuk batas H-2'
          : 'Konfirmasi maksimal 48 jam sebelum kirim' ?>
    </div>
  </div>

  <div class="del-kpi-card">
    <div class="del-kpi-label">Siap Berangkat Armada</div>
    <div class="del-kpi-val"><?= number_format($readyDispatchCount, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Lot</small></div>
    <div class="del-kpi-sub">Check-In H-2 selesai, siap kirim</div>
  </div>

  <div class="del-kpi-card is-lime">
    <div class="del-kpi-label">Dalam Perjalanan</div>
    <div class="del-kpi-val"><?= number_format($dispatchedCount, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Lot (<?= number_format($dispatchedQty, 0, ',', '.') ?> Unit)</small></div>
    <div class="del-kpi-sub">Menunggu penimbangan QC &amp; BAST</div>
  </div>

  <div class="del-kpi-card">
    <div class="del-kpi-label">Selesai Terkirim</div>
    <div class="del-kpi-val"><?= number_format($deliveredCount, 0, ',', '.') ?> <small style="font-size: 0.85rem; font-weight: 700; color: var(--kp-text-muted);">Lot (<?= number_format($deliveredQty, 0, ',', '.') ?> Unit)</small></div>
    <div class="del-kpi-sub">Total lot: <?= count($allocations) ?> alokasi tercatat</div>
  </div>
</div>

<!-- 2. Panduan 3 Tahap Pengiriman -->
<div class="del-steps-row">
  <div class="del-step-box">
    <span class="del-step-num">1</span>
    <div>
      <div class="del-step-title">Persetujuan Alokasi Sekunder</div>
      <div class="del-step-desc">Setelah kuota diklaim di bursa, Admin Sekunder memverifikasi alokasi hingga berstatus <code>APPROVED_BY_SEKUNDER</code>.</div>
    </div>
  </div>
  <div class="del-step-box">
    <span class="del-step-num">2</span>
    <div>
      <div class="del-step-title">Check-In Kesiapan H-2</div>
      <div class="del-step-desc">Klik <strong>Konfirmasi H-2</strong> dan unggah foto barang siap kirim paling lambat 48 jam sebelum tanggal kirim.</div>
    </div>
  </div>
  <div class="del-step-box">
    <span class="del-step-num">3</span>
    <div>
      <div class="del-step-title">Berangkatkan Armada</div>
      <div class="del-step-desc">Catat nomor polisi &amp; sopir armada saat berangkat agar sistem otomatis memperbarui stok batch dan status tiket.</div>
    </div>
  </div>
</div>

<!-- 3. Aturan Logistik & White-Label -->
<div class="del-sop-strip">
  <div>
    <strong>Aturan Logistik &amp; White-Label Kopsera:</strong> Keterlambatan konfirmasi H-2 dapat memicu pengalihan kuota otomatis (<code>REASSIGNED</code>) dan penalti skor reputasi. Untuk jalur <code>DIRECT_DROP_WHITELABEL</code>, armada wajib menggunakan kop Surat Jalan atas nama <strong>Koperasi Sekunder Kopsera Garut</strong>.
  </div>
  <a href="<?= e(BASE_URL . '/primer/payouts.php') ?>" class="btn btn-secondary btn-sm">Cek Hasil QC &amp; BAST &rarr;</a>
</div>

<!-- 4. Tabel Daftar Alokasi Pengiriman -->
<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Daftar Alokasi Pengiriman &amp; Check-In H-2</h2>
      <p class="card-subtitle">Kelola konfirmasi kesiapan panen/sortasi H-2 dan keberangkatan armada pengiriman koperasi Anda</p>
    </div>
    <div class="del-toolbar-right">
      <input type="text" id="delSearchInput" class="del-search-input" placeholder="Cari kode lot, tiket, komoditas, batch...">
      <select id="delStageFilter" class="del-filter-select">
        <option value="">Semua Tahapan</option>
        <option value="NEED_H2">Wajib Konfirmasi H-2</option>
        <option value="READY_DISPATCH">Siap Kirim Armada</option>
        <option value="WAITING_APPROVAL">Menunggu Approval Sekunder</option>
        <option value="DISPATCHED">Dalam Perjalanan (DISPATCHED)</option>
        <option value="DELIVERED">Terkirim (DELIVERED)</option>
      </select>
      <select id="delModeFilter" class="del-filter-select">
        <option value="">Semua Jalur</option>
        <option value="HUB_CONSOLIDATION">HUB_CONSOLIDATION</option>
        <option value="DIRECT_DROP_WHITELABEL">DIRECT_DROP_WHITELABEL</option>
      </select>
    </div>
  </div>

  <div class="table-wrap">
    <table id="deliveriesTable">
      <thead>
        <tr>
          <th>Kode Lot &amp; Tiket</th>
          <th>Komoditas &amp; Batch</th>
          <th>Volume &amp; Nilai</th>
          <th>Jadwal &amp; Jalur Kirim</th>
          <th>Check-In H-2</th>
          <th>Status Lot</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($allocations)): ?>
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada alokasi pengiriman untuk koperasi Anda. Klaim kuota permintaan terlebih dahulu di menu <a href="<?= e(BASE_URL . '/primer/market_tickets.php') ?>" style="font-weight: 700; text-decoration: underline;">Bursa Tiket Permintaan</a>.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($allocations as $al): ?>
            <?php
              $st = (string) ($al['status'] ?? '');
              $h2 = (string) ($al['h2_checkin_status'] ?? 'PENDING');
              $delDate = (string) ($al['delivery_date'] ?? '');
              $h2Deadline = $delDate !== '' ? date('Y-m-d', strtotime($delDate . ' -2 days')) : '';
              $isH2Due = ($h2Deadline !== '' && $todayStr >= $h2Deadline);
              $estLotVal = (float) ($al['committed_qty'] ?? 0) * (float) ($al['primer_unit_price'] ?? 0);

              $actionStage = 'OTHER';
              if ($st === 'APPROVED_BY_SEKUNDER' && $h2 === 'PENDING') {
                  $actionStage = 'NEED_H2';
              } elseif ($st === 'APPROVED_BY_SEKUNDER' && $h2 === 'CONFIRMED') {
                  $actionStage = 'READY_DISPATCH';
              } elseif (in_array($st, ['LOCKED_BY_PRIMER', 'STANDBY_QUEUE'], true)) {
                  $actionStage = 'WAITING_APPROVAL';
              } elseif ($st === 'DISPATCHED') {
                  $actionStage = 'DISPATCHED';
              } elseif ($st === 'DELIVERED') {
                  $actionStage = 'DELIVERED';
              }

              $lotBadgeClass = match ($st) {
                  'DELIVERED'            => 'badge-success',
                  'APPROVED_BY_SEKUNDER',
                  'DISPATCHED'           => 'badge-info',
                  'VETOED', 'DEFAULTED'  => 'badge-danger',
                  default                => 'badge-neutral',
              };

              $searchBlob = strtolower(
                  ($al['allocation_lot_code'] ?? '') . ' ' .
                  ($al['ticket_code'] ?? '') . ' ' .
                  ($al['buyer_masked_code'] ?? '') . ' ' .
                  ($al['product_name'] ?? '') . ' ' .
                  ($al['batch_code'] ?? '')
              );
            ?>
            <tr
              data-search="<?= e($searchBlob) ?>"
              data-stage="<?= e($actionStage) ?>"
              data-mode="<?= e((string) ($al['delivery_mode'] ?? '')) ?>">
              <td class="col-lot">
                <span class="lot-pill"><?= e((string) ($al['allocation_lot_code'] ?? '-')) ?></span><br>
                <small style="color: var(--kp-text-sub); font-weight: 700;"><?= e((string) ($al['ticket_code'] ?? '-')) ?></small>
                <small style="color: var(--kp-text-muted);"> &bull; <?= e((string) ($al['buyer_masked_code'] ?? '-')) ?></small>
              </td>
              <td class="col-item">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($al['product_name'] ?? '-')) ?></strong>
                <span class="badge badge-neutral" style="margin-left: 0.25rem;">Grade <?= e((string) ($al['selected_grade'] ?? '-')) ?></span><br>
                <small style="color: var(--kp-text-muted);">Batch: <?= e((string) ($al['batch_code'] ?? 'Non-Batch')) ?></small>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-900);"><?= number_format((float) $al['committed_qty'], 2, ',', '.') ?> <?= e((string) ($al['unit'] ?? '')) ?></strong><br>
                <small style="color: var(--kp-forest-800); font-weight: 700;"><?= formatRupiah($estLotVal) ?></small>
              </td>
              <td class="col-schedule">
                <strong style="color: var(--kp-forest-900);"><?= e($delDate) ?></strong><br>
                <span class="badge <?= ($al['delivery_mode'] ?? '') === 'DIRECT_DROP_WHITELABEL' ? 'badge-warning' : 'badge-neutral' ?>" style="margin-top: 0.2rem;">
                  <?= e((string) ($al['delivery_mode'] ?? '-')) ?>
                </span>
                <?php if ($st === 'APPROVED_BY_SEKUNDER' && $h2 === 'PENDING' && $h2Deadline !== ''): ?>
                  <br><span class="h2-deadline-chip <?= $isH2Due ? '' : 'is-safe' ?>">
                    Batas H-2: <?= e($h2Deadline) ?>
                  </span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <?php if ($h2 === 'CONFIRMED'): ?>
                  <span class="badge badge-success">CONFIRMED</span><br>
                  <small style="color: var(--kp-text-muted);"><?= e((string) ($al['h2_checkin_at'] ?? '')) ?></small>
                  <?php if (!empty($al['h2_proof_photo'])): ?>
                    <br><a href="<?= e(BASE_URL . '/' . $al['h2_proof_photo']) ?>" target="_blank" rel="noopener" class="proof-link">Lihat Foto H-2 &nearr;</a>
                  <?php endif; ?>
                <?php elseif ($h2 === 'DEFAULTED'): ?>
                  <span class="badge badge-danger">DEFAULTED</span>
                <?php else: ?>
                  <span class="badge badge-warning">PENDING</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <span class="badge <?= $lotBadgeClass ?>"><?= e($st) ?></span>
              </td>
              <td class="col-nowrap">
                <?php if (in_array($st, ['LOCKED_BY_PRIMER', 'STANDBY_QUEUE'], true)): ?>
                  <small style="color: var(--kp-text-muted);">Menunggu Persetujuan Sekunder</small>
                <?php elseif ($st === 'APPROVED_BY_SEKUNDER' && $h2 === 'PENDING'): ?>
                  <button
                    type="button"
                    class="btn btn-primary btn-sm"
                    onclick='openH2Modal(<?= (int) $al["id"] ?>, <?= json_encode((string) $al["allocation_lot_code"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode((string) $al["product_name"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                    Konfirmasi H-2
                  </button>
                <?php elseif ($st === 'APPROVED_BY_SEKUNDER' && $h2 === 'CONFIRMED'): ?>
                  <button
                    type="button"
                    class="btn btn-primary btn-sm"
                    onclick='openDispatchModal(<?= (int) $al["id"] ?>, <?= json_encode((string) $al["allocation_lot_code"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode((string) $al["delivery_mode"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                    Kirim Armada
                  </button>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted); font-size: 0.8rem;">&mdash;</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="delNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada alokasi pengiriman yang sesuai dengan kata kunci atau filter yang dipilih.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="delPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="delPaginationInfo" class="kp-pagination-info"></div>
      <div id="delPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- Modal Konfirmasi H-2 -->
<div id="modalH2Checkin" class="modal-backdrop">
  <div class="modal-box" style="max-width: 520px;">
    <div class="modal-header">
      <h3 class="card-title" id="h2ModalTitle">Konfirmasi Kesiapan H-2</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeH2Modal()">Tutup</button>
    </div>
    <form method="POST" action="" enctype="multipart/form-data">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="h2_checkin">
      <input type="hidden" name="allocation_id" id="h2_alloc_id">

      <div class="alert alert-info" style="font-size: 0.82rem;">
        Dengan melakukan Check-In H-2, Koperasi Primer menyatakan volume barang untuk <strong id="h2_item_label">lot ini</strong> telah siap panen/sortasi dan siap dikirim sesuai jadwal.
      </div>

      <div class="form-group">
        <label class="form-label">Foto Bukti Kesiapan Panen / Sortasi Barang (Opsional, JPG/PNG/WEBP/PDF)</label>
        <input type="file" name="h2_proof" class="form-control" accept=".jpg,.jpeg,.png,.webp,.pdf">
        <span class="form-hint">Sangat disarankan mengunggah foto hasil sortasi atau karung siap muat sebagai bukti kesiapan.</span>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeH2Modal()">Batal</button>
        <button type="submit" class="btn btn-primary">Konfirmasi Barang Siap Kirim</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Berangkatkan Armada -->
<div id="modalDispatch" class="modal-backdrop">
  <div class="modal-box" style="max-width: 530px;">
    <div class="modal-header">
      <h3 class="card-title" id="dispModalTitle">Catat Keberangkatan Armada</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeDispatchModal()">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="dispatch_shipment">
      <input type="hidden" name="allocation_id" id="disp_alloc_id">

      <div id="whitelabelWarn" class="alert alert-warning" style="display: none; font-size: 0.82rem;">
        <strong>Perhatian Direct Drop White-Label:</strong> Wajib menggunakan kop Surat Jalan resmi <strong>Kopsera Garut</strong> dan dilarang mencantumkan kontak langsung koperasi primer ke penerima.
      </div>

      <div class="form-group">
        <label class="form-label">Catatan Armada / Nomor Polisi / Nama Sopir</label>
        <input type="text" name="dispatch_note" class="form-control" required placeholder="Contoh: Truk Engkel Z 8412 DQ — Sopir Kang Dedi, berangkat pukul 05.30 WIB">
        <span class="form-hint">Informasi ini tercatat pada jejak audit logistik dan dipantau tim QC penerima.</span>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeDispatchModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Tandai Dalam Pengiriman</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openH2Modal(id, lotCode, productName) {
    document.getElementById('h2ModalTitle').textContent = 'Check-In H-2: ' + lotCode;
    document.getElementById('h2_alloc_id').value = id;
    const itemLbl = document.getElementById('h2_item_label');
    if (itemLbl) itemLbl.textContent = lotCode + ' (' + productName + ')';

    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalH2Checkin');
    } else {
      document.getElementById('modalH2Checkin').classList.add('open');
    }
  }

  function closeH2Modal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalH2Checkin');
    } else {
      document.getElementById('modalH2Checkin').classList.remove('open');
    }
  }

  function openDispatchModal(id, lotCode, mode) {
    document.getElementById('dispModalTitle').textContent = 'Pengiriman Lot: ' + lotCode;
    document.getElementById('disp_alloc_id').value = id;
    document.getElementById('whitelabelWarn').style.display = (mode === 'DIRECT_DROP_WHITELABEL') ? 'block' : 'none';

    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalDispatch');
    } else {
      document.getElementById('modalDispatch').classList.add('open');
    }
  }

  function closeDispatchModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalDispatch');
    } else {
      document.getElementById('modalDispatch').classList.remove('open');
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    const table = document.getElementById('deliveriesTable');
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById('delNoMatchRow');
    const searchInput = document.getElementById('delSearchInput');
    const stageFilter = document.getElementById('delStageFilter');
    const modeFilter = document.getElementById('delModeFilter');
    const bar = document.getElementById('delPaginationBar');
    const info = document.getElementById('delPaginationInfo');
    const controls = document.getElementById('delPaginationControls');

    if (allRows.length === 0) return;

    const PER_PAGE = 8;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyFilter() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const st = stageFilter ? stageFilter.value : '';
      const md = modeFilter ? modeFilter.value : '';

      filteredRows = allRows.filter(function (row) {
        const matchText  = q === '' || (row.getAttribute('data-search') || '').includes(q);
        const matchStage = st === '' || (row.getAttribute('data-stage') || '') === st;
        const matchMode  = md === '' || (row.getAttribute('data-mode') || '') === md;
        return matchText && matchStage && matchMode;
      });
      renderPage(1);
    }

    function renderPage(page) {
      const total = filteredRows.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      allRows.forEach(function (r) { r.style.display = 'none'; });

      if (total === 0) {
        if (noMatchRow) noMatchRow.style.display = '';
        if (bar) bar.style.display = 'none';
        return;
      }

      if (noMatchRow) noMatchRow.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredRows.slice(start, end).forEach(function (r) { r.style.display = ''; });

      if (total <= PER_PAGE) {
        if (bar) bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> lot pengiriman (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

      controls.innerHTML = '';

      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'kp-page-btn';
      prevBtn.innerHTML = '&lsaquo;';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', function () {
        if (currentPage > 1) renderPage(currentPage - 1);
      });
      controls.appendChild(prevBtn);

      for (let i = 1; i <= totalPages; i++) {
        const numBtn = document.createElement('button');
        numBtn.type = 'button';
        numBtn.className = 'kp-page-btn' + (i === currentPage ? ' active' : '');
        numBtn.textContent = String(i);
        numBtn.addEventListener('click', function () { renderPage(i); });
        controls.appendChild(numBtn);
      }

      const nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'kp-page-btn';
      nextBtn.innerHTML = '&rsaquo;';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', function () {
        if (currentPage < totalPages) renderPage(currentPage + 1);
      });
      controls.appendChild(nextBtn);
    }

    if (searchInput) searchInput.addEventListener('input', applyFilter);
    if (stageFilter) stageFilter.addEventListener('change', applyFilter);
    if (modeFilter) modeFilter.addEventListener('change', applyFilter);
    renderPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>