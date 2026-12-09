<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';
require_once dirname(__DIR__) . '/includes/masking_helper.php';

$db = getDB();
$currentUser = requireAuth([ROLE_BUYER]);
$buyerId = (int) $currentUser['buyer_id'];
$pageTitle = 'Kontrak Pasokan & Penerimaan BAST';

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'cancel_draft_rfq') {
            $contractId = (int) ($_POST['contract_id'] ?? 0);

            $upd = $db->prepare("
                UPDATE contracts
                SET status = 'CANCELLED'
                WHERE id = :id AND buyer_id = :bid AND status IN ('DRAFT_RFQ', 'COUNTER_OFFER')
            ");
            $upd->execute([':id' => $contractId, ':bid' => $buyerId]);

            if ($upd->rowCount() === 0) {
                throw new RuntimeException('Pengajuan tidak dapat dibatalkan karena harga kontrak sudah dikunci.');
            }
            $flashSuccess = 'Pengajuan RFQ berhasil dibatalkan.';
        } elseif ($action === 'confirm_bast') {
            $qcId = (int) ($_POST['qc_id'] ?? 0);

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT qi.id, qi.bast_doc_number, qi.buyer_confirmed_at, c.id AS contract_id
                FROM qc_bast_records qi
                INNER JOIN demand_allocations da ON qi.allocation_id = da.id
                INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
                INNER JOIN contracts c ON dt.contract_id = c.id
                WHERE qi.id = :qid
                  AND c.buyer_id = :bid
                  AND qi.stage = 'BUYER_FINAL_BAST'
                FOR UPDATE
            ");
            $stmt->execute([':qid' => $qcId, ':bid' => $buyerId]);
            $qc = $stmt->fetch();

            if (!$qc) {
                throw new RuntimeException('Dokumen BAST tidak ditemukan.');
            }
            if (!empty($qc['buyer_confirmed_at'])) {
                throw new RuntimeException('BAST ini sudah Anda konfirmasi sebelumnya.');
            }

            $updQc = $db->prepare("
                UPDATE qc_bast_records
                SET buyer_confirmed_at = NOW(), buyer_confirmed_by = :uid
                WHERE id = :qid
                  AND stage = 'BUYER_FINAL_BAST'
                  AND buyer_confirmed_at IS NULL
            ");
            $updQc->execute([':qid' => $qcId, ':uid' => (int) $currentUser['id']]);
            if ($updQc->rowCount() !== 1) {
                throw new RuntimeException('BAST final tidak dapat dikonfirmasi.');
            }

            // Cek apakah seluruh tiket pada kontrak ini sudah COMPLETED dan semua BAST terkonfirmasi
            $openTicketsStmt = $db->prepare("
                SELECT COUNT(*) FROM demand_tickets
                WHERE contract_id = :cid AND status NOT IN ('COMPLETED', 'CANCELLED')
            ");
            $openTicketsStmt->execute([':cid' => (int) $qc['contract_id']]);

            $unconfirmedBastStmt = $db->prepare("
                SELECT COUNT(*)
                FROM qc_bast_records qi
                INNER JOIN demand_allocations da ON qi.allocation_id = da.id
                INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
                WHERE dt.contract_id = :cid
                  AND qi.stage = 'BUYER_FINAL_BAST'
                  AND qi.buyer_confirmed_at IS NULL
            ");
            $unconfirmedBastStmt->execute([':cid' => (int) $qc['contract_id']]);

            if ((int) $openTicketsStmt->fetchColumn() === 0 && (int) $unconfirmedBastStmt->fetchColumn() === 0) {
                $db->prepare("UPDATE contracts SET status = 'COMPLETED' WHERE id = :cid AND status = 'ACTIVE'")
                   ->execute([':cid' => (int) $qc['contract_id']]);
            }

            $db->commit();
            $flashSuccess = 'Berita Acara Serah Terima (' . $qc['bast_doc_number'] . ') berhasil dikonfirmasi diterima.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

// Ambil Seluruh Kontrak Buyer
$contractsStmt = $db->prepare("
    SELECT
        c.*,
        p.name AS product_name,
        p.unit
    FROM contracts c
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE c.buyer_id = :bid
    ORDER BY c.created_at DESC
");
$contractsStmt->execute([':bid' => $buyerId]);
$contracts = $contractsStmt->fetchAll();

// Ambil Jadwal Termin & BAST Terbit untuk Kontrak-Kontrak Buyer (Dengan Identitas Primer Disamarkan)
$ticketsByContract = [];
$bastsByContract = [];

if (!empty($contracts)) {
    $cIds = array_map(static fn($r) => (int) $r['id'], $contracts);
    $ph = implode(',', array_fill(0, count($cIds), '?'));

    $tStmt = $db->prepare("
        SELECT dt.*
        FROM demand_tickets dt
        WHERE dt.contract_id IN ($ph)
        ORDER BY dt.termin_number ASC
    ");
    $tStmt->execute($cIds);
    foreach ($tStmt->fetchAll() as $tRow) {
        $ticketsByContract[(int) $tRow['contract_id']][] = $tRow;
    }

    $bStmt = $db->prepare("
        SELECT
            qi.*,
            dt.contract_id,
            dt.ticket_code,
            coop.name AS primer_name,
            p.unit
        FROM qc_bast_records qi
        INNER JOIN demand_allocations da ON qi.allocation_id = da.id
        INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
        INNER JOIN contracts c ON dt.contract_id = c.id
        INNER JOIN cooperatives coop ON da.primer_id = coop.id
        INNER JOIN products_catalog p ON c.product_id = p.id
        WHERE dt.contract_id IN ($ph)
        ORDER BY qi.inspected_at DESC
    ");
    $bStmt->execute($cIds);
    foreach ($bStmt->fetchAll() as $bRow) {
        $maskedBast = maskSensitiveEntityData($bRow, ROLE_BUYER);
        $bastsByContract[(int) $maskedBast['contract_id']][] = $maskedBast;
    }
}

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .contract-card {
    background: var(--bg-surface);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-md);
    padding: 1.25rem;
    margin-bottom: 1.25rem;
    box-shadow: var(--shadow-xs);
  }
  .contract-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 1rem;
    flex-wrap: wrap;
    padding-bottom: 0.85rem;
    border-bottom: 1px solid var(--border-color);
  }
  .contract-meta {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 0.75rem;
    margin: 0.85rem 0;
    padding: 0.8rem;
    background: var(--bg-subtle);
    border-radius: var(--radius-sm);
    font-size: 0.83rem;
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if (empty($contracts)): ?>
  <div class="card" style="text-align: center; color: var(--text-muted); padding: 2rem;">
    Anda belum memiliki pengajuan atau kontrak aktif. Ajukan kebutuhan pasokan melalui menu <a href="<?= e(BASE_URL . '/buyer/create_rfq.php') ?>">Ajukan Permintaan (RFQ)</a>.
  </div>
<?php else: ?>
  <?php foreach ($contracts as $ct): ?>
    <?php
      $cid = (int) $ct['id'];
      $tickets = $ticketsByContract[$cid] ?? [];
      $basts = $bastsByContract[$cid] ?? [];
      $grossValue = (float) $ct['total_qty'] * (float) $ct['locked_buyer_unit_price'];
    ?>
    <div class="contract-card">
      <div class="contract-head">
        <div>
          <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.25rem;">
            <strong><?= e($ct['contract_number']) ?></strong>
            <span class="badge badge-neutral">Skema <?= e($ct['contract_type']) ?></span>
            <span class="badge <?= in_array($ct['status'], ['ACTIVE', 'COMPLETED'], true) ? 'badge-success' : 'badge-warning' ?>">
              <?= e($ct['status']) ?>
            </span>
          </div>
          <h3 style="font-size: 1rem; font-weight: 700;">
            <?= e($ct['product_name']) ?> — Grade: <?= e($ct['selected_grade']) ?>
          </h3>
        </div>
        <div>
          <?php if (in_array($ct['status'], ['DRAFT_RFQ', 'COUNTER_OFFER'], true)): ?>
            <form method="POST" action="" onsubmit="return confirm('Batalkan pengajuan RFQ ini?');">
              <?= csrfField() ?>
              <input type="hidden" name="form_action" value="cancel_draft_rfq">
              <input type="hidden" name="contract_id" value="<?= $cid ?>">
              <button type="submit" class="btn btn-danger btn-sm">Batalkan RFQ</button>
            </form>
          <?php elseif ($ct['status'] === 'WAITING_DP'): ?>
            <a href="<?= e(BASE_URL . '/buyer/invoices.php') ?>" class="btn btn-primary btn-sm">Lunasi Invoice DP &rarr;</a>
          <?php endif; ?>
        </div>
      </div>

      <div class="contract-meta">
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Total Volume & Jadwal</span>
          <strong><?= number_format((float) $ct['total_qty'], 0, ',', '.') ?> <?= e($ct['unit']) ?></strong><br>
          <small><?= e($ct['start_date']) ?> s/d <?= e($ct['end_date']) ?></small>
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Harga Satuan & Skema</span>
          <strong><?= formatRupiah($ct['locked_buyer_unit_price']) ?> / <?= e($ct['unit']) ?></strong><br>
          <small><?= e($ct['pricing_scheme']) ?></small>
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Nilai Total Kontrak</span>
          <strong style="color: var(--brand-primary);"><?= formatRupiah($grossValue) ?></strong>
        </div>
        <div>
          <span style="color: var(--text-muted); font-size: 0.74rem; display: block;">Pihak Pemasok Resmi</span>
          <strong><?= e(APP_FULL_NAME) ?></strong>
        </div>
      </div>

      <?php if (!empty($tickets)): ?>
        <div style="font-size: 0.82rem; font-weight: 600; margin-bottom: 0.4rem;">Jadwal Pengiriman Terjadwal (<?= count($tickets) ?> Termin):</div>
        <div class="table-wrap" style="margin-bottom: 1rem;">
          <table>
            <thead>
              <tr>
                <th>Termin</th>
                <th>Tanggal Pengiriman</th>
                <th>Volume Target</th>
                <th>Status Logistik</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($tickets as $tk): ?>
                <tr>
                  <td>Termin #<?= (int) $tk['termin_number'] ?> (<?= e($tk['ticket_code']) ?>)</td>
                  <td><strong><?= e($tk['delivery_date']) ?></strong></td>
                  <td><?= number_format((float) $tk['total_qty'], 0, ',', '.') ?> <?= e($ct['unit']) ?></td>
                  <td><span class="badge badge-info"><?= e($tk['status']) ?></span></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <?php if (!empty($basts)): ?>
        <div style="font-size: 0.82rem; font-weight: 600; margin-bottom: 0.4rem;">Berita Acara Serah Terima (BAST) & Hasil QC:</div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>No. BAST</th>
                <th>Pemasok</th>
                <th>Volume Lolos QC</th>
                <th>Status Konfirmasi</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($basts as $bs): ?>
                <tr>
                  <td>
                    <strong><?= e($bs['bast_doc_number']) ?></strong><br>
                    <small style="color: var(--text-muted);"><?= e($bs['inspected_at']) ?></small>
                  </td>
                  <td><?= e($bs['primer_name']) ?></td>
                  <td>
                    <strong style="color: var(--success-text);"><?= number_format((float) $bs['accepted_net_qty'], 2, ',', '.') ?> <?= e($bs['unit']) ?></strong>
                    <?php if (!empty($bs['proof_photo']) && $bs['proof_photo'] !== '-'): ?>
                      <br><a href="<?= e(BASE_URL . '/' . $bs['proof_photo']) ?>" target="_blank" rel="noopener">Lihat Bukti QC</a>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if (!empty($bs['buyer_confirmed_at'])): ?>
                      <span class="badge badge-success">DITERIMA & DIKONFIRMASI</span>
                    <?php elseif ($bs['stage'] !== 'BUYER_FINAL_BAST'): ?>
                      <span class="badge badge-info">Tidak memerlukan konfirmasi Buyer</span>
                    <?php else: ?>
                      <form method="POST" action="">
                        <?= csrfField() ?>
                        <input type="hidden" name="form_action" value="confirm_bast">
                        <input type="hidden" name="qc_id" value="<?= (int) $bs['id'] ?>">
                        <button type="submit" class="btn btn-primary btn-sm">Konfirmasi Terima Barang</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>