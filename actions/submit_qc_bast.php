<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$isAjax = (
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
);

function respondQc(bool $ok, string $message, bool $isAjax = false): never
{
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($ok ? 200 : 422);
        echo json_encode(['success' => $ok, 'message' => $message]);
        exit;
    }
    $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $message;
    $param = $ok ? 'msg=' . urlencode($message) : 'err=' . urlencode($message);
    header('Location: ' . BASE_URL . '/sekunder/qc_bast.php?' . $param);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondQc(false, 'Metode permintaan tidak valid.', $isAjax);
}

$db = getDB();
requireAuth([ROLE_SEKUNDER]);
requireValidCsrf();

$allocationId = (int) ($_POST['allocation_id'] ?? 0);
$grossReceived = round((float) ($_POST['gross_received_qty'] ?? 0), 2);
$acceptedQty = round((float) ($_POST['accepted_qty'] ?? 0), 2);
$rejectedQty = round((float) ($_POST['rejected_qty'] ?? 0), 2);
$gradeVerified = trim($_POST['grade_verified'] ?? '');
$qcNotes = trim($_POST['qc_notes'] ?? '');

if ($allocationId <= 0 || $grossReceived <= 0 || $acceptedQty < 0 || $rejectedQty < 0 || $gradeVerified === '') {
    respondQc(false, 'Lengkapi seluruh data penimbangan QC dan hasil verifikasi grade.', $isAjax);
}

if (($acceptedQty + $rejectedQty) > $grossReceived) {
    respondQc(false, 'Jumlah volume lolos QC dan reject tidak boleh melebihi berat kotor diterima.', $isAjax);
}

