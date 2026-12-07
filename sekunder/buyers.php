<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Verifikasi KYB & Tier Buyer';

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $buyerId = (int) ($_POST['buyer_id'] ?? 0);
    $status = $_POST['verification_status'] ?? 'PENDING_VERIFICATION';
    $tier = $_POST['tier'] ?? 'TIER_1_CBD_DP';
    $minDpPct = (float) ($_POST['min_dp_pct'] ?? 100);
    $creditLimit = (float) ($_POST['credit_limit'] ?? 0);
    $topDays = max(0, (int) ($_POST['top_days'] ?? 0));
    $reason = trim($_POST['audit_reason'] ?? '');

    try {
        if (!in_array($status, ['PENDING_VERIFICATION', 'VERIFIED', 'SUSPENDED'], true)) {
            throw new RuntimeException('Status KYB Buyer tidak valid.');
        }
        if (!in_array($tier, ['TIER_1_CBD_DP', 'TIER_2_TOP'], true)) {
            throw new RuntimeException('Tier pembayaran Buyer tidak valid.');
        }
        if ($tier === 'TIER_1_CBD_DP' && ($minDpPct < 30 || $minDpPct > 100)) {
            throw new RuntimeException('Untuk Tier 1 (CBD/DP), minimal DP wajib antara 30% hingga 100%.');
        }
        if ($tier === 'TIER_2_TOP' && ($creditLimit <= 0 || $topDays <= 0)) {
            throw new RuntimeException('Untuk Tier 2 (TOP), plafon kredit dan tenor hari wajib lebih dari 0.');
        }
        if ($reason === '') {
            throw new RuntimeException('Alasan keputusan verifikasi/tier wajib diisi.');
        }

        $stmtOld = $db->prepare("SELECT * FROM buyers WHERE id = :id LIMIT 1");
        $stmtOld->execute([':id' => $buyerId]);
        $oldBuyer = $stmtOld->fetch();
        if (!$oldBuyer) {
            throw new RuntimeException('Data perusahaan Buyer tidak ditemukan.');
        }

        $db->beginTransaction();

        $upd = $db->prepare("
            UPDATE buyers
            SET verification_status = :status,
                tier = :tier,
                min_dp_pct = :min_dp,
                credit_limit = :credit_limit,
                top_days = :top_days,
                verified_by = :verified_by,
                verified_at = IF(:status_chk = 'VERIFIED', NOW(), verified_at)
            WHERE id = :id
        ");
        $upd->execute([
            ':status'       => $status,
            ':tier'         => $tier,
            ':min_dp'       => $tier === 'TIER_1_CBD_DP' ? $minDpPct : 0.00,
            ':credit_limit' => $tier === 'TIER_2_TOP' ? $creditLimit : 0.00,
            ':top_days'     => $tier === 'TIER_2_TOP' ? $topDays : 0,
            ':verified_by'  => (int) $currentUser['id'],
            ':status_chk'   => $status,
            ':id'           => $buyerId,
        ]);

        writeAuditLog(
            $db,
            (int) $currentUser['id'],
            'buyers',
            $buyerId,
            'UPDATE_BUYER_KYB_AND_TIER',
            [
                'verification_status' => $oldBuyer['verification_status'],
                'tier'                => $oldBuyer['tier'],
                'min_dp_pct'          => $oldBuyer['min_dp_pct'],
                'credit_limit'        => $oldBuyer['credit_limit'],
            ],
            [
                'verification_status' => $status,
                'tier'                => $tier,
                'min_dp_pct'          => $minDpPct,
                'credit_limit'        => $creditLimit,
                'top_days'            => $topDays,
            ],
            $reason
        );

        $db->commit();
        $flashSuccess = 'Status KYB & skema pembayaran ' . $oldBuyer['company_name'] . ' berhasil diperbarui.';
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$buyers = $db->query("
    SELECT
        b.*,
        u.email AS pic_email
    FROM buyers b
    LEFT JOIN users u ON u.buyer_id = b.id AND u.role = 'BUYER_PIC'
    ORDER BY FIELD(b.verification_status, 'PENDING_VERIFICATION', 'VERIFIED', 'SUSPENDED'), b.created_at DESC
")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
?>
<style>
  .buyer-detail-box {
    font-size: 0.81rem;
    color: var(--text-secondary);
    line-height: 1.45;
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e($flashError) ?></div>
<?php endif; ?>

<div class="alert alert-info">
  <strong>Perlindungan Rantai Pasok:</strong> Identitas asli perusahaan di bawah ini hanya terlihat oleh Koperasi Sekunder. Koperasi Primer hanya melihat <strong>Kode Anonim (Masked Code)</strong> untuk mencegah transaksi langsung di luar sistem.
</div>

<div class="card">
  <div class="card-header">
    <h2 class="card-title">Daftar Perusahaan Buyer & Gatekeeping KYB</h2>
    <span class="badge badge-neutral">Total: <?= count($buyers) ?> Perusahaan</span>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Kode Anonim & Perusahaan</th>
          <th>Legalitas (NPWP / NIB)</th>
          <th>PIC Purchasing & Finance</th>
          <th>Titik Bongkar (Drop-Point)</th>
          <th>Tier & Plafon Kredit</th>
          <th>Status KYB</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($buyers)): ?>
          <tr>
            <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 1.5rem;">
              Belum ada perusahaan Buyer yang mendaftar melalui portal registrasi.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($buyers as $b): ?>
            <tr>
              <td>
                <span class="badge badge-neutral"><?= e($b['masked_code']) ?></span><br>
                <strong><?= e($b['company_name']) ?></strong><br>
                <small style="color: var(--text-muted);">Sektor: <?= e($b['business_sector']) ?></small>
              </td>
              <td class="buyer-detail-box">
                NPWP: <strong><?= e($b['npwp']) ?></strong><br>
                NIB: <strong><?= e($b['nib']) ?></strong><br>
                <?php if (!empty($b['legal_doc_file'])): ?>
                  <a href="<?= e(BASE_URL . '/' . $b['legal_doc_file']) ?>" target="_blank" rel="noopener">Lihat Dokumen Legal</a>
                <?php endif; ?>
              </td>
              <td class="buyer-detail-box">
                Purchasing: <strong><?= e($b['pic_name']) ?></strong> (<?= e($b['pic_phone']) ?>)<br>
                Finance: <strong><?= e($b['finance_pic_name']) ?></strong> (<?= e($b['finance_pic_phone']) ?>)<br>
                Email: <?= e($b['pic_email'] ?? '-') ?>
              </td>
              <td class="buyer-detail-box" style="max-width: 240px;">
                <?= e($b['drop_address']) ?>
                <?php if (!empty($b['logistics_notes'])): ?>
                  <br><small style="color: var(--text-muted);">Catatan: <?= e($b['logistics_notes']) ?></small>
                <?php endif; ?>
              </td>
              <td class="buyer-detail-box">
                <?php if ($b['tier'] === 'TIER_2_TOP'): ?>
                  <span class="badge badge-info">Tier 2: TOP <?= (int) $b['top_days'] ?> Hari</span><br>
                  Plafon: <strong><?= formatRupiah($b['credit_limit']) ?></strong><br>
                  Terpakai: <?= formatRupiah($b['current_exposure']) ?>
                <?php else: ?>
                  <span class="badge badge-neutral">Tier 1: CBD / DP</span><br>
                  Minimal DP: <strong><?= number_format((float) $b['min_dp_pct'], 0) ?>%</strong>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($b['verification_status'] === 'VERIFIED'): ?>
                  <span class="badge badge-success">VERIFIED</span>
                <?php elseif ($b['verification_status'] === 'PENDING_VERIFICATION'): ?>
                  <span class="badge badge-warning">PENDING KYB</span>
                <?php else: ?>
                  <span class="badge badge-danger">SUSPENDED</span>
                <?php endif; ?>
              </td>
              <td>
                <button
                  type="button"
                  class="btn btn-primary btn-sm"
                  onclick='openBuyerKybModal(<?= json_encode([
                      "id"           => (int) $b["id"],
                      "company_name" => $b["company_name"],
                      "masked_code"  => $b["masked_code"],
                      "status"       => $b["verification_status"],
                      "tier"         => $b["tier"],
                      "min_dp_pct"   => (float) $b["min_dp_pct"],
                      "credit_limit" => (float) $b["credit_limit"],
                      "top_days"     => (int) $b["top_days"],
                  ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                  Verifikasi / Atur Tier
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Verifikasi KYB & Tier Buyer -->
<div id="modalBuyerKyb" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="buyerModalTitle">Verifikasi KYB & Tier Pembayaran</h3>
      <button type="button" class="btn btn-secondary btn-sm" data-close-modal="modalBuyerKyb">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="buyer_id" id="kyb_buyer_id">

      <div class="form-group">
        <label class="form-label" for="kyb_status">Keputusan Verifikasi KYB</label>
        <select name="verification_status" id="kyb_status" class="form-control" required>
          <option value="PENDING_VERIFICATION">PENDING_VERIFICATION (Tahan Akses RFQ)</option>
          <option value="VERIFIED">VERIFIED (Buka Akses Pengajuan RFQ)</option>
          <option value="SUSPENDED">SUSPENDED (Bekukan Akun / Macet Bayar)</option>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label" for="kyb_tier">Skema Pembayaran (Tier Risiko)</label>
        <select name="tier" id="kyb_tier" class="form-control" onchange="toggleBuyerTierFields()" required>
          <option value="TIER_1_CBD_DP">Tier 1 — CBD / DP Wajib Sebelum Barang Dikirim</option>
          <option value="TIER_2_TOP">Tier 2 — Tempo (TOP) dengan Plafon Kredit Terkunci</option>
        </select>
      </div>

      <div id="tier1Box" class="form-group">
        <label class="form-label" for="kyb_min_dp">Persentase Minimal DP (%)</label>
        <input type="number" name="min_dp_pct" id="kyb_min_dp" class="form-control" min="30" max="100" step="5" value="100">
        <span class="form-hint">Buyer baru disarankan 100% CBD atau minimal 50% DP sebelum tiket dibuka ke Primer.</span>
      </div>

      <div id="tier2Box" class="form-grid" style="display: none;">
        <div class="form-group">
          <label class="form-label" for="kyb_credit_limit">Plafon Kredit Maksimal (Rp)</label>
          <input type="number" name="credit_limit" id="kyb_credit_limit" class="form-control" min="0" step="100000" value="50000000">
        </div>
        <div class="form-group">
          <label class="form-label" for="kyb_top_days">Tenor Pembayaran (Hari)</label>
          <input type="number" name="top_days" id="kyb_top_days" class="form-control" min="1" max="60" value="14">
        </div>
      </div>

      <div class="form-group">
        <label class="form-label" for="kyb_reason">Catatan Evaluasi KYB (Wajib Audit Log)</label>
        <textarea name="audit_reason" id="kyb_reason" class="form-control" rows="2" required placeholder="Contoh: NPWP dan NIB valid, disetujui Tier 1 dengan DP 50%"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" data-close-modal="modalBuyerKyb">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Keputusan</button>
      </div>
    </form>
  </div>
</div>

<script>
  function toggleBuyerTierFields() {
    const tier = document.getElementById('kyb_tier').value;
    document.getElementById('tier1Box').style.display = (tier === 'TIER_1_CBD_DP') ? 'block' : 'none';
    document.getElementById('tier2Box').style.display = (tier === 'TIER_2_TOP') ? 'grid' : 'none';
  }

  function openBuyerKybModal(data) {
    document.getElementById('buyerModalTitle').textContent = 'KYB & Tier: ' + data.company_name + ' (' + data.masked_code + ')';
    document.getElementById('kyb_buyer_id').value = data.id;
    document.getElementById('kyb_status').value = data.status;
    document.getElementById('kyb_tier').value = data.tier;
    document.getElementById('kyb_min_dp').value = data.min_dp_pct || 100;
    document.getElementById('kyb_credit_limit').value = data.credit_limit || 50000000;
    document.getElementById('kyb_top_days').value = data.top_days || 14;
    document.getElementById('kyb_reason').value = '';
    toggleBuyerTierFields();
    Kopsera.openModal('modalBuyerKyb');
  }
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>