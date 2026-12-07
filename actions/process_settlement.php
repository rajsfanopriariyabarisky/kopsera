<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$isAjax = (
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
);

function respondSettlement(bool $ok, string $message, bool $isAjax = false): never
{
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($ok ? 200 : 422);
        echo json_encode(['success' => $ok, 'message' => $message]);
        exit;
    }
    $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $message;
    $param = $ok ? 'msg=' . urlencode($message) : 'err=' . urlencode($message);
    header('Location: ' . BASE_URL . '/sekunder/finance_settlement.php?' . $param);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondSettlement(false, 'Metode permintaan tidak valid.', $isAjax);
}

$db = getDB();
requireAuth([ROLE_SEKUNDER]);
requireValidCsrf();

$action = $_POST['form_action'] ?? '';

try {
    if ($action === 'verify_invoice') {
        $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
        if ($invoiceId <= 0) {
            throw new RuntimeException('ID tagihan tidak valid.');
        }

        $db->beginTransaction();

        $stmt = $db->prepare("
            SELECT
                i.*,
                c.id AS contract_id,
                c.status AS contract_status,
                c.buyer_id,
                b.buyer_tier
            FROM invoices i
            INNER JOIN contracts c ON i.contract_id = c.id
            INNER JOIN buyers b ON c.buyer_id = b.id
            WHERE i.id = :id
            FOR UPDATE
        ");
        $stmt->execute([':id' => $invoiceId]);
        $inv = $stmt->fetch();

        if (!$inv) {
            throw new RuntimeException('Data tagihan tidak ditemukan.');
        }
        if ($inv['payment_status'] === 'PAID') {
            throw new RuntimeException('Tagihan ini sudah berstatus lunas.');
        }

        // 1. Tandai Invoice Lunas
        $db->prepare("
            UPDATE invoices
            SET payment_status = 'PAID',
                paid_at = NOW()
            WHERE id = :id
        ")->execute([':id' => $invoiceId]);

        // 2. Jika ini adalah pelunasan DP, aktifkan kontrak yang menunggu DP
        if ($inv['invoice_type'] === 'DP' && $inv['contract_status'] === 'WAITING_DP') {
            $db->prepare("UPDATE contracts SET status = 'ACTIVE' WHERE id = :cid")
               ->execute([':cid' => (int) $inv['contract_id']]);
        }

        // 3. Jika Buyer Tier 2 TOP melunasi tagihan, kembalikan plafon kredit terpakai
        if ($inv['buyer_tier'] === 'TIER_2_TOP' && in_array($inv['invoice_type'], ['SETTLEMENT_FINAL', 'FULL_TOP'], true)) {
            $db->prepare("
                UPDATE buyers
                SET current_exposure = GREATEST(0, current_exposure - :amt)
                WHERE id = :bid
            ")->execute([
                ':amt' => (float) $inv['gross_amount'],
                ':bid' => (int) $inv['buyer_id'],
            ]);
        }

        // 4. Cek apakah masih ada invoice pelunasan yang belum PAID pada kontrak ini; jika sudah lunas semua, buka kunci ledger
        $unpaidFinalStmt = $db->prepare("
            SELECT COUNT(*) FROM invoices
            WHERE contract_id = :cid
              AND invoice_type IN ('SETTLEMENT_FINAL', 'FULL_TOP')
              AND payment_status <> 'PAID'
        ");
        $unpaidFinalStmt->execute([':cid' => (int) $inv['contract_id']]);

        if ((int) $unpaidFinalStmt->fetchColumn() === 0) {
            // Buka kunci hak Koperasi Primer sesuai kelengkapan nomor rekening bank
            $db->prepare("
                UPDATE settlement_ledgers sl
                INNER JOIN ticket_allocations ta ON sl.allocation_id = ta.id
                INNER JOIN demand_tickets dt ON ta.ticket_id = dt.id
                INNER JOIN cooperatives coop ON sl.cooperative_id = coop.id
                SET sl.disbursement_status = CASE
                    WHEN coop.bank_account_number IS NOT NULL AND coop.bank_account_number <> '' THEN 'PENDING_TRANSFER'
                    ELSE 'PENDING_BANK_DATA'
                END
                WHERE dt.contract_id = :cid
                  AND sl.recipient_type = 'PRIMER_NET'
                  AND sl.disbursement_status = 'HOLD_UNPAID_BUYER'
            ")->execute([':cid' => (int) $inv['contract_id']]);

            // Buka kunci fee operator & dana cadangan Koperasi Sekunder
            $db->prepare("
                UPDATE settlement_ledgers sl
                INNER JOIN ticket_allocations ta ON sl.allocation_id = ta.id
                INNER JOIN demand_tickets dt ON ta.ticket_id = dt.id
                SET sl.disbursement_status = 'DISBURSED',
                    sl.disbursed_at = NOW()
                WHERE dt.contract_id = :cid
                  AND sl.recipient_type IN ('SEKUNDER_FEE', 'RESERVE_FUND')
                  AND sl.disbursement_status = 'HOLD_UNPAID_BUYER'
            ")->execute([':cid' => (int) $inv['contract_id']]);
        }

        $db->commit();
        respondSettlement(true, 'Pembayaran untuk ' . $inv['invoice_number'] . ' berhasil diverifikasi lunas dan buku besar telah dibuka.', $isAjax);
    } elseif ($action === 'disburse_primer') {
        $ledgerId = (int) ($_POST['ledger_id'] ?? 0);
        $transferRef = trim($_POST['transfer_reference'] ?? '');

        if ($ledgerId <= 0 || $transferRef === '') {
            throw new RuntimeException('ID pencairan dan nomor referensi transfer bank wajib diisi.');
        }

        $db->beginTransaction();

        $stmt = $db->prepare("
            SELECT sl.*, coop.name AS primer_name, coop.bank_account_number
            FROM settlement_ledgers sl
            INNER JOIN cooperatives coop ON sl.cooperative_id = coop.id
            WHERE sl.id = :id AND sl.recipient_type = 'PRIMER_NET'
            FOR UPDATE
        ");
        $stmt->execute([':id' => $ledgerId]);
        $ledger = $stmt->fetch();

        if (!$ledger) {
            throw new RuntimeException('Data pencairan Koperasi Primer tidak ditemukan.');
        }
        if ($ledger['disbursement_status'] !== 'PENDING_TRANSFER') {
            throw new RuntimeException('Pencairan tidak dapat diproses (Status saat ini: ' . $ledger['disbursement_status'] . ').');
        }
        if (empty($ledger['bank_account_number'])) {
            throw new RuntimeException('Nomor rekening bank Koperasi Primer belum terisi.');
        }

        $db->prepare("
            UPDATE settlement_ledgers
            SET disbursement_status = 'DISBURSED',
                transfer_reference = :ref,
                disbursed_at = NOW()
            WHERE id = :id
        ")->execute([
            ':ref' => $transferRef,
            ':id'  => $ledgerId,
        ]);

        $db->commit();
        respondSettlement(
            true,
            'Dana sebesar ' . formatRupiah($ledger['net_payout_amount']) . ' berhasil dicairkan ke ' . $ledger['primer_name'] . ' (Ref: ' . $transferRef . ').',
            $isAjax
        );
    } else {
        throw new RuntimeException('Jenis aksi keuangan tidak dikenali.');
    }
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    respondSettlement(false, $e->getMessage(), $isAjax);
}