try {
    $qcPhotoPath = null;
    if (!empty($_FILES['qc_photo']['name'])) {
        $qcPhotoPath = validateAndStoreUpload($_FILES['qc_photo'], 'qc', ['jpg', 'jpeg', 'png', 'webp', 'pdf']);
    }

    $db->beginTransaction();

    $stmt = $db->prepare("
        SELECT
            ta.*,
            dt.id AS ticket_id,
            dt.remaining_qty AS ticket_remaining_qty,
            c.id AS contract_id,
            c.contract_type,
            c.total_qty AS contract_total_qty,
            c.locked_buyer_unit_price,
            c.operator_fee_pct,
            c.reserve_fund_pct,
            b.buyer_tier,
            b.top_days,
            coop.bank_account_number AS primer_bank_account
        FROM ticket_allocations ta
        INNER JOIN demand_tickets dt ON ta.ticket_id = dt.id
        INNER JOIN contracts c ON dt.contract_id = c.id
        INNER JOIN buyers b ON c.buyer_id = b.id
        INNER JOIN cooperatives coop ON ta.primer_id = coop.id
        WHERE ta.id = :id
        FOR UPDATE
    ");
    $stmt->execute([':id' => $allocationId]);
    $alloc = $stmt->fetch();

    if (!$alloc) {
        throw new RuntimeException('Data alokasi pengiriman tidak ditemukan.');
    }
    if (!in_array($alloc['status'], ['DISPATCHED', 'DELIVERED_PENDING_QC'], true)) {
        throw new RuntimeException('Alokasi belum berstatus dikirim atau sudah diperiksa QC sebelumnya.');
    }

    $chkExisting = $db->prepare("SELECT id FROM qc_inspections WHERE allocation_id = :aid LIMIT 1");
    $chkExisting->execute([':aid' => $allocationId]);
    if ($chkExisting->fetch()) {
        throw new RuntimeException('BAST untuk alokasi ini sudah pernah diterbitkan.');
    }

    $allocatedQty = (float) $alloc['allocated_qty'];
    $shrinkageQty = max(0.0, round($allocatedQty - $grossReceived, 2));
    $bastNumber = 'BAST-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

    // 1. Simpan Hasil QC & Terbitkan BAST
    $insQc = $db->prepare("
        INSERT INTO qc_inspections (
            allocation_id, bast_number, bast_status, gross_received_qty,
            accepted_qty, rejected_qty, shrinkage_qty, grade_verified,
            qc_notes, qc_photo_file, inspected_at
        ) VALUES (
            :aid, :bast, 'ISSUED_PENDING_BUYER', :gross,
            :acc, :rej, :shrink, :grade,
            :notes, :photo, NOW()
        )
    ");
    $insQc->execute([
        ':aid'    => $allocationId,
        ':bast'   => $bastNumber,
        ':gross'  => $grossReceived,
        ':acc'    => $acceptedQty,
        ':rej'    => $rejectedQty,
        ':shrink' => $shrinkageQty,
        ':grade'  => $gradeVerified,
        ':notes'  => $qcNotes !== '' ? $qcNotes : null,
        ':photo'  => $qcPhotoPath,
    ]);

    // 2. Perbarui Status Alokasi & Skor Reputasi Koperasi Primer
    $newAllocStatus = ($rejectedQty > 0) ? 'QC_PARTIAL_REJECT' : 'QC_PASSED';
    $db->prepare("UPDATE ticket_allocations SET status = :st WHERE id = :id")
       ->execute([':st' => $newAllocStatus, ':id' => $allocationId]);

    if ($rejectedQty <= 0 && $acceptedQty > 0) {
        $db->prepare("
            UPDATE cooperatives
            SET reliability_score = LEAST(100, reliability_score + 2)
            WHERE id = :pid AND type = 'PRIMER'
        ")->execute([':pid' => (int) $alloc['primer_id']]);
    }

    // 3. Cek apakah seluruh alokasi pada tiket ini selesai QC -> ubah status tiket ke COMPLETED
    $unfinishedAllocStmt = $db->prepare("
        SELECT COUNT(*) FROM ticket_allocations
        WHERE ticket_id = :tid AND status NOT IN ('QC_PASSED', 'QC_PARTIAL_REJECT', 'DEFAULTED_H2', 'CANCELLED')
    ");
    $unfinishedAllocStmt->execute([':tid' => (int) $alloc['ticket_id']]);
    if ((float) $alloc['ticket_remaining_qty'] <= 0 && (int) $unfinishedAllocStmt->fetchColumn() === 0) {
        $db->prepare("UPDATE demand_tickets SET status = 'COMPLETED' WHERE id = :tid")
           ->execute([':tid' => (int) $alloc['ticket_id']]);
    }

    // 4. Hitung Nilai Tagihan Buyer & Split Settlement Ledger (Jika ada volume lolos QC)
    if ($acceptedQty > 0) {
        $buyerUnitPrice = (float) $alloc['locked_buyer_unit_price'];
        $primerUnitPrice = (float) $alloc['agreed_primer_unit_price'];

        $grossAcceptedBuyer = round($acceptedQty * $buyerUnitPrice, 2);
        $primerNetAmount = round($acceptedQty * $primerUnitPrice, 2);
        $totalMargin = max(0.0, round($grossAcceptedBuyer - $primerNetAmount, 2));

        $opPct = (float) $alloc['operator_fee_pct'];
        $resPct = (float) $alloc['reserve_fund_pct'];
        $totalSplitPct = $opPct + $resPct;

        if ($totalSplitPct > 0 && $totalMargin > 0) {
            $sekunderFeeAmount = round($totalMargin * ($opPct / $totalSplitPct), 2);
            $reserveFundAmount = round($totalMargin - $sekunderFeeAmount, 2);
        } else {
            $sekunderFeeAmount = $totalMargin;
            $reserveFundAmount = 0.0;
        }

        // Hitung potongan proporsional jika Buyer sudah melunasi Invoice DP
        $dpStmt = $db->prepare("
            SELECT COALESCE(SUM(gross_amount), 0)
            FROM invoices
            WHERE contract_id = :cid AND invoice_type = 'DP' AND payment_status = 'PAID'
        ");
        $dpStmt->execute([':cid' => (int) $alloc['contract_id']]);
        $paidDpTotal = (float) $dpStmt->fetchColumn();

        $contractTotalQty = max(1.0, (float) $alloc['contract_total_qty']);
        $proportionalDpDeduction = ($paidDpTotal > 0)
            ? round($paidDpTotal * ($acceptedQty / $contractTotalQty), 2)
            : 0.0;

        $netInvoiceAmount = max(0.0, round($grossAcceptedBuyer - $proportionalDpDeduction, 2));
        $isTier2 = ($alloc['buyer_tier'] === 'TIER_2_TOP');
        $topDays = max(1, (int) ($alloc['top_days'] ?? 14));
        $dueDate = $isTier2
            ? date('Y-m-d', strtotime('+' . $topDays . ' days'))
            : date('Y-m-d', strtotime('+2 days'));

        $invNumber = 'INV-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $invType = $isTier2 ? 'FULL_TOP' : 'SETTLEMENT_FINAL';
        $invStatus = ($netInvoiceAmount <= 0) ? 'PAID' : 'UNPAID';

        $insInv = $db->prepare("
            INSERT INTO invoices (
                invoice_number, contract_id, invoice_type, gross_amount, due_date, payment_status, paid_at
            ) VALUES (
                :inum, :cid, :itype, :amt, :due, :pst, :paid_at
            )
        ");
        $insInv->execute([
            ':inum'    => $invNumber,
            ':cid'     => (int) $alloc['contract_id'],
            ':itype'   => $invType,
            ':amt'     => $netInvoiceAmount,
            ':due'     => $dueDate,
            ':pst'     => $invStatus,
            ':paid_at' => ($invStatus === 'PAID') ? date('Y-m-d H:i:s') : null,
        ]);

        if ($isTier2 && $netInvoiceAmount > 0) {
            $db->prepare("
                UPDATE buyers
                SET current_exposure = current_exposure + :amt
                WHERE id = (SELECT buyer_id FROM contracts WHERE id = :cid)
            ")->execute([
                ':amt' => $netInvoiceAmount,
                ':cid' => (int) $alloc['contract_id'],
            ]);
        }

        // Tentukan status awal pencairan Primer (buka langsung jika tagihan Buyer sudah tertutup DP penuh)
        if ($invStatus === 'PAID') {
            $primerDisburseStatus = !empty($alloc['primer_bank_account']) ? 'PENDING_TRANSFER' : 'PENDING_BANK_DATA';
        } else {
            $primerDisburseStatus = 'HOLD_UNPAID_BUYER';
        }

        $insLedger = $db->prepare("
            INSERT INTO settlement_ledgers (
                allocation_id, cooperative_id, recipient_type, net_payout_amount, disbursement_status
            ) VALUES (
                :aid, :cid, :rtype, :amt, :dst
            )
        ");

        // Buku Besar 1: Hak Bersih Koperasi Primer
        $insLedger->execute([
            ':aid'   => $allocationId,
            ':cid'   => (int) $alloc['primer_id'],
            ':rtype' => 'PRIMER_NET',
            ':amt'   => $primerNetAmount,
            ':dst'   => $primerDisburseStatus,
        ]);

        // Buku Besar 2: Fee Operator Koperasi Sekunder
        if ($sekunderFeeAmount > 0) {
            $insLedger->execute([
                ':aid'   => $allocationId,
                ':cid'   => SEKUNDER_COOP_ID,
                ':rtype' => 'SEKUNDER_FEE',
                ':amt'   => $sekunderFeeAmount,
                ':dst'   => ($invStatus === 'PAID') ? 'DISBURSED' : 'HOLD_UNPAID_BUYER',
            ]);
        }

        // Buku Besar 3: Dana Cadangan Risiko Jaringan
        if ($reserveFundAmount > 0) {
            $insLedger->execute([
                ':aid'   => $allocationId,
                ':cid'   => SEKUNDER_COOP_ID,
                ':rtype' => 'RESERVE_FUND',
                ':amt'   => $reserveFundAmount,
                ':dst'   => ($invStatus === 'PAID') ? 'DISBURSED' : 'HOLD_UNPAID_BUYER',
            ]);
        }
    }

    $db->commit();
    respondQc(true, 'Pemeriksaan QC selesai & BAST ' . $bastNumber . ' berhasil diterbitkan.', $isAjax);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    respondQc(false, $e->getMessage(), $isAjax);
}