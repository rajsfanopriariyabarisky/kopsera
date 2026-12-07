<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'RFQ & Kontrak Komersial Buyer';

$networkReady = isNetworkReadyForContracts($db);
$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if (!$networkReady) {
            throw new RuntimeException('Operasional terkunci: Minimal harus ada ' . MIN_VERIFIED_PRIMERS . ' Koperasi Primer terverifikasi.');
        }

        if ($action === 'lock_and_publish_contract') {
            $contractId = (int) ($_POST['contract_id'] ?? 0);
            $pricingScheme = $_POST['pricing_scheme'] ?? 'FIXED_LOCKED';
            $buyerUnitPrice = (float) ($_POST['locked_buyer_unit_price'] ?? 0);
            $operatorFeePct = (float) ($_POST['operator_fee_pct'] ?? DEFAULT_OPERATOR_FEE_PCT);
            $reserveFundPct = (float) ($_POST['reserve_fund_pct'] ?? DEFAULT_RESERVE_FUND_PCT);
            $shrinkagePct = (float) ($_POST['shrinkage_tolerance_pct'] ?? DEFAULT_SHRINKAGE_TOLERANCE_PCT);
            $collarMin = ($_POST['collar_min_price'] ?? '') !== '' ? (float) $_POST['collar_min_price'] : null;
            $collarMax = ($_POST['collar_max_price'] ?? '') !== '' ? (float) $_POST['collar_max_price'] : null;
            $terminCount = max(1, min(24, (int) ($_POST['termin_count'] ?? 1)));
            $deliveryMode = $_POST['delivery_mode'] ?? 'SEKUNDER_WAREHOUSE';
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($buyerUnitPrice <= 0) {
                throw new RuntimeException('Harga jual kontrak ke Buyer harus lebih dari 0.');
            }
            if ($operatorFeePct < 0 || $operatorFeePct > 50 || $reserveFundPct < 0 || $reserveFundPct > 10) {
                throw new RuntimeException('Persentase fee operator atau dana cadangan berada di luar batas wajar.');
            }
            if (!in_array($pricingScheme, ['FIXED_LOCKED', 'INDEXED_COLLAR'], true)) {
                throw new RuntimeException('Skema penguncian harga tidak valid.');
            }
            if ($pricingScheme === 'INDEXED_COLLAR' && ($collarMin === null || $collarMax === null || $collarMin >= $collarMax)) {
                throw new RuntimeException('Untuk skema INDEXED_COLLAR, harga batas bawah harus lebih kecil dari batas atas.');
            }
            if (!in_array($deliveryMode, ['SEKUNDER_WAREHOUSE', 'DIRECT_DROP_WHITELABEL'], true)) {
                throw new RuntimeException('Mode pengiriman tidak valid.');
            }
            if ($reason === '') {
                throw new RuntimeException('Catatan penetapan kontrak wajib diisi untuk audit log.');
            }

            // Ambil data kontrak & Buyer
            $stmtC = $db->prepare("
                SELECT c.*, b.tier, b.min_dp_pct, b.credit_limit, b.current_exposure, b.verification_status AS buyer_status
                FROM contracts c
                INNER JOIN buyers b ON c.buyer_id = b.id
                WHERE c.id = :id
                LIMIT 1
            ");
            $stmtC->execute([':id' => $contractId]);
            $contract = $stmtC->fetch();

            if (!$contract) {
                throw new RuntimeException('Data RFQ / Kontrak tidak ditemukan.');
            }
            if ($contract['buyer_status'] !== 'VERIFIED') {
                throw new RuntimeException('Akun Buyer belum berstatus VERIFIED.');
            }
            if (!in_array($contract['status'], ['DRAFT_RFQ', 'COUNTER_OFFER'], true)) {
                throw new RuntimeException('Kontrak ini sudah terkunci (Price Locked) dan tidak dapat diubah parameternya.');
            }

            // Hitung harga bersih diterima Primer (dipotong fee operator & dana cadangan koperasi)
            $totalDeductionPct = $operatorFeePct + $reserveFundPct;
            $primerUnitPrice = round($buyerUnitPrice * (1 - ($totalDeductionPct / 100)), 2);

            // Anti-Rugi: Cek HPP terendah Primer yang mampu menyuplai produk ini
            $hppStmt = $db->prepare("
                SELECT MIN(base_price_min)
                FROM primer_product_capabilities
                WHERE product_id = :pid AND is_active = 1 AND base_price_min > 0
            ");
            $hppStmt->execute([':pid' => (int) $contract['product_id']]);
            $minPrimerBase = $hppStmt->fetchColumn();

            if ($minPrimerBase !== false && $minPrimerBase !== null && $primerUnitPrice < (float) $minPrimerBase) {
                throw new RuntimeException(
                    'Harga bersih ke Primer (' . formatRupiah($primerUnitPrice) . ') berada di bawah harga dasar minimum Primer (' . formatRupiah($minPrimerBase) . '). Naikkan harga Buyer atau sesuaikan persentase fee.'
                );
            }

            $totalQty = (float) $contract['total_qty'];
            $grossContractValue = round($totalQty * $buyerUnitPrice, 2);

            // Validasi Plafon Kredit untuk Buyer Tier 2 (TOP)
            if ($contract['tier'] === 'TIER_2_TOP') {
                $availableCredit = (float) $contract['credit_limit'] - (float) $contract['current_exposure'];
                if ($grossContractValue > $availableCredit) {
                    throw new RuntimeException(
                        'Nilai kontrak (' . formatRupiah($grossContractValue) . ') melebihi sisa plafon kredit Buyer (' . formatRupiah($availableCredit) . ').'
                    );
                }
            }

            // Untuk Sistem Putus, termin wajib 1 kali pengiriman
            if ($contract['contract_type'] === 'PUTUS') {
                $terminCount = 1;
            }

            $db->beginTransaction();

            // Tentukan status awal kontrak: WAITING_DP jika Tier 1 wajib DP, atau ACTIVE jika Tier 2 TOP
            $requiresDp = ($contract['tier'] === 'TIER_1_CBD_DP' && (float) $contract['min_dp_pct'] > 0);
            $newContractStatus = $requiresDp ? 'WAITING_DP' : 'ACTIVE';

            $updContract = $db->prepare("
                UPDATE contracts
                SET pricing_scheme = :scheme,
                    locked_buyer_unit_price = :buyer_price,
                    locked_primer_unit_price = :primer_price,
                    operator_fee_pct = :fee_pct,
                    reserve_fund_pct = :res_pct,
                    collar_min_price = :c_min,
                    collar_max_price = :c_max,
                    shrinkage_tolerance_pct = :shrink_pct,
                    status = :status,
                    locked_at = NOW()
                WHERE id = :id
            ");
            $updContract->execute([
                ':scheme'       => $pricingScheme,
                ':buyer_price'  => $buyerUnitPrice,
                ':primer_price' => $primerUnitPrice,
                ':fee_pct'      => $operatorFeePct,
                ':res_pct'      => $reserveFundPct,
                ':c_min'        => $pricingScheme === 'INDEXED_COLLAR' ? $collarMin : null,
                ':c_max'        => $pricingScheme === 'INDEXED_COLLAR' ? $collarMax : null,
                ':shrink_pct'   => $shrinkagePct,
                ':status'       => $newContractStatus,
                ':id'           => $contractId,
            ]);

            // Jika Tier 1 Wajib DP, terbitkan invoice DOWN_PAYMENT otomatis
            if ($requiresDp) {
                $dpAmount = round($grossContractValue * ((float) $contract['min_dp_pct'] / 100), 2);
                $invNumber = 'INV-DP-' . date('Ymd') . '-' . str_pad((string) $contractId, 4, '0', STR_PAD_LEFT);

                $insInv = $db->prepare("
                    INSERT INTO invoices (
                        invoice_number, contract_id, invoice_type, gross_amount, due_date, payment_status
                    ) VALUES (
                        :inv_no, :cid, 'DOWN_PAYMENT', :amount, DATE_ADD(CURDATE(), INTERVAL 2 DAY), 'UNPAID'
                    )
                ");
                $insInv->execute([
                    ':inv_no' => $invNumber,
                    ':cid'    => $contractId,
                    ':amount' => $dpAmount,
                ]);
            } else {
                // Tier 2 TOP: Tambahkan exposure piutang Buyer
                $updExp = $db->prepare("
                    UPDATE buyers
                    SET current_exposure = current_exposure + :val
                    WHERE id = :bid
                ");
                $updExp->execute([
                    ':val' => $grossContractValue,
                    ':bid' => (int) $contract['buyer_id'],
                ]);
            }

            // Pecah kontrak menjadi N Demand Tickets (Termin pengiriman)
            $startTs = strtotime($contract['start_date']);
            $endTs = strtotime($contract['end_date']);
            $intervalSec = ($terminCount > 1 && $endTs > $startTs)
                ? (int) floor(($endTs - $startTs) / ($terminCount - 1))
                : 0;

            $baseTerminQty = floor(($totalQty / $terminCount) * 100) / 100;
            $allocatedSoFar = 0.0;

            $insTicket = $db->prepare("
                INSERT INTO demand_tickets (
                    ticket_code, contract_id, termin_number, delivery_date, delivery_mode,
                    total_qty, remaining_qty, primer_unit_price, status
                ) VALUES (
                    :tcode, :cid, :tnum, :ddate, :dmode,
                    :tqty, :rqty, :pprice, 'OPEN'
                )
            ");

            for ($i = 1; $i <= $terminCount; $i++) {
                $qtyThisTermin = ($i === $terminCount)
                    ? round($totalQty - $allocatedSoFar, 2)
                    : $baseTerminQty;
                $allocatedSoFar = round($allocatedSoFar + $qtyThisTermin, 2);

                $deliveryDate = ($i === 1)
                    ? $contract['start_date']
                    : date('Y-m-d', $startTs + ($intervalSec * ($i - 1)));

                $ticketCode = 'TKT-' . $contract['contract_number'] . '-T' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);

                $insTicket->execute([
                    ':tcode'  => $ticketCode,
                    ':cid'    => $contractId,
                    ':tnum'   => $i,
                    ':ddate'  => $deliveryDate,
                    ':dmode'  => $deliveryMode,
                    ':tqty'   => $qtyThisTermin,
                    ':rqty'   => $qtyThisTermin,
                    ':pprice' => $primerUnitPrice,
                ]);
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'contracts',
                $contractId,
                'PRICE_LOCK_AND_PUBLISH_TICKETS',
                ['status' => $contract['status']],
                [
                    'status'              => $newContractStatus,
                    'locked_buyer_price'  => $buyerUnitPrice,
                    'locked_primer_price' => $primerUnitPrice,
                    'operator_fee_pct'    => $operatorFeePct,
                    'termin_count'        => $terminCount,
                ],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Kontrak ' . $contract['contract_number'] . ' berhasil dikunci (Price Locked) dan ' . $terminCount . ' Demand Ticket telah diterbitkan ke jaringan Primer.';
        } elseif ($action === 'reject_rfq') {
            $contractId = (int) ($_POST['contract_id'] ?? 0);
            $reason = trim($_POST['audit_reason'] ?? '');
            if ($reason === '') {
                throw new RuntimeException('Alasan penolakan RFQ wajib diisi.');
            }

            $db->beginTransaction();
            $upd = $db->prepare("UPDATE contracts SET status = 'CANCELLED' WHERE id = :id AND status IN ('DRAFT_RFQ', 'COUNTER_OFFER')");
            $upd->execute([':id' => $contractId]);

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'contracts',
                $contractId,
                'REJECT_BUYER_RFQ',
                null,
                ['status' => 'CANCELLED'],
                $reason
            );
            $db->commit();
            $flashSuccess = 'Permintaan RFQ berhasil dibatalkan.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$contracts = $db->query("
    SELECT
        c.*,
        b.company_name AS buyer_name,
        b.masked_code AS buyer_masked_code,
        b.tier AS buyer_tier,
        b.min_dp_pct,
        b.credit_limit,
        b.current_exposure,
        p.name AS product_name,
        p.unit,
        p.category_type,
        p.last_api_price,
        (SELECT MIN(base_price_min) FROM primer_product_capabilities WHERE product_id = c.product_id AND is_active = 1) AS min_primer_hpp,
        (SELECT COUNT(*) FROM demand_tickets dt WHERE dt.contract_id = c.id) AS ticket_count
    FROM contracts c
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN products_catalog p ON c.product_id = p.id
    ORDER BY FIELD(c.status, 'DRAFT_RFQ', 'COUNTER_OFFER', 'WAITING_DP', 'ACTIVE', 'PRICE_LOCKED', 'COMPLETED', 'BREACHED', 'CANCELLED'), c.created_at DESC
")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .calc-preview {
    background: var(--bg-subtle);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-sm);
    padding: 0.85rem;
    margin-bottom: 1rem;
    font-size: 0.84rem;
  }
  .calc-row {
    display: flex;
    justify-content: space-between;
    padding: 0.2rem 0;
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
    <h2 class="card-title">Daftar Permintaan (RFQ) & Kontrak Buyer (Putus vs. Kontrak)</h2>
    <span class="badge badge-neutral">Total: <?= count($contracts) ?> Dokumen</span>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>No. Kontrak & Skema</th>
          <th>Perusahaan Buyer</th>
          <th>Produk & Grade</th>
          <th>Volume & Jadwal</th>
          <th>Harga Buyer / Primer</th>
          <th>Status</th>
          <th>Aksi Operator</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($contracts)): ?>
          <tr>
            <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada pengajuan RFQ dari Buyer.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($contracts as $ct): ?>
            <?php
              $isEditable = in_array($ct['status'], ['DRAFT_RFQ', 'COUNTER_OFFER'], true);
              $refBase = $ct['last_api_price'] ?? $ct['min_primer_hpp'] ?? $ct['locked_buyer_unit_price'];
            ?>
            <tr>
              <td>
                <strong><?= e($ct['contract_number']) ?></strong><br>
                <span class="badge <?= $ct['contract_type'] === 'KONTRAK' ? 'badge-info' : 'badge-neutral' ?>">
                  Sistem <?= e($ct['contract_type']) ?>
                </span>
              </td>
              <td>
                <strong><?= e($ct['buyer_name']) ?></strong><br>
                <small style="color: var(--text-muted);"><?= e($ct['buyer_masked_code']) ?> | <?= e($ct['buyer_tier']) ?></small>
              </td>
              <td>
                <?= e($ct['product_name']) ?><br>
                <small style="color: var(--text-secondary);">Grade: <strong><?= e($ct['selected_grade']) ?></strong></small>
              </td>
              <td>
                <strong><?= number_format((float) $ct['total_qty'], 0, ',', '.') ?> <?= e($ct['unit']) ?></strong><br>
                <small style="color: var(--text-muted);"><?= e($ct['start_date']) ?> s/d <?= e($ct['end_date']) ?></small>
              </td>
              <td>
                Buyer: <strong><?= formatRupiah($ct['locked_buyer_unit_price']) ?></strong><br>
                <?php if (!$isEditable): ?>
                  Primer: <strong style="color: var(--brand-primary);"><?= formatRupiah($ct['locked_primer_unit_price']) ?></strong>
                  <small style="color: var(--text-muted);">(Fee <?= number_format((float) $ct['operator_fee_pct'], 1) ?>%)</small>
                <?php else: ?>
                  <small style="color: var(--text-muted);">Acuan API/HPP: <?= formatRupiah($refBase) ?></small>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge <?= $isEditable ? 'badge-warning' : 'badge-success' ?>"><?= e($ct['status']) ?></span>
                <?php if ((int) $ct['ticket_count'] > 0): ?>
                  <br><small style="color: var(--text-muted);"><?= (int) $ct['ticket_count'] ?> Tiket Terbit</small>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($isEditable): ?>
                  <button
                    type="button"
                    class="btn btn-primary btn-sm"
                    onclick='openLockContractModal(<?= json_encode([
                        "id"              => (int) $ct["id"],
                        "contract_number" => $ct["contract_number"],
                        "contract_type"   => $ct["contract_type"],
                        "buyer_name"      => $ct["buyer_name"],
                        "buyer_tier"      => $ct["buyer_tier"],
                        "min_dp_pct"      => (float) $ct["min_dp_pct"],
                        "product_name"    => $ct["product_name"],
                        "unit"            => $ct["unit"],
                        "total_qty"       => (float) $ct["total_qty"],
                        "buyer_price"     => (float) $ct["locked_buyer_unit_price"],
                        "min_primer_hpp"  => (float) ($ct["min_primer_hpp"] ?? 0),
                    ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                    Atur Fee & Price Lock
                  </button>
                <?php else: ?>
                  <a href="<?= e(BASE_URL . '/sekunder/demand_tickets.php?contract_id=' . (int) $ct['id']) ?>" class="btn btn-secondary btn-sm">
                    Lihat Tiket
                  </a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Pengaturan Margin Sekunder, Price Lock & Penerbitan Demand Ticket -->
<div id="modalLockContract" class="modal-backdrop">
  <div class="modal-box" style="max-width: 620px;">
    <div class="modal-header">
      <h3 class="card-title" id="lockModalTitle">Atur Fee Operator & Price Lock</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalLockContract">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="lock_and_publish_contract">
      <input type="hidden" name="contract_id" id="lock_contract_id">

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" for="lock_buyer_price">Harga Final ke Buyer (Rp / <span id="lock_unit_lbl">unit</span>)</label>
          <input type="number" name="locked_buyer_unit_price" id="lock_buyer_price" class="form-control" min="1" step="1" oninput="recalcContractPreview()" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="lock_pricing_scheme">Mekanisme Harga Kontrak</label>
          <select name="pricing_scheme" id="lock_pricing_scheme" class="form-control" onchange="toggleCollarInputs()" required>
            <option value="FIXED_LOCKED">FIXED_LOCKED (Harga Mati Terkunci)</option>
            <option value="INDEXED_COLLAR">INDEXED_COLLAR (Ikut API dengan Batas Atas/Bawah)</option>
          </select>
        </div>
      </div>

      <div id="collarInputsBox" class="form-grid" style="display: none;">
        <div class="form-group">
          <label class="form-label">Batas Bawah Harga Collar (Rp)</label>
          <input type="number" name="collar_min_price" id="lock_collar_min" class="form-control" min="1" step="1">
        </div>
        <div class="form-group">
          <label class="form-label">Batas Atas Harga Collar (Rp)</label>
          <input type="number" name="collar_max_price" id="lock_collar_max" class="form-control" min="1" step="1">
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" for="lock_fee_pct">Fee Operator Sekunder (%)</label>
          <input type="number" name="operator_fee_pct" id="lock_fee_pct" class="form-control" min="0" max="50" step="0.5" value="<?= DEFAULT_OPERATOR_FEE_PCT ?>" oninput="recalcContractPreview()" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="lock_res_pct">Dana Cadangan Risiko (%)</label>
          <input type="number" name="reserve_fund_pct" id="lock_res_pct" class="form-control" min="0" max="10" step="0.5" value="<?= DEFAULT_RESERVE_FUND_PCT ?>" oninput="recalcContractPreview()" required>
        </div>
      </div>

      <div class="calc-preview">
        <div class="calc-row">
          <span>Harga Bersih Diterima Primer (setelah fee & cadangan):</span>
          <strong id="prev_primer_unit" style="color: var(--brand-primary);">Rp 0</strong>
        </div>
        <div class="calc-row">
          <span>Batas Minimum HPP Primer di Katalog:</span>
          <strong id="prev_min_hpp">Rp 0</strong>
        </div>
        <div class="calc-row">
          <span>Total Nilai Kontrak Bruto Buyer:</span>
          <strong id="prev_gross_total">Rp 0</strong>
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" for="lock_termin_count">Jumlah Termin Pengiriman</label>
          <input type="number" name="termin_count" id="lock_termin_count" class="form-control" min="1" max="24" value="1" required>
          <span class="form-hint" id="termin_hint">Sistem Putus otomatis 1 kali pengiriman.</span>
        </div>
        <div class="form-group">
          <label class="form-label" for="lock_delivery_mode">Jalur Logistik & Surat Jalan</label>
          <select name="delivery_mode" id="lock_delivery_mode" class="form-control" required>
            <option value="SEKUNDER_WAREHOUSE">Konsolidasi Gudang Sekunder Garut</option>
            <option value="DIRECT_DROP_WHITELABEL">Direct Drop White-Label (Surat Jalan Sekunder)</option>
          </select>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label" for="lock_shrinkage">Toleransi Susut Perjalanan (%)</label>
        <input type="number" name="shrinkage_tolerance_pct" id="lock_shrinkage" class="form-control" min="0" max="15" step="0.5" value="<?= DEFAULT_SHRINKAGE_TOLERANCE_PCT ?>" required>
      </div>

      <div class="form-group">
        <label class="form-label" for="lock_reason">Catatan Kesepakatan Kontrak (Wajib Audit Log)</label>
        <textarea name="audit_reason" id="lock_reason" class="form-control" rows="2" required placeholder="Contoh: Harga disepakati dengan PIC Buyer, fee operator 8%, tiket dibuka ke jaringan Primer Garut"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalLockContract">Batal</button>
        <button type="submit" class="btn btn-primary">Kunci Harga & Terbitkan Tiket</button>
      </div>
    </form>
  </div>
</div>

<script>
  let activeContractData = null;

  function toggleCollarInputs() {
    const scheme = document.getElementById('lock_pricing_scheme').value;
    document.getElementById('collarInputsBox').style.display = (scheme === 'INDEXED_COLLAR') ? 'grid' : 'none';
  }

  function recalcContractPreview() {
    if (!activeContractData) return;
    const buyerPrice = parseFloat(document.getElementById('lock_buyer_price').value) || 0;
    const feePct = parseFloat(document.getElementById('lock_fee_pct').value) || 0;
    const resPct = parseFloat(document.getElementById('lock_res_pct').value) || 0;

    const netPrimer = buyerPrice * (1 - ((feePct + resPct) / 100));
    const grossTotal = buyerPrice * activeContractData.total_qty;

    const elPrimer = document.getElementById('prev_primer_unit');
    elPrimer.textContent = Kopsera.formatRupiah(netPrimer) + ' / ' + activeContractData.unit;
    elPrimer.style.color = (activeContractData.min_primer_hpp > 0 && netPrimer < activeContractData.min_primer_hpp)
      ? 'var(--danger-text)'
      : 'var(--brand-primary)';

    document.getElementById('prev_gross_total').textContent = Kopsera.formatRupiah(grossTotal);
  }

  function openLockContractModal(data) {
    activeContractData = data;
    document.getElementById('lockModalTitle').textContent = 'Kunci Kontrak ' + data.contract_number + ' (' + data.buyer_name + ')';
    document.getElementById('lock_contract_id').value = data.id;
    document.getElementById('lock_unit_lbl').textContent = data.unit;
    document.getElementById('lock_buyer_price').value = data.buyer_price;
    document.getElementById('prev_min_hpp').textContent = data.min_primer_hpp > 0
      ? Kopsera.formatRupiah(data.min_primer_hpp) + ' / ' + data.unit
      : 'Mengikuti HPP Batch';

    const terminInput = document.getElementById('lock_termin_count');
    const terminHint = document.getElementById('termin_hint');
    if (data.contract_type === 'PUTUS') {
      terminInput.value = 1;
      terminInput.readOnly = true;
      terminHint.textContent = 'Sistem Putus dikunci 1 kali pengiriman.';
    } else {
      terminInput.value = 2;
      terminInput.readOnly = false;
      terminHint.textContent = 'Sistem Kontrak dapat dipecah menjadi beberapa jadwal pengiriman berkala.';
    }

    document.getElementById('lock_reason').value = '';
    toggleCollarInputs();
    recalcContractPreview();
    Kopsera.openModal('modalLockContract');
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>