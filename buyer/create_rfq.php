<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_BUYER], true);
$buyerId = (int) $currentUser['buyer_id'];
$pageTitle = 'Ajukan Permintaan Pengadaan (RFQ)';

$networkReady = isNetworkReadyForContracts($db);
$isTier2 = (($currentUser['buyer_tier'] ?? '') === 'TIER_2_TOP');
$availableCredit = max(0.0, (float) ($currentUser['credit_limit'] ?? 0) - (float) ($currentUser['current_exposure'] ?? 0));
$minDpPct = (float) ($currentUser['min_dp_pct'] ?? 100);

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();

    try {
        if (!$networkReady) {
            throw new RuntimeException('Layanan pengajuan RFQ baru sedang ditahan sementara hingga kesiapan jaringan Koperasi Primer memenuhi batas minimal.');
        }

        $productId = (int) ($_POST['product_id'] ?? 0);
        $primerId = (int) ($_POST['primer_id'] ?? 0);
        $contractType = $_POST['contract_type'] ?? 'PUTUS';
        $selectedGrade = trim($_POST['selected_grade'] ?? '');
        $totalQty = round((float) ($_POST['total_qty'] ?? 0), 2);
        $targetUnitPrice = round((float) ($_POST['target_unit_price'] ?? 0), 2);
        $startDate = trim($_POST['start_date'] ?? '');
        $endDate = trim($_POST['end_date'] ?? '');

        if ($productId <= 0 || $selectedGrade === '' || $totalQty <= 0 || $targetUnitPrice <= 0 || $startDate === '') {
            throw new RuntimeException('Lengkapi komoditas/produk, grade mutu, volume kebutuhan, harga penawaran, dan tanggal pengiriman.');
        }
        if ($primerId <= 0) {
            throw new RuntimeException('Pilih Koperasi Primer mitra kontrak langsung.');
        }
        if (!in_array($contractType, ['PUTUS', 'KONTRAK'], true)) {
            throw new RuntimeException('Skema pengadaan tidak valid.');
        }

        if ($contractType === 'PUTUS') {
            $endDate = $startDate;
        } else {
            if ($endDate === '' || strtotime($endDate) < strtotime($startDate)) {
                throw new RuntimeException('Untuk skema Kontrak Berkala, tanggal berakhir wajib sama atau setelah tanggal mulai kirim.');
            }
        }

        // Pastikan produk aktif dan tersedia di jaringan koperasi
        $pStmt = $db->prepare("
            SELECT pc.id, pc.name, pc.unit, COUNT(ppc.id) AS active_suppliers
            FROM products_catalog pc
            INNER JOIN primer_product_capabilities ppc ON ppc.product_id = pc.id AND ppc.is_active = 1
            WHERE pc.id = :pid AND pc.is_active = 1
            GROUP BY pc.id
            LIMIT 1
        ");
        $pStmt->execute([':pid' => $productId]);
        $product = $pStmt->fetch();

        if (!$product || (int) $product['active_suppliers'] < 1) {
            throw new RuntimeException('Komoditas atau produk yang dipilih belum tersedia di katalog aktif.');
        }

        $primerStmt = $db->prepare("
            SELECT c.id, c.parent_sekunder_id
            FROM cooperatives c
            INNER JOIN primer_product_capabilities ppc
                ON ppc.primer_id = c.id
               AND ppc.product_id = :pid
               AND ppc.is_active = 1
            INNER JOIN cooperatives sek
                ON sek.id = c.parent_sekunder_id
               AND sek.type = 'SEKUNDER'
               AND sek.verification_status = 'VERIFIED'
            WHERE c.id = :primer_id
              AND c.type = 'PRIMER'
              AND c.verification_status = 'VERIFIED'
            LIMIT 1
        ");
        $primerStmt->execute([':pid' => $productId, ':primer_id' => $primerId]);
        $primer = $primerStmt->fetch();
        if (!$primer) {
            throw new RuntimeException('Koperasi Primer yang dipilih tidak aktif, tidak menyediakan komoditas tersebut, atau Sekundernya belum terverifikasi.');
        }
        $sekunderId = (int) $primer['parent_sekunder_id'];

        $estimatedGross = round($totalQty * $targetUnitPrice, 2);
        if ($isTier2 && $estimatedGross > $availableCredit) {
            throw new RuntimeException(
                'Estimasi nilai pengadaan (' . formatRupiah($estimatedGross) . ') melebihi sisa plafon kredit TOP Anda (' . formatRupiah($availableCredit) . ').'
            );
        }

        $contractNumber = ($contractType === 'KONTRAK' ? 'KTR-' : 'PTS-') . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

        $ins = $db->prepare("
            INSERT INTO contracts (
                contract_number, buyer_id, primer_id, sekunder_id, product_id, contract_type, selected_grade,
                total_qty, start_date, end_date, pricing_scheme,
                locked_buyer_unit_price, locked_primer_unit_price,
                operator_fee_pct, reserve_fund_pct, shrinkage_tolerance_pct, status
            ) VALUES (
                :cnum, :bid, :primer_id, :sekunder_id, :pid, :ctype, :grade,
                :qty, :sdate, :edate, 'FIXED_LOCKED',
                :bprice, 0.00,
                :fee, :res, :shrink, 'DRAFT_RFQ'
            )
        ");
        $ins->execute([
            ':cnum'   => $contractNumber,
            ':bid'    => $buyerId,
            ':primer_id' => $primerId,
            ':sekunder_id' => $sekunderId,
            ':pid'    => $productId,
            ':ctype'  => $contractType,
            ':grade'  => $selectedGrade,
            ':qty'    => $totalQty,
            ':sdate'  => $startDate,
            ':edate'  => $endDate,
            ':bprice' => $targetUnitPrice,
            ':fee'    => DEFAULT_OPERATOR_FEE_PCT,
            ':res'    => DEFAULT_RESERVE_FUND_PCT,
            ':shrink' => DEFAULT_SHRINKAGE_TOLERANCE_PCT,
        ]);

        $flashSuccess = 'Permintaan pengadaan (' . $contractNumber . ') berhasil dikirim sebagai kontrak langsung Buyer—Primer. Sekunder akan mengoordinasikan verifikasi, harga, dan penjadwalan.';
    } catch (Throwable $e) {
        $flashError = $e->getMessage();
    }
}

// Ambil Daftar Katalog Produk yang Tersedia di Koperasi Garut
$catalogProducts = $db->query("
    SELECT
        pc.id,
        pc.sku,
        pc.name,
        pc.category_type,
        pc.unit,
        pc.grade_options,
        pc.last_api_price,
        MIN(ppc.base_price_min) AS min_base_price,
        MAX(ppc.base_price_max) AS max_base_price,
        GROUP_CONCAT(DISTINCT ppc.permits_certifications SEPARATOR ', ') AS combined_permits
    FROM products_catalog pc
    INNER JOIN primer_product_capabilities ppc ON ppc.product_id = pc.id AND ppc.is_active = 1
    WHERE pc.is_active = 1
    GROUP BY pc.id
    ORDER BY pc.category_type ASC, pc.name ASC
")->fetchAll();

$primerOptions = $db->query("
    SELECT DISTINCT
        c.id,
        c.coop_code,
        c.name,
        ppc.product_id
    FROM cooperatives c
    INNER JOIN primer_product_capabilities ppc
        ON ppc.primer_id = c.id
       AND ppc.is_active = 1
    INNER JOIN cooperatives sek
        ON sek.id = c.parent_sekunder_id
       AND sek.type = 'SEKUNDER'
       AND sek.verification_status = 'VERIFIED'
    WHERE c.type = 'PRIMER'
      AND c.verification_status = 'VERIFIED'
    ORDER BY c.name ASC
")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .rfq-layout {
    display: grid;
    grid-template-columns: 1.25fr 0.95fr;
    gap: 1.25rem;
    align-items: start;
  }
  .summary-box {
    background: var(--bg-subtle);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-sm);
    padding: 0.9rem;
    margin-bottom: 1rem;
    font-size: 0.84rem;
  }
  .summary-line {
    display: flex;
    justify-content: space-between;
    padding: 0.25rem 0;
  }
  .catalog-mini-item {
    padding: 0.75rem 0;
    border-bottom: 1px solid var(--border-color);
    font-size: 0.83rem;
  }
  .catalog-mini-item:last-child {
    border-bottom: none;
  }
  @media (max-width: 1024px) {
    .rfq-layout {
      grid-template-columns: 1fr;
    }
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success">
    <?= e($flashSuccess) ?> <a href="<?= e(BASE_URL . '/buyer/contracts.php') ?>">Lihat Status Kontrak &rarr;</a>
  </div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if (!$networkReady): ?>
  <div class="alert alert-warning">
    <strong>Pemberitahuan Sistem:</strong> Kapasitas jaringan koperasi sedang dalam penyesuaian. Pengajuan RFQ baru sementara ditahan.
  </div>
<?php endif; ?>

<div class="rfq-layout">
  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Formulir Permintaan Pengadaan (Request for Quotation)</h2>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>

      <div class="form-group">
        <label class="form-label" for="rfq_product_id">Komoditas Mentah / Produk Olahan Garut</label>
        <select name="product_id" id="rfq_product_id" class="form-control" onchange="onProductChange()" required>
          <?php foreach ($catalogProducts as $cp): ?>
            <?php
              $refPrice = $cp['last_api_price'] !== null
                  ? round((float) $cp['last_api_price'] * 1.09, 0)
                  : round((float) $cp['min_base_price'] * 1.09, 0);
            ?>
            <option
              value="<?= (int) $cp['id'] ?>"
              data-unit="<?= e($cp['unit']) ?>"
              data-grades="<?= e($cp['grade_options']) ?>"
              data-ref-price="<?= $refPrice ?>">
              <?= e($cp['name'] . ' (' . ($cp['category_type'] === 'RAW_COMMODITY' ? 'Bahan Mentah' : 'Produk Olahan') . ' — Satuan: ' . $cp['unit'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label" for="rfq_primer_id">Koperasi Primer Mitra Kontrak Langsung</label>
        <select name="primer_id" id="rfq_primer_id" class="form-control" required>
          <?php foreach ($primerOptions as $primer): ?>
            <option value="<?= (int) $primer['id'] ?>" data-product-id="<?= (int) $primer['product_id'] ?>">
              <?= e($primer['coop_code'] . ' — ' . $primer['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <span class="form-hint">Kontrak ditujukan langsung kepada Koperasi Primer; Sekunder hanya mengoordinasikan proses.</span>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" for="rfq_contract_type">Skema Pembelian</label>
          <select name="contract_type" id="rfq_contract_type" class="form-control" onchange="onContractTypeChange()" required>
            <option value="PUTUS">Sistem Putus (Pengiriman Tunggal / Spot)</option>
            <option value="KONTRAK">Sistem Kontrak (Pasokan Berkala Terjadwal)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label" for="rfq_grade">Spesifikasi Grade / Kemasan</label>
          <input type="text" name="selected_grade" id="rfq_grade" class="form-control" required placeholder="Contoh: Grade A">
          <span class="form-hint" id="grade_hint">Opsi tersedia: -</span>
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" id="qty_label" for="rfq_qty">Total Volume Kebutuhan</label>
          <input type="number" name="total_qty" id="rfq_qty" class="form-control" min="1" step="0.01" value="500" oninput="recalcRfqEstimate()" required>
        </div>
        <div class="form-group">
          <label class="form-label" id="price_label" for="rfq_price">Harga Penawaran Buyer (Rp / Satuan)</label>
          <input type="number" name="target_unit_price" id="rfq_price" class="form-control" min="1" step="1" oninput="recalcRfqEstimate()" required>
          <span class="form-hint">Harga final akan dikunci (Price Lock) bersama Koperasi Sekunder.</span>
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label" id="start_date_label" for="rfq_start_date">Tanggal Pengiriman</label>
          <input type="date" name="start_date" id="rfq_start_date" class="form-control" min="<?= date('Y-m-d', strtotime('+2 days')) ?>" value="<?= date('Y-m-d', strtotime('+4 days')) ?>" required>
        </div>
        <div class="form-group" id="end_date_group" style="display: none;">
          <label class="form-label" for="rfq_end_date">Tanggal Berakhir Kontrak</label>
          <input type="date" name="end_date" id="rfq_end_date" class="form-control" min="<?= date('Y-m-d', strtotime('+3 days')) ?>" value="<?= date('Y-m-d', strtotime('+30 days')) ?>">
        </div>
      </div>

      <div class="summary-box">
        <div class="summary-line">
          <span>Estimasi Nilai Total Pengadaan:</span>
          <strong id="est_total_val">Rp 0</strong>
        </div>
        <?php if ($isTier2): ?>
          <div class="summary-line">
            <span>Sisa Plafon Kredit TOP Anda:</span>
            <strong><?= formatRupiah($availableCredit) ?></strong>
          </div>
        <?php else: ?>
          <div class="summary-line">
            <span>Estimasi Uang Muka / DP Wajib (<?= number_format($minDpPct, 0) ?>%):</span>
            <strong id="est_dp_val" style="color: var(--brand-primary);">Rp 0</strong>
          </div>
        <?php endif; ?>
        <div class="summary-line">
          <span>Titik Bongkar Terdaftar:</span>
          <span><?= e($currentUser['buyer_company_name']) ?></span>
        </div>
      </div>

      <button type="submit" class="btn btn-primary" style="width: 100%;" <?= !$networkReady ? 'disabled' : '' ?>>
        Kirim Permintaan Kontrak Langsung
      </button>
    </form>
  </div>

  <div class="card">
    <div class="card-header">
      <h2 class="card-title">Katalog Pasokan Resmi Kopsera Garut</h2>
    </div>
    <p style="font-size: 0.82rem; color: var(--text-secondary); margin-bottom: 0.75rem;">
      Seluruh pasokan dikonsolidasikan dan dijamin mutunya melalui Quality Control resmi <strong><?= e(APP_FULL_NAME) ?></strong>.
    </p>
    <?php foreach ($catalogProducts as $cp): ?>
      <div class="catalog-mini-item">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.2rem;">
          <strong><?= e($cp['name']) ?></strong>
          <span class="badge <?= $cp['category_type'] === 'RAW_COMMODITY' ? 'badge-neutral' : 'badge-info' ?>">
            <?= e($cp['unit']) ?>
          </span>
        </div>
        <div style="color: var(--text-secondary);">
          Varian/Grade: <?= e($cp['grade_options']) ?><br>
          <?php if (!empty($cp['combined_permits'])): ?>
            Sertifikasi: <?= e($cp['combined_permits']) ?>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<script>
  const IS_TIER_2 = <?= $isTier2 ? 'true' : 'false' ?>;
  const MIN_DP_PCT = <?= $minDpPct ?>;

  function onProductChange() {
    const sel = document.getElementById('rfq_product_id');
    const opt = sel.options[sel.selectedIndex];
    if (!opt) return;
    const selectedProductId = opt.value;
    const primerSel = document.getElementById('rfq_primer_id');
    let visiblePrimer = false;
    Array.from(primerSel.options).forEach(function (primerOpt) {
      const matches = primerOpt.getAttribute('data-product-id') === selectedProductId;
      primerOpt.hidden = !matches;
      primerOpt.disabled = !matches;
      if (matches && !visiblePrimer) {
        primerSel.value = primerOpt.value;
        visiblePrimer = true;
      }
    });

    if (!visiblePrimer) {
      primerSel.value = '';
    }
    const unit = opt.getAttribute('data-unit') || 'unit';
    const grades = opt.getAttribute('data-grades') || 'Grade A';
    const refPrice = parseFloat(opt.getAttribute('data-ref-price')) || 10000;

    document.getElementById('qty_label').textContent = 'Total Volume Kebutuhan (' + unit + ')';
    document.getElementById('price_label').textContent = 'Harga Penawaran Buyer (Rp / ' + unit + ')';
    document.getElementById('grade_hint').textContent = 'Opsi tersedia: ' + grades;

    const firstGrade = grades.split(',')[0].trim();
    document.getElementById('rfq_grade').value = firstGrade;
    document.getElementById('rfq_price').value = refPrice;

    recalcRfqEstimate();
  }

  function onContractTypeChange() {
    const type = document.getElementById('rfq_contract_type').value;
    const endGroup = document.getElementById('end_date_group');
    const startLbl = document.getElementById('start_date_label');

    if (type === 'KONTRAK') {
      endGroup.style.display = 'block';
      startLbl.textContent = 'Tanggal Mulai Pengiriman';
    } else {
      endGroup.style.display = 'none';
      startLbl.textContent = 'Tanggal Pengiriman';
    }
  }

  function recalcRfqEstimate() {
    const qty = parseFloat(document.getElementById('rfq_qty').value) || 0;
    const price = parseFloat(document.getElementById('rfq_price').value) || 0;
    const total = qty * price;

    document.getElementById('est_total_val').textContent = Kopsera.formatRupiah(total);
    if (!IS_TIER_2) {
      const dp = total * (MIN_DP_PCT / 100);
      const dpEl = document.getElementById('est_dp_val');
      if (dpEl) dpEl.textContent = Kopsera.formatRupiah(dp);
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    onProductChange();
    onContractTypeChange();
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
