<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Quality Control (QC) & Penerbitan BAST';

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'record_qc_bast') {
            $allocId = (int) ($_POST['allocation_id'] ?? 0);
            $stage = trim($_POST['stage'] ?? 'BUYER_FINAL_BAST');
            $acceptedNetQty = round((float) ($_POST['accepted_net_qty'] ?? 0), 2);
            $rejectedQty = round((float) ($_POST['rejected_qty'] ?? 0), 2);
            $reason = trim($_POST['audit_reason'] ?? '');

            if (!in_array($stage, ['SEKUNDER_GATE_IN', 'BUYER_FINAL_BAST'], true)) {
                throw new RuntimeException('Tahapan pemeriksaan QC / BAST tidak valid.');
            }
            if ($acceptedNetQty < 0 || $rejectedQty < 0 || ($acceptedNetQty + $rejectedQty) <= 0) {
                throw new RuntimeException('Volume diterima bersih atau ditolak tidak valid.');
            }
            if ($reason === '') {
                throw new RuntimeException('Catatan pengesahan QC / BAST wajib diisi untuk audit log.');
            }

            $photoPath = '-';
            if (!empty($_FILES['qc_photo']['name'])) {
                $photoPath = validateAndStoreUpload($_FILES['qc_photo'], 'qc_proofs', ['jpg', 'png', 'webp', 'pdf']);
            }

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT
                    da.*,
                    dt.id AS ticket_id,
                    dt.ticket_code,
                    dt.delivery_mode,
                    dt.total_qty AS ticket_total_qty,
                    dt.primer_unit_price,
                    c.id AS contract_id,
                    c.contract_number,
                    c.locked_buyer_unit_price,
                    c.locked_primer_unit_price,
                    c.operator_fee_pct,
                    c.reserve_fund_pct,
                    c.shrinkage_tolerance_pct,
                    b.id AS buyer_id,
                    b.tier AS buyer_tier,
                    b.min_dp_pct,
                    b.top_days,
                    coop.bank_account_number AS primer_bank_no
                FROM demand_allocations da
                INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
                INNER JOIN contracts c ON dt.contract_id = c.id
                INNER JOIN buyers b ON c.buyer_id = b.id
                INNER JOIN cooperatives coop ON da.primer_id = coop.id
                WHERE da.id = :id
                FOR UPDATE
            ");
            $stmt->execute([':id' => $allocId]);
            $row = $stmt->fetch();

            if (!$row) {
                throw new RuntimeException('Data alokasi pengiriman tidak ditemukan.');
            }
            if (!in_array($row['status'], ['APPROVED_BY_SEKUNDER', 'DISPATCHED', 'DELIVERED'], true)) {
                throw new RuntimeException('Status alokasi saat ini tidak berada pada antrean pemeriksaan QC.');
            }

            // Cegah duplikasi BAST pada tahap yang sama
            $dupStmt = $db->prepare("
                SELECT id FROM qc_bast_records
                WHERE allocation_id = :aid AND stage = :stage
                LIMIT 1
            ");
            $dupStmt->execute([':aid' => $allocId, ':stage' => $stage]);
            if ($dupStmt->fetch()) {
                throw new RuntimeException('Dokumen QC/BAST untuk tahap ' . $stage . ' pada lot ini sudah pernah diterbitkan.');
            }

            $sentQty = (float) $row['committed_qty'];
            if (round($acceptedNetQty + $rejectedQty, 2) > $sentQty) {
                throw new RuntimeException(
                    'Total volume lolos QC + reject tidak boleh melebihi volume komitmen lot (' . number_format($sentQty, 2, ',', '.') . ').'
                );
            }

            $shrinkageQty = max(0.0, round($sentQty - $acceptedNetQty - $rejectedQty, 2));
            $prefixCode = ($stage === 'SEKUNDER_GATE_IN') ? 'QC-IN' : 'BAST-KPS';
            $bastNumber = $prefixCode . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2))) . '-' . $allocId;

            // 1. Simpan Hasil QC / BAST ke qc_bast_records
            $insQc = $db->prepare("
                INSERT INTO qc_bast_records (
                    allocation_id, stage, sent_qty, accepted_net_qty,
                    natural_shrinkage_qty, rejected_qty, bast_doc_number,
                    proof_photo, verified_by, verified_at
                ) VALUES (
                    :aid, :stage, :sent, :acc,
                    :shrink, :rej, :bast,
                    :photo, :uid, NOW()
                )
            ");
            $insQc->execute([
                ':aid'    => $allocId,
                ':stage'  => $stage,
                ':sent'   => $sentQty,
                ':acc'    => $acceptedNetQty,
                ':shrink' => $shrinkageQty,
                ':rej'    => $rejectedQty,
                ':bast'   => $bastNumber,
                ':photo'  => $photoPath,
                ':uid'    => (int) $currentUser['id'],
            ]);

            // 2. Perbarui Status Alokasi
            $db->prepare("UPDATE demand_allocations SET status = 'DELIVERED' WHERE id = :id")
               ->execute([':id' => $allocId]);

            // 3. Jika tahap BUYER_FINAL_BAST, selesaikan status tiket & buat tagihan + split-ledger
            if ($stage === 'BUYER_FINAL_BAST') {
                $unfinishedStmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM demand_allocations da
                    WHERE da.ticket_id = :tid
                      AND da.status NOT IN ('VETOED', 'REASSIGNED', 'DEFAULTED')
                      AND NOT EXISTS (
                          SELECT 1 FROM qc_bast_records q
                          WHERE q.allocation_id = da.id AND q.stage = 'BUYER_FINAL_BAST'
                      )
                ");
                $unfinishedStmt->execute([':tid' => (int) $row['ticket_id']]);
                if ((int) $unfinishedStmt->fetchColumn() === 0) {
                    $db->prepare("
                        UPDATE demand_tickets
                        SET status = 'QC_COMPLETED'
                        WHERE id = :tid AND remaining_qty <= 0
                    ")->execute([':tid' => (int) $row['ticket_id']]);
                }

                // ============================================================
                // INVOICE FINAL SETTLEMENT & SPLIT-LEDGER BERDASARKAN BERAT LOLOS QC
                // ============================================================
                if ($acceptedNetQty > 0) {
                    $buyerUnitPrice = (float) $row['locked_buyer_unit_price'];
                    $primerUnitPrice = (float) ($row['primer_unit_price'] > 0 ? $row['primer_unit_price'] : $row['locked_primer_unit_price']);

                    $buyerGrossVal = round($acceptedNetQty * $buyerUnitPrice, 2);
                    $primerNetVal = round($acceptedNetQty * $primerUnitPrice, 2);
                    $totalMarginVal = max(0.0, round($buyerGrossVal - $primerNetVal, 2));

                    $feePct = (float) $row['operator_fee_pct'];
                    $resPct = (float) $row['reserve_fund_pct'];
                    $totalPct = $feePct + $resPct;

                    $sekunderFeeVal = ($totalPct > 0)
                        ? round($totalMarginVal * ($feePct / $totalPct), 2)
                        : $totalMarginVal;
                    $reserveFundVal = max(0.0, round($totalMarginVal - $sekunderFeeVal, 2));

                    // Cek apakah kontrak memiliki invoice DOWN_PAYMENT yang sudah terbit
                    $dpInvStmt = $db->prepare("
                        SELECT id, payment_status
                        FROM invoices
                        WHERE contract_id = :cid AND invoice_type = 'DOWN_PAYMENT'
                        ORDER BY id ASC
                        LIMIT 1
                    ");
                    $dpInvStmt->execute([':cid' => (int) $row['contract_id']]);
                    $dpInvoice = $dpInvStmt->fetch();

                    $minDpPct = (float) $row['min_dp_pct'];
                    $isFullUpfrontPaid = (
                        $row['buyer_tier'] === 'TIER_1_CBD_DP'
                        && $minDpPct >= 100.0
                        && $dpInvoice
                        && $dpInvoice['payment_status'] === 'PAID_VERIFIED'
                    );

                    $linkedInvoiceId = null;

                    if ($isFullUpfrontPaid) {
                        // Seluruh nilai sudah dibayar penuh di muka melalui DOWN_PAYMENT
                        $linkedInvoiceId = (int) $dpInvoice['id'];
                    } else {
                        // Hitung tagihan pelunasan BAST (FINAL_SETTLEMENT)
                        $billAmount = $buyerGrossVal;
                        if ($row['buyer_tier'] === 'TIER_1_CBD_DP' && $dpInvoice && $minDpPct > 0 && $minDpPct < 100.0) {
                            $billAmount = round($buyerGrossVal * (1 - ($minDpPct / 100)), 2);
                        }

                        if ($billAmount <= 0 && $dpInvoice) {
                            $linkedInvoiceId = (int) $dpInvoice['id'];
                        } else {
                            $finalBill = max(0.01, $billAmount);
                            $dueDays = ($row['buyer_tier'] === 'TIER_2_TOP') ? max(1, (int) $row['top_days']) : 2;
                            $invNumber = 'INV-FIN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2))) . '-' . $allocId;

                            $insInv = $db->prepare("
                                INSERT INTO invoices (
                                    invoice_number, contract_id, ticket_id, invoice_type,
                                    gross_amount, due_date, payment_status
                                ) VALUES (
                                    :inv_no, :cid, :tid, 'FINAL_SETTLEMENT',
                                    :amt, DATE_ADD(CURDATE(), INTERVAL :days DAY), 'UNPAID'
                                )
                            ");
                            $insInv->execute([
                                ':inv_no' => $invNumber,
                                ':cid'    => (int) $row['contract_id'],
                                ':tid'    => (int) $row['ticket_id'],
                                ':amt'    => $finalBill,
                                ':days'   => $dueDays,
                            ]);
                            $linkedInvoiceId = (int) $db->lastInsertId();

                            if ($row['buyer_tier'] === 'TIER_2_TOP') {
                                $db->prepare("
                                    UPDATE buyers
                                    SET current_exposure = current_exposure + :amt
                                    WHERE id = :bid
                                ")->execute([
                                    ':amt' => $finalBill,
                                    ':bid' => (int) $row['buyer_id'],
                                ]);
                            }
                        }
                    }

                    $hasPrimerBank = !empty($row['primer_bank_no']);
                    $primerDisburseStatus = $hasPrimerBank ? 'PENDING_TRANSFER' : 'PENDING_BANK_DATA';
                    $sekunderDisburseStatus = $isFullUpfrontPaid ? 'TRANSFERRED' : 'PENDING_TRANSFER';

                    $insLedger = $db->prepare("
                        INSERT INTO settlement_ledgers (
                            ledger_code, invoice_id, allocation_id, recipient_type,
                            cooperative_id, net_amount, disbursement_status
                        ) VALUES (
                            :lcode, :inv_id, :aid, :rtype,
                            :coop_id, :net, :status
                        )
                    ");

                    // 1. Hak Bersih Koperasi Primer
                    $insLedger->execute([
                        ':lcode'   => 'LDG-PRM-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                        ':inv_id'  => $linkedInvoiceId,
                        ':aid'     => $allocId,
                        ':rtype'   => 'PRIMER_NET',
                        ':coop_id' => (int) $row['primer_id'],
                        ':net'     => $primerNetVal,
                        ':status'  => $primerDisburseStatus,
                    ]);

                    // 2. Fee Operator Koperasi Sekunder
                    if ($sekunderFeeVal > 0) {
                        $insLedger->execute([
                            ':lcode'   => 'LDG-FEE-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                            ':inv_id'  => $linkedInvoiceId,
                            ':aid'     => $allocId,
                            ':rtype'   => 'SEKUNDER_FEE',
                            ':coop_id' => SEKUNDER_COOP_ID,
                            ':net'     => $sekunderFeeVal,
                            ':status'  => $sekunderDisburseStatus,
                        ]);
                    }

                    // 3. Dana Cadangan Risiko Koperasi
                    if ($reserveFundVal > 0) {
                        $insLedger->execute([
                            ':lcode'   => 'LDG-RSV-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                            ':inv_id'  => $linkedInvoiceId,
                            ':aid'     => $allocId,
                            ':rtype'   => 'KOPERASI_RESERVE',
                            ':coop_id' => SEKUNDER_COOP_ID,
                            ':net'     => $reserveFundVal,
                            ':status'  => $sekunderDisburseStatus,
                        ]);
                    }
                }
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'qc_bast_records',
                $allocId,
                'ISSUE_' . $stage,
                ['status' => $row['status']],
                [
                    'bast_doc_number'       => $bastNumber,
                    'stage'                 => $stage,
                    'accepted_net_qty'      => $acceptedNetQty,
                    'rejected_qty'          => $rejectedQty,
                    'natural_shrinkage_qty' => $shrinkageQty,
                ],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Dokumen ' . $bastNumber . ' (' . $stage . ') berhasil diterbitkan'
                . ($stage === 'BUYER_FINAL_BAST' ? ' dan jurnal Split-Ledger telah dibukukan.' : '.');
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

// Antrean Alokasi yang Belum Selesai BUYER_FINAL_BAST
$qcQueue = $db->query("
    SELECT
        da.*,
        dt.ticket_code,
        dt.delivery_date,
        dt.delivery_mode,
        c.contract_number,
        c.selected_grade,
        c.shrinkage_tolerance_pct,
        b.company_name AS buyer_name,
        coop.name AS primer_name,
        p.name AS product_name,
        p.unit,
        (
            SELECT COUNT(*) FROM qc_bast_records q
            WHERE q.allocation_id = da.id AND q.stage = 'SEKUNDER_GATE_IN'
        ) AS has_gate_in
    FROM demand_allocations da
    INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN cooperatives coop ON da.primer_id = coop.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    WHERE da.status IN ('APPROVED_BY_SEKUNDER', 'DISPATCHED', 'DELIVERED')
      AND NOT EXISTS (
          SELECT 1 FROM qc_bast_records q
          WHERE q.allocation_id = da.id AND q.stage = 'BUYER_FINAL_BAST'
      )
    ORDER BY dt.delivery_date ASC, da.id ASC
")->fetchAll();

// Riwayat QC & BAST yang Sudah Terbit
$issuedBasts = $db->query("
    SELECT
        q.*,
        da.allocation_lot_code,
        da.committed_qty,
        c.contract_number,
        c.selected_grade,
        b.company_name AS buyer_name,
        coop.name AS primer_name,
        p.name AS product_name,
        p.unit,
        u.full_name AS verifier_name
    FROM qc_bast_records q
    INNER JOIN demand_allocations da ON q.allocation_id = da.id
    INNER JOIN demand_tickets dt ON da.ticket_id = dt.id
    INNER JOIN contracts c ON dt.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN cooperatives coop ON da.primer_id = coop.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    INNER JOIN users u ON q.verified_by = u.id
    ORDER BY q.verified_at DESC, q.id DESC
    LIMIT 20
")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .qc-summary-pill {
    font-size: 0.81rem;
    color: var(--text-secondary);
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Antrean Kedatangan Barang &amp; Pemeriksaan QC / BAST</h2>
    <span class="badge badge-warning"><?= count($qcQueue) ?> Lot Menunggu BAST</span>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Kode Lot &amp; Kontrak</th>
          <th>Koperasi Primer</th>
          <th>Tujuan Buyer</th>
          <th>Komoditas &amp; Volume</th>
          <th>Mode Kirim &amp; H-2</th>
          <th>Status</th>
          <th>Aksi QC</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($qcQueue)): ?>
          <tr>
            <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Tidak ada lot pengiriman yang menunggu pemeriksaan QC / BAST saat ini.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($qcQueue as $q): ?>
            <?php
              $defaultStage = ($q['delivery_mode'] === 'SEKUNDER_WAREHOUSE' && (int) $q['has_gate_in'] === 0)
                  ? 'SEKUNDER_GATE_IN'
                  : 'BUYER_FINAL_BAST';
            ?>
            <tr>
              <td>
                <strong><?= e($q['allocation_lot_code']) ?></strong><br>
                <small style="color: var(--text-muted);"><?= e($q['contract_number']) ?></small>
              </td>
              <td><?= e($q['primer_name']) ?></td>
              <td><?= e($q['buyer_name']) ?></td>
              <td>
                <strong><?= e($q['product_name']) ?></strong><br>
                Komitmen: <strong><?= number_format((float) $q['committed_qty'], 2, ',', '.') ?> <?= e($q['unit']) ?></strong>
                (Grade: <?= e($q['selected_grade']) ?>)
              </td>
              <td class="qc-summary-pill">
                Mode: <strong><?= e($q['delivery_mode']) ?></strong><br>
                H-2: <?= e($q['h2_checkin_status']) ?> | Kirim: <?= e($q['delivery_date']) ?>
              </td>
              <td>
                <span class="badge badge-info"><?= e($q['status']) ?></span>
                <?php if ((int) $q['has_gate_in'] > 0): ?>
                  <br><small style="color: var(--brand-primary);">Gate-In QC Selesai</small>
                <?php endif; ?>
              </td>
              <td>
                <button
                  type="button"
                  class="btn btn-primary btn-sm"
                  onclick='openQcModal(<?= json_encode([
                      "allocation_id"   => (int) $q["id"],
                      "lot_code"        => $q["allocation_lot_code"],
                      "primer_name"     => $q["primer_name"],
                      "product_name"    => $q["product_name"],
                      "unit"            => $q["unit"],
                      "committed_qty"   => (float) $q["committed_qty"],
                      "selected_grade"  => $q["selected_grade"],
                      "default_stage"   => $defaultStage,
                  ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                  Input QC &amp; Terbitkan BAST
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Riwayat Dokumen QC Gate-In &amp; BAST Terbit</h2>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Nomor Dokumen &amp; Tahap</th>
          <th>Primer &amp; Buyer</th>
          <th>Komoditas</th>
          <th>Hasil Timbangan QC</th>
          <th>Verifikator</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($issuedBasts)): ?>
          <tr>
            <td colspan="5" style="text-align: center; color: var(--text-muted);">Belum ada dokumen QC / BAST yang diterbitkan.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($issuedBasts as $b): ?>
            <tr>
              <td>
                <strong><?= e($b['bast_doc_number']) ?></strong><br>
                <span class="badge <?= $b['stage'] === 'BUYER_FINAL_BAST' ? 'badge-success' : 'badge-info' ?>">
                  <?= e($b['stage']) ?>
                </span>
              </td>
              <td>
                Dari: <strong><?= e($b['primer_name']) ?></strong><br>
                Ke: <?= e($b['buyer_name']) ?>
              </td>
              <td>
                <?= e($b['product_name']) ?><br>
                <small>Lot: <?= e($b['allocation_lot_code']) ?> (Grade <?= e($b['selected_grade']) ?>)</small>
              </td>
              <td class="qc-summary-pill">
                Kirim: <?= number_format((float) $b['sent_qty'], 2, ',', '.') ?> <?= e($b['unit']) ?> &bull;
                Lolos Bersih: <strong style="color: var(--brand-primary);"><?= number_format((float) $b['accepted_net_qty'], 2, ',', '.') ?> <?= e($b['unit']) ?></strong><br>
                Reject: <?= number_format((float) $b['rejected_qty'], 2, ',', '.') ?> | Susut Alami: <?= number_format((float) $b['natural_shrinkage_qty'], 2, ',', '.') ?>
                <?php if (!empty($b['proof_photo']) && $b['proof_photo'] !== '-'): ?>
                  <br><a href="<?= e(BASE_URL . '/' . $b['proof_photo']) ?>" target="_blank" rel="noopener">Lihat Bukti Foto QC</a>
                <?php endif; ?>
              </td>
              <td>
                <?= e($b['verifier_name']) ?><br>
                <small style="color: var(--text-muted);"><?= e($b['verified_at']) ?></small>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Input Hasil QC & Terbitkan BAST -->
<div id="modalRecordQc" class="modal-backdrop">
  <div class="modal-box" style="max-width: 580px;">
    <div class="modal-header">
      <h3 class="card-title" id="qcModalTitle">Input Pemeriksaan QC &amp; BAST</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeQcModal()">Tutup</button>
    </div>
    <form method="POST" action="" enctype="multipart/form-data">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="record_qc_bast">
      <input type="hidden" name="allocation_id" id="qc_allocation_id">

      <div class="form-group">
        <label class="form-label">Tahapan Dokumen QC / BAST</label>
        <select name="stage" id="qc_stage" class="form-control" required>
          <option value="BUYER_FINAL_BAST">BUYER_FINAL_BAST (BAST Akhir — Terbitkan Tagihan &amp; Split-Ledger)</option>
          <option value="SEKUNDER_GATE_IN">SEKUNDER_GATE_IN (Pemeriksaan Masuk Gudang Hub Sekunder)</option>
        </select>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" id="qc_acc_lbl">Volume Lolos QC Bersih (Dasar Tagihan &amp; Cair)</label>
          <input type="number" name="accepted_net_qty" id="qc_accepted_qty" class="form-control" min="0" step="0.01" oninput="syncQcShrinkage()" required>
        </div>
        <div class="form-group">
          <label class="form-label">Volume Ditolak / Reject</label>
          <input type="number" name="rejected_qty" id="qc_rejected_qty" class="form-control" min="0" step="0.01" value="0" oninput="syncQcShrinkage()" required>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Estimasi Susut Alami Otomatis (Komitmen - Lolos - Reject)</label>
        <input type="text" id="qc_shrinkage_preview" class="form-control" readonly style="background: var(--bg-subtle);">
      </div>

      <div class="form-group">
        <label class="form-label">Foto Bukti Timbangan / Mutu Barang (Opsional, JPG/PNG/PDF)</label>
        <input type="file" name="qc_photo" class="form-control" accept=".jpg,.jpeg,.png,.webp,.pdf">
      </div>

      <div class="form-group">
        <label class="form-label">Catatan Pengesahan QC / BAST (Wajib Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Penimbangan dan pemeriksaan mutu selesai sesuai spesifikasi kontrak"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeQcModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Sahkan QC &amp; Terbitkan BAST</button>
      </div>
    </form>
  </div>
</div>

<script>
  let currentCommittedQty = 0;
  let currentUnitLabel = '';

  function syncQcShrinkage() {
    const acc = parseFloat(document.getElementById('qc_accepted_qty').value) || 0;
    const rej = parseFloat(document.getElementById('qc_rejected_qty').value) || 0;
    const shrink = Math.max(0, currentCommittedQty - acc - rej);
    document.getElementById('qc_shrinkage_preview').value =
      shrink.toFixed(2) + ' ' + currentUnitLabel + ' (dari komitmen ' + currentCommittedQty.toFixed(2) + ' ' + currentUnitLabel + ')';
  }

  function openQcModal(data) {
    currentCommittedQty = parseFloat(data.committed_qty) || 0;
    currentUnitLabel = data.unit || '';

    document.getElementById('qcModalTitle').textContent = 'QC & BAST: ' + data.lot_code + ' (' + data.primer_name + ')';
    document.getElementById('qc_allocation_id').value = data.allocation_id;
    document.getElementById('qc_stage').value = data.default_stage || 'BUYER_FINAL_BAST';
    document.getElementById('qc_acc_lbl').textContent = 'Volume Lolos QC Bersih (' + currentUnitLabel + ')';
    document.getElementById('qc_accepted_qty').value = currentCommittedQty.toFixed(2);
    document.getElementById('qc_rejected_qty').value = '0.00';
    syncQcShrinkage();

    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalRecordQc');
    } else {
      document.getElementById('modalRecordQc').classList.add('open');
    }
  }

  function closeQcModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalRecordQc');
    } else {
      document.getElementById('modalRecordQc').classList.remove('open');
    }
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>