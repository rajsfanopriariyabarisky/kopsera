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

  /* Tombol, Banner & Card */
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

  .kp-shield-banner {
    background: #f2f8f4;
    border: 1px solid #cde2d3;
    border-left: 4px solid var(--kp-forest-800);
    color: var(--kp-forest-900);
    border-radius: 12px;
    padding: 0.9rem 1.15rem;
    margin-bottom: 1.25rem;
    font-size: 0.85rem;
    line-height: 1.55;
  }

  .card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 16px;
    padding: 1.35rem 1.45rem;
    box-shadow: 0 4px 14px rgba(15, 29, 20, 0.04);
  }

  .card-title {
    color: var(--kp-forest-900);
    font-weight: 800;
  }

  .buyer-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    flex-wrap: wrap;
  }

  .buyer-search-input {
    min-width: 240px;
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .buyer-search-input:focus {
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

  .masked-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.2rem 0.62rem;
    border-radius: 999px;
    background: var(--kp-forest-800);
    color: var(--kp-lime);
    font-size: 0.72rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    white-space: nowrap;
    margin-bottom: 0.3rem;
  }

  .col-company {
    min-width: 210px;
  }

  .col-legal,
  .col-pic,
  .col-tier {
    min-width: 195px;
    white-space: nowrap;
  }

  .col-drop {
    min-width: 225px;
    max-width: 270px;
  }

  .col-nowrap {
    white-space: nowrap;
  }

  .buyer-detail-box {
    font-size: 0.81rem;
    color: var(--kp-text-sub);
    line-height: 1.5;
  }

  /* Pagination Bar (1, 2, 3, dst.) */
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
    font-weight: 500;
  }

  .kp-pagination-info strong {
    color: var(--kp-forest-900);
  }

  .kp-pagination-controls {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    flex-wrap: wrap;
  }

  .kp-page-btn {
    min-width: 33px;
    height: 33px;
    padding: 0 0.65rem;
    border-radius: 999px;
    border: 1px solid var(--kp-border-strong);
    background: #ffffff;
    color: var(--kp-text-main);
    font-family: inherit;
    font-size: 0.79rem;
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
    box-shadow: 0 3px 8px rgba(15, 29, 20, 0.18);
  }

  .kp-page-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
  }

  @media (max-width: 640px) {
    .buyer-toolbar-right,
    .buyer-search-input {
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

<div class="kp-shield-banner">
  <strong>Perlindungan Rantai Pasok:</strong> Identitas asli perusahaan di bawah ini hanya terlihat oleh Koperasi Sekunder. Koperasi Primer hanya melihat <strong>Kode Anonim (Masked Code)</strong> untuk mencegah transaksi langsung di luar sistem.
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Daftar Perusahaan Buyer &amp; Gatekeeping KYB</h2>
      <p class="card-subtitle">Verifikasi legalitas NPWP/NIB serta penetapan skema pembayaran CBD/DP maupun plafon kredit TOP</p>
    </div>
    <div class="buyer-toolbar-right">
      <input type="text" id="buyerSearchInput" class="buyer-search-input" placeholder="Cari kode anonim, perusahaan, atau NPWP...">
      <span class="badge badge-neutral">Total: <?= count($buyers) ?> Perusahaan</span>
    </div>
  </div>
  <div class="table-wrap">
    <table id="buyersTable">
      <thead>
        <tr>
          <th>Kode Anonim &amp; Perusahaan</th>
          <th>Legalitas (NPWP / NIB)</th>
          <th>PIC Purchasing &amp; Finance</th>
          <th>Titik Bongkar (Drop-Point)</th>
          <th>Tier &amp; Plafon Kredit</th>
          <th>Status KYB</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($buyers)): ?>
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada perusahaan Buyer yang mendaftar melalui portal registrasi.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($buyers as $b): ?>
            <?php
              $searchText = strtolower(
                  ($b['masked_code'] ?? '') . ' ' .
                  ($b['company_name'] ?? '') . ' ' .
                  ($b['business_sector'] ?? '') . ' ' .
                  ($b['npwp'] ?? '') . ' ' .
                  ($b['nib'] ?? '')
              );
            ?>
            <tr data-search="<?= e($searchText) ?>">
              <td class="col-company">
                <span class="masked-code-pill"><?= e($b['masked_code']) ?></span><br>
                <strong style="color: var(--kp-forest-900);"><?= e($b['company_name']) ?></strong><br>
                <small style="color: var(--kp-text-muted);">Sektor: <?= e($b['business_sector']) ?></small>
              </td>
              <td class="buyer-detail-box col-legal">
                NPWP: <strong><?= e($b['npwp']) ?></strong><br>
                NIB: <strong><?= e($b['nib']) ?></strong><br>
                <?php if (!empty($b['legal_doc_file'])): ?>
                  <a href="<?= e(BASE_URL . '/' . $b['legal_doc_file']) ?>" target="_blank" rel="noopener">Lihat Dokumen Legal</a>
                <?php endif; ?>
              </td>
              <td class="buyer-detail-box col-pic">
                Purchasing: <strong><?= e($b['pic_name']) ?></strong> (<?= e($b['pic_phone']) ?>)<br>
                Finance: <strong><?= e($b['finance_pic_name']) ?></strong> (<?= e($b['finance_pic_phone']) ?>)<br>
                Email: <?= e($b['pic_email'] ?? '-') ?>
              </td>
              <td class="buyer-detail-box col-drop">
                <?= e($b['drop_address']) ?>
                <?php if (!empty($b['logistics_notes'])): ?>
                  <br><small style="color: var(--kp-text-muted);">Catatan: <?= e($b['logistics_notes']) ?></small>
                <?php endif; ?>
              </td>
              <td class="buyer-detail-box col-tier">
                <?php if ($b['tier'] === 'TIER_2_TOP'): ?>
                  <span class="badge badge-info">Tier 2: TOP <?= (int) $b['top_days'] ?> Hari</span><br>
                  Plafon: <strong><?= formatRupiah($b['credit_limit']) ?></strong><br>
                  Terpakai: <?= formatRupiah($b['current_exposure']) ?>
                <?php else: ?>
                  <span class="badge badge-neutral">Tier 1: CBD / DP</span><br>
                  Minimal DP: <strong><?= number_format((float) $b['min_dp_pct'], 0) ?>%</strong>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <?php if ($b['verification_status'] === 'VERIFIED'): ?>
                  <span class="badge badge-success">VERIFIED</span>
                <?php elseif ($b['verification_status'] === 'PENDING_VERIFICATION'): ?>
                  <span class="badge badge-warning">PENDING KYB</span>
                <?php else: ?>
                  <span class="badge badge-danger">SUSPENDED</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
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
          <tr id="buyerNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada perusahaan Buyer yang sesuai dengan kata kunci pencarian.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="buyersPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="buyersPaginationInfo" class="kp-pagination-info"></div>
      <div id="buyersPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- Modal Verifikasi KYB & Tier Buyer -->
<div id="modalBuyerKyb" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="buyerModalTitle">Verifikasi KYB &amp; Tier Pembayaran</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeBuyerKybModal()">Tutup</button>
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
          <option value="TIER_1_CBD_DP">Tier 1 &mdash; CBD / DP Wajib Sebelum Barang Dikirim</option>
          <option value="TIER_2_TOP">Tier 2 &mdash; Tempo (TOP) dengan Plafon Kredit Terkunci</option>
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
        <button type="button" class="btn btn-secondary" onclick="closeBuyerKybModal()">Batal</button>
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
    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalBuyerKyb');
    } else {
      document.getElementById('modalBuyerKyb').classList.add('open');
    }
  }

  function closeBuyerKybModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalBuyerKyb');
    } else {
      document.getElementById('modalBuyerKyb').classList.remove('open');
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    const table = document.getElementById('buyersTable');
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById('buyerNoMatchRow');
    const searchInput = document.getElementById('buyerSearchInput');
    const bar = document.getElementById('buyersPaginationBar');
    const info = document.getElementById('buyersPaginationInfo');
    const controls = document.getElementById('buyersPaginationControls');

    if (allRows.length === 0) return;

    const PER_PAGE = 5;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function renderBuyersPage(page) {
      const total = filteredRows.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      allRows.forEach(function (row) {
        row.style.display = 'none';
      });

      if (total === 0) {
        if (noMatchRow) noMatchRow.style.display = '';
        bar.style.display = 'none';
        return;
      }

      if (noMatchRow) noMatchRow.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredRows.slice(start, end).forEach(function (row) {
        row.style.display = '';
      });

      if (total <= PER_PAGE) {
        bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> Buyer (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

      controls.innerHTML = '';

      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'kp-page-btn';
      prevBtn.innerHTML = '&lsaquo;';
      prevBtn.disabled = currentPage === 1;
      prevBtn.addEventListener('click', function () {
        if (currentPage > 1) renderBuyersPage(currentPage - 1);
      });
      controls.appendChild(prevBtn);

      for (let i = 1; i <= totalPages; i++) {
        const numBtn = document.createElement('button');
        numBtn.type = 'button';
        numBtn.className = 'kp-page-btn' + (i === currentPage ? ' active' : '');
        numBtn.textContent = String(i);
        numBtn.addEventListener('click', function () {
          renderBuyersPage(i);
        });
        controls.appendChild(numBtn);
      }

      const nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'kp-page-btn';
      nextBtn.innerHTML = '&rsaquo;';
      nextBtn.disabled = currentPage === totalPages;
      nextBtn.addEventListener('click', function () {
        if (currentPage < totalPages) renderBuyersPage(currentPage + 1);
      });
      controls.appendChild(nextBtn);
    }

    if (searchInput) {
      searchInput.addEventListener('input', function () {
        const q = searchInput.value.trim().toLowerCase();
        filteredRows = q === ''
          ? allRows.slice()
          : allRows.filter(function (row) {
              return (row.getAttribute('data-search') || '').includes(q);
            });
        renderBuyersPage(1);
      });
    }

    renderBuyersPage(1);
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>