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

// Statistik Ringkas KPI QC & BAST
$totalQueueCount = count($qcQueue);
$gateInPendingCount = 0;
$finalBastPendingCount = 0;
foreach ($qcQueue as $qItem) {
    if ($qItem['delivery_mode'] === 'SEKUNDER_WAREHOUSE' && (int) $qItem['has_gate_in'] === 0) {
        $gateInPendingCount++;
    } else {
        $finalBastPendingCount++;
    }
}
$totalIssuedCount = count($issuedBasts);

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
  .qc-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(215px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .qc-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .qc-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .qc-kpi-card.accent::after {
    background: var(--kp-lime);
  }

  .qc-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .qc-kpi-val {
    font-size: 1.28rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .qc-kpi-sub {
    font-size: 0.77rem;
    color: var(--kp-text-sub);
    margin-top: 0.25rem;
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

  .qc-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
  }

  .qc-search-input,
  .qc-stage-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .qc-search-input {
    min-width: 240px;
  }

  .qc-search-input:focus,
  .qc-stage-select:focus {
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

  .lot-code-pill {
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
    margin-bottom: 0.28rem;
  }

  .col-nowrap {
    white-space: nowrap;
  }

  .col-entity {
    min-width: 195px;
  }

  .col-product {
    min-width: 205px;
  }

  .col-metrics {
    min-width: 235px;
    white-space: nowrap;
  }

  .qc-summary-pill {
    font-size: 0.81rem;
    color: var(--kp-text-sub);
    line-height: 1.52;
  }

  .proof-link-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    margin-top: 0.32rem;
    padding: 0.18rem 0.58rem;
    border-radius: 8px;
    background: #eef5f0;
    border: 1px solid #c9ddcf;
    color: var(--kp-forest-800);
    font-size: 0.74rem;
    font-weight: 700;
    text-decoration: none;
    white-space: nowrap;
  }

  .proof-link-pill:hover {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
  }

  /* Box Info & Preview Modal */
  .modal-summary-box {
    background: #f2f8f4;
    border: 1px solid #cde2d3;
    border-radius: 12px;
    padding: 0.85rem 1rem;
    margin-bottom: 1rem;
    font-size: 0.83rem;
    line-height: 1.55;
    color: var(--kp-forest-900);
  }

  .shrinkage-readonly {
    background: #f4f7f5 !important;
    border-color: #d3dfd7 !important;
    color: var(--kp-forest-900) !important;
    font-weight: 700;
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
    .qc-toolbar-right,
    .qc-search-input,
    .qc-stage-select {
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

<div class="qc-kpi-grid">
  <div class="qc-kpi-card">
    <div class="qc-kpi-label">Total Antrean QC / BAST</div>
    <div class="qc-kpi-val"><?= number_format($totalQueueCount, 0, ',', '.') ?> Lot</div>
    <div class="qc-kpi-sub">Lot pengiriman aktif menunggu verifikasi</div>
  </div>
  <div class="qc-kpi-card accent">
    <div class="qc-kpi-label">Siap BAST Akhir Buyer</div>
    <div class="qc-kpi-val"><?= number_format($finalBastPendingCount, 0, ',', '.') ?> Lot</div>
    <div class="qc-kpi-sub">Tahap BUYER_FINAL_BAST (memicu invoice)</div>
  </div>
  <div class="qc-kpi-card">
    <div class="qc-kpi-label">Menunggu Gate-In Gudang</div>
    <div class="qc-kpi-val"><?= number_format($gateInPendingCount, 0, ',', '.') ?> Lot</div>
    <div class="qc-kpi-sub">Tahap SEKUNDER_GATE_IN Hub Garut</div>
  </div>
  <div class="qc-kpi-card accent">
    <div class="qc-kpi-label">Dokumen QC &amp; BAST Terbit</div>
    <div class="qc-kpi-val"><?= number_format($totalIssuedCount, 0, ',', '.') ?> Dokumen</div>
    <div class="qc-kpi-sub">Tersimpan dengan jejak audit &amp; timbangan</div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Antrean Kedatangan Barang &amp; Pemeriksaan QC / BAST</h2>
      <p class="card-subtitle">Verifikasi berat timbangan lolos QC, catat susut alami/reject, dan terbitkan berita acara serah terima</p>
    </div>
    <div class="qc-toolbar-right">
      <input type="text" id="queueSearchInput" class="qc-search-input" placeholder="Cari kode lot, kontrak, Primer, Buyer, atau produk...">
      <select id="queueStageFilter" class="qc-stage-select">
        <option value="">Semua Tahap Prioritas</option>
        <option value="BUYER_FINAL_BAST">BUYER_FINAL_BAST</option>
        <option value="SEKUNDER_GATE_IN">SEKUNDER_GATE_IN</option>
      </select>
      <span class="badge badge-warning"><?= $totalQueueCount ?> Lot Menunggu BAST</span>
    </div>
  </div>
  <div class="table-wrap">
    <table id="qcQueueTable">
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
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Tidak ada lot pengiriman yang menunggu pemeriksaan QC / BAST saat ini.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($qcQueue as $q): ?>
            <?php
              $defaultStage = ($q['delivery_mode'] === 'SEKUNDER_WAREHOUSE' && (int) $q['has_gate_in'] === 0)
                  ? 'SEKUNDER_GATE_IN'
                  : 'BUYER_FINAL_BAST';
              $queueSearch = strtolower(
                  ($q['allocation_lot_code'] ?? '') . ' ' .
                  ($q['contract_number'] ?? '') . ' ' .
                  ($q['primer_name'] ?? '') . ' ' .
                  ($q['buyer_name'] ?? '') . ' ' .
                  ($q['product_name'] ?? '')
              );
            ?>
            <tr data-search="<?= e($queueSearch) ?>" data-stage="<?= e($defaultStage) ?>">
              <td class="col-nowrap">
                <span class="lot-code-pill"><?= e($q['allocation_lot_code']) ?></span><br>
                <small style="color: var(--kp-text-muted); font-weight: 600;"><?= e($q['contract_number']) ?></small>
              </td>
              <td class="col-entity">
                <strong style="color: var(--kp-forest-900);"><?= e($q['primer_name']) ?></strong>
              </td>
              <td class="col-entity">
                <strong style="color: var(--kp-forest-900);"><?= e($q['buyer_name']) ?></strong>
              </td>
              <td class="col-product">
                <strong style="color: var(--kp-forest-900);"><?= e($q['product_name']) ?></strong>
                <span class="badge badge-neutral" style="margin-left: 0.25rem;">Grade: <?= e($q['selected_grade']) ?></span><br>
                <span style="font-size: 0.82rem; color: var(--kp-text-sub);">
                  Komitmen: <strong style="color: var(--kp-forest-800);"><?= number_format((float) $q['committed_qty'], 2, ',', '.') ?> <?= e($q['unit']) ?></strong>
                </span>
              </td>
              <td class="col-nowrap qc-summary-pill">
                Mode: <strong style="color: var(--kp-forest-900);"><?= e($q['delivery_mode']) ?></strong><br>
                H-2: <strong><?= e($q['h2_checkin_status']) ?></strong> &bull; Kirim: <strong><?= e($q['delivery_date']) ?></strong>
              </td>
              <td class="col-nowrap">
                <span class="badge badge-info"><?= e($q['status']) ?></span>
                <?php if ((int) $q['has_gate_in'] > 0): ?>
                  <br><small style="color: var(--kp-forest-800); font-weight: 700;">Gate-In QC Selesai</small>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <button
                  type="button"
                  class="btn btn-primary btn-sm"
                  onclick='openQcModal(<?= json_encode([
                      "allocation_id"  => (int) $q["id"],
                      "lot_code"       => $q["allocation_lot_code"],
                      "primer_name"    => $q["primer_name"],
                      "buyer_name"     => $q["buyer_name"],
                      "product_name"   => $q["product_name"],
                      "unit"           => $q["unit"],
                      "committed_qty"  => (float) $q["committed_qty"],
                      "selected_grade" => $q["selected_grade"],
                      "default_stage"  => $defaultStage,
                  ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                  Input QC &amp; Terbitkan BAST
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="queueNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada lot antrean QC / BAST yang sesuai dengan pencarian atau filter tahap Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="queuePaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="queuePaginationInfo" class="kp-pagination-info"></div>
      <div id="queuePaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Riwayat Dokumen QC Gate-In &amp; BAST Terbit</h2>
      <p class="card-subtitle">Arsip resmi berita acara serah terima, selisih susut alami, dan bukti foto timbangan</p>
    </div>
    <div class="qc-toolbar-right">
      <input type="text" id="bastSearchInput" class="qc-search-input" placeholder="Cari No. BAST, lot, Primer, Buyer, atau produk...">
      <select id="bastStageFilter" class="qc-stage-select">
        <option value="">Semua Jenis Dokumen</option>
        <option value="BUYER_FINAL_BAST">BUYER_FINAL_BAST</option>
        <option value="SEKUNDER_GATE_IN">SEKUNDER_GATE_IN</option>
      </select>
      <span class="badge badge-neutral">Total: <?= $totalIssuedCount ?> Dokumen</span>
    </div>
  </div>
  <div class="table-wrap">
    <table id="issuedBastsTable">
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
          <tr data-empty-row="true">
            <td colspan="5" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada dokumen QC / BAST yang diterbitkan.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($issuedBasts as $b): ?>
            <?php
              $bastSearch = strtolower(
                  ($b['bast_doc_number'] ?? '') . ' ' .
                  ($b['allocation_lot_code'] ?? '') . ' ' .
                  ($b['primer_name'] ?? '') . ' ' .
                  ($b['buyer_name'] ?? '') . ' ' .
                  ($b['product_name'] ?? '') . ' ' .
                  ($b['verifier_name'] ?? '')
              );
            ?>
            <tr data-search="<?= e($bastSearch) ?>" data-stage="<?= e($b['stage']) ?>">
              <td class="col-nowrap">
                <span class="lot-code-pill"><?= e($b['bast_doc_number']) ?></span><br>
                <span class="badge <?= $b['stage'] === 'BUYER_FINAL_BAST' ? 'badge-success' : 'badge-info' ?>">
                  <?= e($b['stage']) ?>
                </span>
              </td>
              <td class="col-entity">
                Dari: <strong style="color: var(--kp-forest-900);"><?= e($b['primer_name']) ?></strong><br>
                <span style="font-size: 0.82rem; color: var(--kp-text-sub);">Ke: <strong><?= e($b['buyer_name']) ?></strong></span>
              </td>
              <td class="col-product">
                <strong style="color: var(--kp-forest-900);"><?= e($b['product_name']) ?></strong><br>
                <small style="color: var(--kp-text-muted);">Lot: <?= e($b['allocation_lot_code']) ?> (Grade <?= e($b['selected_grade']) ?>)</small>
              </td>
              <td class="col-metrics qc-summary-pill">
                Kirim: <strong><?= number_format((float) $b['sent_qty'], 2, ',', '.') ?> <?= e($b['unit']) ?></strong> &bull;
                Lolos Bersih: <strong style="color: var(--kp-forest-800);"><?= number_format((float) $b['accepted_net_qty'], 2, ',', '.') ?> <?= e($b['unit']) ?></strong><br>
                Reject: <strong><?= number_format((float) $b['rejected_qty'], 2, ',', '.') ?></strong> |
                Susut Alami: <strong><?= number_format((float) $b['natural_shrinkage_qty'], 2, ',', '.') ?></strong>
                <?php if (!empty($b['proof_photo']) && $b['proof_photo'] !== '-'): ?>
                  <br><a href="<?= e(BASE_URL . '/' . $b['proof_photo']) ?>" target="_blank" rel="noopener" class="proof-link-pill">Lihat Bukti Foto QC</a>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-900);"><?= e($b['verifier_name']) ?></strong><br>
                <small style="color: var(--kp-text-muted);"><?= e($b['verified_at']) ?></small>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="bastNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="5" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada riwayat dokumen QC / BAST yang sesuai dengan pencarian atau filter jenis dokumen Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="bastPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="bastPaginationInfo" class="kp-pagination-info"></div>
      <div id="bastPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- Modal Input Hasil QC & Terbitkan BAST -->
<div id="modalRecordQc" class="modal-backdrop">
  <div class="modal-box" style="max-width: 590px;">
    <div class="modal-header">
      <h3 class="card-title" id="qcModalTitle">Input Pemeriksaan QC &amp; BAST</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeQcModal()">Tutup</button>
    </div>
    <form method="POST" action="" enctype="multipart/form-data">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="record_qc_bast">
      <input type="hidden" name="allocation_id" id="qc_allocation_id">

      <div class="modal-summary-box" id="qcLotSummary"></div>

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
        <input type="text" id="qc_shrinkage_preview" class="form-control shrinkage-readonly" readonly>
      </div>

      <div class="form-group">
        <label class="form-label">Foto Bukti Timbangan / Mutu Barang (Opsional, JPG/PNG/WEBP/PDF)</label>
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

    document.getElementById('qcLotSummary').innerHTML =
      'Koperasi Primer: <strong>' + data.primer_name + '</strong> &rarr; Buyer: <strong>' + (data.buyer_name || '-') + '</strong><br>' +
      'Komoditas &amp; Grade: <strong>' + data.product_name + ' (' + data.selected_grade + ')</strong><br>' +
      'Volume Komitmen Lot: <strong>' + currentCommittedQty.toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + currentUnitLabel + '</strong>';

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

  function initFilterableTable(config) {
    const table = document.getElementById(config.tableId);
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById(config.noMatchRowId);
    const searchInput = document.getElementById(config.searchInputId);
    const stageFilter = document.getElementById(config.stageFilterId);
    const bar = document.getElementById(config.barId);
    const info = document.getElementById(config.infoId);
    const controls = document.getElementById(config.controlsId);

    if (allRows.length === 0) return;

    const PER_PAGE = config.perPage || 5;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyFilters() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const st = stageFilter ? stageFilter.value : '';

      filteredRows = allRows.filter(function (row) {
        const matchText = q === '' || (row.getAttribute('data-search') || '').includes(q);
        const matchStage = st === '' || (row.getAttribute('data-stage') || '') === st;
        return matchText && matchStage;
      });
      renderPage(1);
    }

    function renderPage(page) {
      const total = filteredRows.length;
      const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, page), totalPages);

      allRows.forEach(function (row) {
        row.style.display = 'none';
      });

      if (total === 0) {
        if (noMatchRow) noMatchRow.style.display = '';
        if (bar) bar.style.display = 'none';
        return;
      }

      if (noMatchRow) noMatchRow.style.display = 'none';
      const start = (currentPage - 1) * PER_PAGE;
      const end = start + PER_PAGE;

      filteredRows.slice(start, end).forEach(function (row) {
        row.style.display = '';
      });

      if (total <= PER_PAGE) {
        if (bar) bar.style.display = 'none';
        return;
      }

      bar.style.display = 'flex';
      info.innerHTML =
        'Menampilkan <strong>' + (start + 1) + '&ndash;' + Math.min(end, total) +
        '</strong> dari <strong>' + total +
        '</strong> ' + config.entityLabel + ' (Halaman <strong>' + currentPage + '</strong> dari ' + totalPages + ')';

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
        numBtn.addEventListener('click', function () {
          renderPage(i);
        });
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

    if (searchInput) searchInput.addEventListener('input', applyFilters);
    if (stageFilter) stageFilter.addEventListener('change', applyFilters);

    renderPage(1);
  }

  document.addEventListener('DOMContentLoaded', function () {
    initFilterableTable({
      tableId: 'qcQueueTable',
      noMatchRowId: 'queueNoMatchRow',
      searchInputId: 'queueSearchInput',
      stageFilterId: 'queueStageFilter',
      barId: 'queuePaginationBar',
      infoId: 'queuePaginationInfo',
      controlsId: 'queuePaginationControls',
      perPage: 5,
      entityLabel: 'lot antrean QC'
    });

    initFilterableTable({
      tableId: 'issuedBastsTable',
      noMatchRowId: 'bastNoMatchRow',
      searchInputId: 'bastSearchInput',
      stageFilterId: 'bastStageFilter',
      barId: 'bastPaginationBar',
      infoId: 'bastPaginationInfo',
      controlsId: 'bastPaginationControls',
      perPage: 5,
      entityLabel: 'dokumen BAST'
    });
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>