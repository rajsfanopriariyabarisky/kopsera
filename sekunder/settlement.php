<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$db = getDB();
$currentUser = requireAuth([ROLE_SEKUNDER]);
$pageTitle = 'Verifikasi Invoice & Split-Ledger';

$sekunderCoopId = (int) ($currentUser['cooperative_id'] ?? 0);
$sekunderStmt = $db->prepare("
    SELECT id
    FROM cooperatives
    WHERE id = :id
      AND type = 'SEKUNDER'
      AND verification_status = 'VERIFIED'
    LIMIT 1
");
$sekunderStmt->execute([':id' => $sekunderCoopId]);
if ($sekunderCoopId <= 0 || !$sekunderStmt->fetchColumn()) {
    http_response_code(403);
    exit('403 Forbidden - Identitas Koperasi Sekunder tidak valid.');
}

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = $_POST['form_action'] ?? '';

    try {
        if ($action === 'verify_invoice_paid') {
            $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($reason === '') {
                throw new RuntimeException('Catatan verifikasi mutasi bank wajib diisi.');
            }

            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT
                    i.*,
                    c.buyer_id,
                    c.primer_id AS contract_primer_id,
                    c.sekunder_id AS contract_sekunder_id,
                    c.status AS contract_status,
                    b.tier AS buyer_tier,
                    dt.id AS linked_ticket_id,
                    dt.contract_id AS ticket_contract_id,
                    dt.primer_id AS ticket_primer_id,
                    contract_sekunder.type AS contract_sekunder_type,
                    contract_sekunder.verification_status AS contract_sekunder_verification_status,
                    contract_primer.type AS contract_primer_type,
                    contract_primer.verification_status AS contract_primer_verification_status,
                    contract_primer.parent_sekunder_id AS contract_primer_parent_sekunder_id
                FROM invoices i
                INNER JOIN contracts c ON i.contract_id = c.id
                INNER JOIN buyers b ON c.buyer_id = b.id
                INNER JOIN cooperatives contract_sekunder ON contract_sekunder.id = c.sekunder_id
                LEFT JOIN cooperatives contract_primer ON contract_primer.id = c.primer_id
                LEFT JOIN demand_tickets dt ON dt.id = i.ticket_id
                WHERE i.id = :id
                  AND c.sekunder_id = :sekunder_id
                FOR UPDATE
            ");
            $stmt->execute([
                ':id' => $invoiceId,
                ':sekunder_id' => $sekunderCoopId,
            ]);
            $inv = $stmt->fetch();

            if (!$inv) {
                throw new RuntimeException('Data invoice tidak ditemukan.');
            }
            if (
                (int) $inv['contract_sekunder_id'] !== $sekunderCoopId
                || ($inv['contract_sekunder_type'] ?? '') !== 'SEKUNDER'
                || ($inv['contract_sekunder_verification_status'] ?? '') !== 'VERIFIED'
                || (int) ($inv['contract_primer_id'] ?? 0) <= 0
                || ($inv['contract_primer_type'] ?? '') !== 'PRIMER'
                || ($inv['contract_primer_verification_status'] ?? '') !== 'VERIFIED'
                || (int) ($inv['contract_primer_parent_sekunder_id'] ?? 0) !== $sekunderCoopId
            ) {
                throw new RuntimeException('Relasi Sekunder dan Primer pada kontrak tidak valid.');
            }
            if (
                $inv['ticket_id'] !== null
                && (
                    (int) ($inv['linked_ticket_id'] ?? 0) <= 0
                    || (int) $inv['ticket_contract_id'] !== (int) $inv['contract_id']
                    || (int) $inv['ticket_primer_id'] !== (int) $inv['contract_primer_id']
                )
            ) {
                throw new RuntimeException('Ticket invoice tidak konsisten dengan kontrak kanonis.');
            }
            if ($inv['payment_status'] === 'PAID_VERIFIED') {
                throw new RuntimeException('Invoice ini sudah berstatus lunas terverifikasi (PAID_VERIFIED).');
            }
            if (!in_array($inv['payment_status'], ['UNPAID', 'PARTIAL', 'OVERDUE'], true)) {
                throw new RuntimeException('Status invoice tidak valid untuk diverifikasi lunas.');
            }

            // 1. Tandai Invoice Lunas Terverifikasi
            $updInv = $db->prepare("
                UPDATE invoices i
                INNER JOIN contracts c ON c.id = i.contract_id
                SET i.payment_status = 'PAID_VERIFIED',
                    i.verified_by = :uid,
                    i.verified_at = NOW()
                WHERE i.id = :id
                  AND c.sekunder_id = :sekunder_id
                  AND i.payment_status = :previous_status
            ");
            $updInv->execute([
                ':uid' => (int) $currentUser['id'],
                ':id' => $invoiceId,
                ':sekunder_id' => $sekunderCoopId,
                ':previous_status' => $inv['payment_status'],
            ]);
            if ($updInv->rowCount() !== 1) {
                throw new RuntimeException('Status invoice berubah atau gagal diperbarui; verifikasi dibatalkan.');
            }

            // 2. Jika ini Invoice DOWN_PAYMENT untuk Kontrak WAITING_DP, aktifkan kontrak
            if ($inv['invoice_type'] === 'DOWN_PAYMENT' && $inv['contract_status'] === 'WAITING_DP') {
                $updContract = $db->prepare("
                    UPDATE contracts
                    SET status = 'ACTIVE'
                    WHERE id = :cid
                      AND sekunder_id = :sekunder_id
                      AND status = 'WAITING_DP'
                ");
                $updContract->execute([
                    ':cid' => (int) $inv['contract_id'],
                    ':sekunder_id' => $sekunderCoopId,
                ]);
                if ($updContract->rowCount() !== 1) {
                    throw new RuntimeException('Status kontrak berubah atau gagal diaktifkan; verifikasi dibatalkan.');
                }
            }

            // 3. Jika Buyer Tier 2 TOP melunasi FINAL_SETTLEMENT, pulihkan plafon kreditnya
            if ($inv['buyer_tier'] === 'TIER_2_TOP' && $inv['invoice_type'] === 'FINAL_SETTLEMENT') {
                $db->prepare("
                    UPDATE buyers AS buyer
                    SET current_exposure = GREATEST(0, current_exposure - :amt)
                    WHERE buyer.id = :bid
                      AND EXISTS (
                          SELECT 1
                          FROM contracts c
                          WHERE c.id = :cid
                            AND c.buyer_id = buyer.id
                            AND c.sekunder_id = :sekunder_id
                      )
                ")->execute([
                    ':amt' => (float) $inv['gross_amount'],
                    ':bid' => (int) $inv['buyer_id'],
                    ':cid' => (int) $inv['contract_id'],
                    ':sekunder_id' => $sekunderCoopId,
                ]);
            }

            // 4. Perbarui status Split-Ledger yang terhubung dengan invoice ini
            $ledgersStmt = $db->prepare("
                SELECT
                    sl.id,
                    sl.recipient_type,
                    sl.disbursement_status,
                    sl.cooperative_id,
                    sl.allocation_id,
                    recipient.id AS recipient_id,
                    recipient.type AS recipient_coop_type,
                    recipient.verification_status AS recipient_verification_status,
                    recipient.bank_account_number,
                    i.ticket_id AS invoice_ticket_id,
                    da.id AS allocation_row_id,
                    da.ticket_id AS allocation_ticket_id,
                    da.primer_id AS allocation_primer_id,
                    dt.id AS ticket_row_id,
                    dt.contract_id AS ticket_contract_id,
                    dt.primer_id AS ticket_primer_id,
                    c.id AS contract_id,
                    c.primer_id AS contract_primer_id,
                    c.sekunder_id AS contract_sekunder_id
                FROM settlement_ledgers sl
                INNER JOIN invoices i ON i.id = sl.invoice_id
                INNER JOIN contracts c ON c.id = i.contract_id
                LEFT JOIN cooperatives recipient ON recipient.id = sl.cooperative_id
                LEFT JOIN demand_allocations da ON da.id = sl.allocation_id
                LEFT JOIN demand_tickets dt ON dt.id = COALESCE(da.ticket_id, i.ticket_id)
                WHERE sl.invoice_id = :inv_id
                  AND c.sekunder_id = :sekunder_id
                FOR UPDATE
            ");
            $ledgersStmt->execute([
                ':inv_id' => $invoiceId,
                ':sekunder_id' => $sekunderCoopId,
            ]);

            $updLedger = $db->prepare("
                UPDATE settlement_ledgers sl
                INNER JOIN invoices i ON i.id = sl.invoice_id
                INNER JOIN contracts c ON c.id = i.contract_id
                SET sl.disbursement_status = :next_status
                WHERE sl.id = :id
                  AND sl.invoice_id = :invoice_id
                  AND c.sekunder_id = :sekunder_id
                  AND sl.disbursement_status = :previous_status
            ");
            foreach ($ledgersStmt->fetchAll() as $lg) {
                if (!in_array($lg['recipient_type'], ['PRIMER_NET', 'SEKUNDER_FEE', 'KOPERASI_RESERVE'], true)) {
                    throw new RuntimeException('Jenis penerima settlement ledger tidak valid.');
                }
                if (
                    ($lg['allocation_id'] !== null && (
                        (int) ($lg['allocation_row_id'] ?? 0) <= 0
                        || (int) ($lg['allocation_ticket_id'] ?? 0) <= 0
                        || (int) ($lg['allocation_primer_id'] ?? 0) !== (int) $lg['contract_primer_id']
                        || (int) ($lg['ticket_row_id'] ?? 0) <= 0
                        || (int) $lg['allocation_ticket_id'] !== (int) $lg['ticket_row_id']
                    ))
                    || ($lg['ticket_row_id'] !== null && (
                        (int) $lg['ticket_contract_id'] !== (int) $lg['contract_id']
                        || (int) $lg['ticket_primer_id'] !== (int) $lg['contract_primer_id']
                    ))
                    || ($lg['invoice_ticket_id'] !== null && (
                        (int) ($lg['ticket_row_id'] ?? 0) <= 0
                        || (int) $lg['invoice_ticket_id'] !== (int) $lg['ticket_row_id']
                    ))
                ) {
                    throw new RuntimeException('Relasi Primer pada settlement ledger tidak konsisten dengan ticket dan kontrak.');
                }
                if (
                    in_array($lg['recipient_type'], ['SEKUNDER_FEE', 'KOPERASI_RESERVE'], true)
                    && (
                        (int) ($lg['recipient_id'] ?? 0) <= 0
                        || (int) $lg['cooperative_id'] !== (int) $lg['contract_sekunder_id']
                        || ($lg['recipient_coop_type'] ?? '') !== 'SEKUNDER'
                        || ($lg['recipient_verification_status'] ?? '') !== 'VERIFIED'
                    )
                ) {
                    throw new RuntimeException('Penerima fee atau reserve tidak sesuai dengan Koperasi Sekunder kontrak.');
                }
                if (
                    $lg['recipient_type'] === 'PRIMER_NET'
                    && (
                        (int) ($lg['recipient_id'] ?? 0) <= 0
                        || (int) $lg['cooperative_id'] !== (int) $lg['contract_primer_id']
                    )
                ) {
                    throw new RuntimeException('Penerima Primer pada ledger tidak sesuai dengan Primer kontrak.');
                }
                if (
                    $lg['recipient_type'] === 'PRIMER_NET'
                    && $lg['disbursement_status'] === 'TRANSFERRED'
                    && $inv['payment_status'] !== 'PAID_VERIFIED'
                ) {
                    throw new RuntimeException('Ledger Primer sudah tercatat cair sebelum invoice PAID_VERIFIED; verifikasi dihentikan untuk rekonsiliasi.');
                }
                if ($lg['recipient_type'] === 'PRIMER_NET') {
                    if (!in_array($lg['disbursement_status'], ['PENDING_TRANSFER', 'PENDING_BANK_DATA'], true)) {
                        throw new RuntimeException('Status ledger Primer tidak valid untuk diperbarui saat verifikasi invoice.');
                    }
                    $nextSt = !empty($lg['bank_account_number']) ? 'PENDING_TRANSFER' : 'PENDING_BANK_DATA';
                } elseif ($lg['disbursement_status'] === 'PENDING_TRANSFER') {
                    $nextSt = 'ALLOCATED';
                } elseif ($lg['disbursement_status'] === 'ALLOCATED') {
                    $nextSt = 'ALLOCATED';
                } elseif ($lg['disbursement_status'] === 'TRANSFERRED') {
                    $nextSt = 'TRANSFERRED';
                } else {
                    throw new RuntimeException('Status ledger fee atau reserve tidak valid untuk diperbarui saat verifikasi invoice.');
                }
                if ($lg['disbursement_status'] !== $nextSt) {
                    $updLedger->execute([
                        ':next_status' => $nextSt,
                        ':id' => (int) $lg['id'],
                        ':invoice_id' => $invoiceId,
                        ':sekunder_id' => $sekunderCoopId,
                        ':previous_status' => $lg['disbursement_status'],
                    ]);
                    if ($updLedger->rowCount() !== 1) {
                        throw new RuntimeException('Status settlement ledger berubah atau gagal diperbarui.');
                    }
                }
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'invoices',
                $invoiceId,
                'CONFIRM_BUYER_INVOICE_PAID',
                ['payment_status' => $inv['payment_status']],
                ['payment_status' => 'PAID_VERIFIED', 'gross_amount' => $inv['gross_amount']],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Pembayaran Invoice ' . $inv['invoice_number'] . ' diverifikasi lunas. Dana hak Koperasi Primer siap ditransfer.';
        } elseif ($action === 'disburse_primer_ledger') {
            $ledgerId = (int) ($_POST['ledger_id'] ?? 0);
            $transferRef = trim($_POST['transfer_reference'] ?? '');
            $reason = trim($_POST['audit_reason'] ?? '');

            if ($transferRef === '' || $reason === '') {
                throw new RuntimeException('Nomor referensi transfer bank dan catatan audit wajib diisi.');
            }

            $db->beginTransaction();

            $lStmt = $db->prepare("
                SELECT
                    sl.*,
                    coop.id AS recipient_id,
                    coop.name AS primer_name,
                    coop.bank_account_number,
                    inv.payment_status AS invoice_payment_status,
                    inv.contract_id AS invoice_contract_id,
                    inv.ticket_id AS invoice_ticket_id,
                    c.sekunder_id AS contract_sekunder_id,
                    c.primer_id AS contract_primer_id,
                    contract_sekunder.type AS contract_sekunder_type,
                    contract_sekunder.verification_status AS contract_sekunder_verification_status,
                    contract_primer.type AS contract_primer_type,
                    contract_primer.verification_status AS contract_primer_verification_status,
                    contract_primer.parent_sekunder_id AS contract_primer_parent_sekunder_id,
                    da.id AS allocation_row_id,
                    da.ticket_id AS allocation_ticket_id,
                    da.primer_id AS allocation_primer_id,
                    dt.id AS ticket_id,
                    dt.contract_id AS ticket_contract_id,
                    dt.primer_id AS ticket_primer_id,
                    dt.status AS ticket_status
                FROM settlement_ledgers sl
                INNER JOIN invoices inv ON sl.invoice_id = inv.id
                INNER JOIN contracts c ON inv.contract_id = c.id
                INNER JOIN cooperatives contract_sekunder ON contract_sekunder.id = c.sekunder_id
                LEFT JOIN cooperatives coop ON sl.cooperative_id = coop.id
                LEFT JOIN cooperatives contract_primer ON contract_primer.id = c.primer_id
                LEFT JOIN demand_allocations da ON sl.allocation_id = da.id
                LEFT JOIN demand_tickets dt ON dt.id = COALESCE(da.ticket_id, inv.ticket_id)
                WHERE sl.id = :id
                  AND c.sekunder_id = :sekunder_id
                FOR UPDATE
            ");
            $lStmt->execute([
                ':id' => $ledgerId,
                ':sekunder_id' => $sekunderCoopId,
            ]);
            $ledger = $lStmt->fetch();

            if (!$ledger || $ledger['recipient_type'] !== 'PRIMER_NET') {
                throw new RuntimeException('Entri pencairan dana Primer tidak ditemukan.');
            }
            if (
                (int) $ledger['contract_sekunder_id'] !== $sekunderCoopId
                || ($ledger['contract_sekunder_type'] ?? '') !== 'SEKUNDER'
                || ($ledger['contract_sekunder_verification_status'] ?? '') !== 'VERIFIED'
                || (int) ($ledger['contract_primer_id'] ?? 0) <= 0
                || ($ledger['contract_primer_type'] ?? '') !== 'PRIMER'
                || ($ledger['contract_primer_verification_status'] ?? '') !== 'VERIFIED'
                || (int) ($ledger['contract_primer_parent_sekunder_id'] ?? 0) !== $sekunderCoopId
                || (int) ($ledger['recipient_id'] ?? 0) !== (int) $ledger['cooperative_id']
                || (int) $ledger['cooperative_id'] !== (int) $ledger['contract_primer_id']
            ) {
                throw new RuntimeException('Penerima Primer atau relasi tenant pada settlement ledger tidak valid.');
            }
            if (
                $ledger['allocation_id'] === null
                || (int) ($ledger['allocation_row_id'] ?? 0) <= 0
                || (int) ($ledger['allocation_ticket_id'] ?? 0) <= 0
                || (int) ($ledger['ticket_id'] ?? 0) <= 0
            ) {
                throw new RuntimeException('Pencairan PRIMER_NET wajib memiliki allocation, ticket, dan kontrak yang valid.');
            }
            if (
                ($ledger['allocation_id'] !== null && (
                    (int) ($ledger['allocation_row_id'] ?? 0) <= 0
                    || (int) ($ledger['allocation_ticket_id'] ?? 0) <= 0
                    || (int) ($ledger['allocation_primer_id'] ?? 0) !== (int) $ledger['contract_primer_id']
                    || (int) ($ledger['ticket_id'] ?? 0) <= 0
                    || (int) $ledger['allocation_ticket_id'] !== (int) $ledger['ticket_id']
                ))
                || ($ledger['ticket_id'] !== null && (
                    (int) $ledger['ticket_contract_id'] !== (int) $ledger['invoice_contract_id']
                    || (int) $ledger['ticket_primer_id'] !== (int) $ledger['contract_primer_id']
                ))
                || ($ledger['invoice_ticket_id'] !== null && (
                    (int) ($ledger['ticket_id'] ?? 0) <= 0
                    || (int) $ledger['invoice_ticket_id'] !== (int) $ledger['ticket_id']
                ))
            ) {
                throw new RuntimeException('Relasi allocation, ticket, invoice, dan kontrak pada ledger tidak konsisten.');
            }
            if ($ledger['invoice_payment_status'] !== 'PAID_VERIFIED') {
                throw new RuntimeException('Tagihan Buyer terkait belum berstatus PAID_VERIFIED. Verifikasi pembayaran Buyer terlebih dahulu.');
            }
            if ($ledger['disbursement_status'] === 'TRANSFERRED') {
                throw new RuntimeException('Dana ledger ini sudah berstatus TRANSFERRED.');
            }
            if (!in_array($ledger['disbursement_status'], ['PENDING_TRANSFER', 'PENDING_BANK_DATA'], true)) {
                throw new RuntimeException('Status pencairan ledger tidak valid untuk ditransfer.');
            }
            if (empty($ledger['bank_account_number'])) {
                throw new RuntimeException('Rekening bank Koperasi Primer belum dilengkapi. Lengkapi di menu 5 Koperasi Primer.');
            }

            $upd = $db->prepare("
                UPDATE settlement_ledgers sl
                INNER JOIN invoices inv ON inv.id = sl.invoice_id
                INNER JOIN contracts c ON c.id = inv.contract_id
                SET sl.disbursement_status = 'TRANSFERRED',
                    sl.transfer_ref = :ref
                WHERE sl.id = :id
                  AND sl.invoice_id = :invoice_id
                  AND sl.recipient_type = 'PRIMER_NET'
                  AND sl.cooperative_id = :primer_id
                  AND c.sekunder_id = :sekunder_id
                  AND inv.payment_status = 'PAID_VERIFIED'
                  AND sl.disbursement_status = :previous_status
            ");
            $upd->execute([
                ':ref' => $transferRef,
                ':id' => $ledgerId,
                ':invoice_id' => (int) $ledger['invoice_id'],
                ':primer_id' => (int) $ledger['contract_primer_id'],
                ':sekunder_id' => $sekunderCoopId,
                ':previous_status' => $ledger['disbursement_status'],
            ]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('Status ledger berubah atau pencairan gagal dicatat; transaksi dibatalkan.');
            }

            // Jika seluruh pencairan Primer pada tiket ini sudah TRANSFERRED, naikkan status tiket ke SETTLED
            if (!empty($ledger['ticket_id'])) {
                $ticketLedgersStmt = $db->prepare("
                    SELECT
                        sl.id,
                        sl.disbursement_status,
                        sl.cooperative_id,
                        sl.allocation_id,
                        inv.payment_status AS invoice_payment_status,
                        da.id AS allocation_row_id,
                        da.ticket_id AS allocation_ticket_id,
                        da.primer_id AS allocation_primer_id,
                        inv.ticket_id AS invoice_ticket_id,
                        dt.id AS ticket_id,
                        dt.contract_id AS ticket_contract_id,
                        dt.primer_id AS ticket_primer_id,
                        c.id AS contract_id,
                        c.primer_id AS contract_primer_id
                    FROM settlement_ledgers sl
                    INNER JOIN invoices inv ON inv.id = sl.invoice_id
                    INNER JOIN contracts c ON c.id = inv.contract_id
                    LEFT JOIN demand_allocations da ON sl.allocation_id = da.id
                    INNER JOIN demand_tickets dt ON dt.id = COALESCE(da.ticket_id, inv.ticket_id)
                    WHERE dt.id = :tid
                      AND c.sekunder_id = :sekunder_id
                      AND sl.recipient_type = 'PRIMER_NET'
                    ORDER BY sl.id
                    FOR UPDATE
                ");
                $ticketLedgersStmt->execute([
                    ':tid' => (int) $ledger['ticket_id'],
                    ':sekunder_id' => $sekunderCoopId,
                ]);
                $ticketLedgers = $ticketLedgersStmt->fetchAll();
                $allLedgersTransferred = true;
                $allInvoicesPaid = true;
                foreach ($ticketLedgers as $ticketLedger) {
                    if (
                        (int) $ticketLedger['ticket_contract_id'] !== (int) $ticketLedger['contract_id']
                        || (int) $ticketLedger['ticket_primer_id'] !== (int) $ticketLedger['contract_primer_id']
                        || (int) $ticketLedger['cooperative_id'] !== (int) $ticketLedger['contract_primer_id']
                        || ($ticketLedger['invoice_ticket_id'] !== null
                            && (int) $ticketLedger['invoice_ticket_id'] !== (int) $ticketLedger['ticket_id'])
                        || ($ticketLedger['allocation_id'] !== null && (
                            (int) ($ticketLedger['allocation_row_id'] ?? 0) <= 0
                            || (int) $ticketLedger['allocation_ticket_id'] !== (int) $ticketLedger['ticket_id']
                            || (int) $ticketLedger['allocation_primer_id'] !== (int) $ticketLedger['ticket_primer_id']
                        ))
                    ) {
                        throw new RuntimeException('Relasi Primer pada settlement ticket tidak konsisten.');
                    }
                    if ($ticketLedger['disbursement_status'] !== 'TRANSFERRED') {
                        $allLedgersTransferred = false;
                    }
                    if ($ticketLedger['invoice_payment_status'] !== 'PAID_VERIFIED') {
                        $allInvoicesPaid = false;
                    }
                }
                if ($allLedgersTransferred && $allInvoicesPaid && $ledger['ticket_status'] === 'QC_COMPLETED') {
                    $updTicket = $db->prepare("
                        UPDATE demand_tickets dt
                        INNER JOIN contracts c ON c.id = dt.contract_id
                        SET dt.status = 'SETTLED'
                        WHERE dt.id = :tid
                          AND c.sekunder_id = :sekunder_id
                          AND dt.status = 'QC_COMPLETED'
                    ");
                    $updTicket->execute([
                        ':tid' => (int) $ledger['ticket_id'],
                        ':sekunder_id' => $sekunderCoopId,
                    ]);
                    if ($updTicket->rowCount() !== 1) {
                        throw new RuntimeException('Status ticket berubah atau gagal diperbarui menjadi SETTLED.');
                    }
                }
            }

            writeAuditLog(
                $db,
                (int) $currentUser['id'],
                'settlement_ledgers',
                $ledgerId,
                'DISBURSE_NET_PAYOUT_TO_PRIMER',
                ['disbursement_status' => $ledger['disbursement_status']],
                [
                    'disbursement_status' => 'TRANSFERRED',
                    'ledger_code'         => $ledger['ledger_code'],
                    'primer_name'         => $ledger['primer_name'],
                    'net_amount'          => $ledger['net_amount'],
                    'transfer_ref'        => $transferRef,
                ],
                $reason
            );

            $db->commit();
            $flashSuccess = 'Pencairan dana sebesar ' . formatRupiah($ledger['net_amount']) . ' ke ' . $ledger['primer_name'] . ' berhasil dicatat.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

$invoicesStmt = $db->prepare("
    SELECT
        i.*,
        c.contract_number,
        b.company_name AS buyer_name,
        dt.ticket_code,
        c.primer_id AS contract_primer_id
    FROM invoices i
    INNER JOIN contracts c ON i.contract_id = c.id
    INNER JOIN buyers b ON c.buyer_id = b.id
    INNER JOIN cooperatives contract_sekunder ON contract_sekunder.id = c.sekunder_id
    INNER JOIN cooperatives contract_primer ON contract_primer.id = c.primer_id
    LEFT JOIN demand_tickets dt ON i.ticket_id = dt.id
    WHERE c.sekunder_id = :sekunder_id
      AND contract_sekunder.type = 'SEKUNDER'
      AND contract_sekunder.verification_status = 'VERIFIED'
      AND contract_primer.type = 'PRIMER'
      AND contract_primer.verification_status = 'VERIFIED'
      AND contract_primer.parent_sekunder_id = c.sekunder_id
      AND (
          i.ticket_id IS NULL
          OR (
              dt.id IS NOT NULL
              AND dt.contract_id = c.id
              AND dt.primer_id = c.primer_id
          )
      )
    ORDER BY FIELD(i.payment_status, 'OVERDUE', 'UNPAID', 'PARTIAL', 'PAID_VERIFIED'), i.created_at DESC
");
$invoicesStmt->execute([':sekunder_id' => $sekunderCoopId]);
$invoices = $invoicesStmt->fetchAll();

$ledgersStmt = $db->prepare("
    SELECT
        sl.*,
        coop.coop_code,
        coop.name AS primer_name,
        coop.bank_name,
        coop.bank_account_number,
        coop.bank_account_holder,
        da.allocation_lot_code,
        da.committed_qty,
        inv.invoice_number,
        inv.payment_status AS invoice_payment_status,
        inv.ticket_id AS invoice_ticket_id,
        c.id AS contract_id,
        c.primer_id AS contract_primer_id,
        dt.id AS linked_ticket_id,
        dt.contract_id AS ticket_contract_id,
        dt.primer_id AS ticket_primer_id
    FROM settlement_ledgers sl
    INNER JOIN cooperatives coop ON sl.cooperative_id = coop.id
    INNER JOIN invoices inv ON sl.invoice_id = inv.id
    INNER JOIN contracts c ON c.id = inv.contract_id
    INNER JOIN cooperatives contract_sekunder ON contract_sekunder.id = c.sekunder_id
    INNER JOIN cooperatives contract_primer ON contract_primer.id = c.primer_id
    LEFT JOIN demand_allocations da ON sl.allocation_id = da.id
    LEFT JOIN demand_tickets dt ON dt.id = COALESCE(da.ticket_id, inv.ticket_id)
    WHERE c.sekunder_id = :sekunder_id
      AND contract_sekunder.type = 'SEKUNDER'
      AND contract_sekunder.verification_status = 'VERIFIED'
      AND contract_primer.type = 'PRIMER'
      AND contract_primer.verification_status = 'VERIFIED'
      AND contract_primer.parent_sekunder_id = c.sekunder_id
      AND (
          inv.ticket_id IS NULL
          OR (
              dt.id IS NOT NULL
              AND dt.id = inv.ticket_id
              AND dt.contract_id = c.id
              AND dt.primer_id = c.primer_id
          )
      )
      AND (
          sl.allocation_id IS NULL
          OR (
              da.id IS NOT NULL
              AND dt.id IS NOT NULL
              AND da.ticket_id = dt.id
              AND da.primer_id = dt.primer_id
              AND dt.contract_id = c.id
              AND dt.primer_id = c.primer_id
          )
      )
      AND (sl.recipient_type <> 'PRIMER_NET' OR sl.cooperative_id = c.primer_id)
    ORDER BY FIELD(sl.disbursement_status, 'PENDING_TRANSFER', 'PENDING_BANK_DATA', 'TRANSFERRED', 'ALLOCATED'), sl.created_at DESC
");
$ledgersStmt->execute([':sekunder_id' => $sekunderCoopId]);
$ledgers = $ledgersStmt->fetchAll();

// Ringkasan KPI Keuangan Invoice & Split-Ledger
$unpaidInvCount = 0;
$unpaidInvTotal = 0.0;
$paidInvCount = 0;
$paidInvTotal = 0.0;

foreach ($invoices as $invStat) {
    $amt = (float) $invStat['gross_amount'];
    if ($invStat['payment_status'] === 'PAID_VERIFIED') {
        $paidInvCount++;
        $paidInvTotal += $amt;
    } else {
        $unpaidInvCount++;
        $unpaidInvTotal += $amt;
    }
}

$pendingDisburseCount = 0;
$pendingDisburseTotal = 0.0;
$transferredPrimerCount = 0;
$transferredPrimerTotal = 0.0;

foreach ($ledgers as $lgStat) {
    if ($lgStat['recipient_type'] === 'PRIMER_NET') {
        $netAmt = (float) $lgStat['net_amount'];
        if ($lgStat['disbursement_status'] === 'TRANSFERRED') {
            $transferredPrimerCount++;
            $transferredPrimerTotal += $netAmt;
        } else {
            $pendingDisburseCount++;
            $pendingDisburseTotal += $netAmt;
        }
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
  .fin-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 1rem;
    margin-bottom: 1.3rem;
  }

  .fin-kpi-card {
    background: var(--kp-surface);
    border: 1px solid var(--kp-border);
    border-radius: 14px;
    padding: 1.05rem 1.2rem;
    box-shadow: 0 3px 12px rgba(15, 29, 20, 0.035);
    position: relative;
    overflow: hidden;
  }

  .fin-kpi-card::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 3px;
    background: var(--kp-forest-800);
  }

  .fin-kpi-card.accent::after {
    background: var(--kp-lime);
  }

  .fin-kpi-label {
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--kp-text-muted);
    margin-bottom: 0.35rem;
  }

  .fin-kpi-val {
    font-size: 1.24rem;
    font-weight: 800;
    color: var(--kp-forest-900);
    line-height: 1.25;
  }

  .fin-kpi-sub {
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

  .fin-toolbar-right {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
  }

  .fin-search-input,
  .fin-status-select {
    height: 38px;
    padding: 0 0.85rem;
    border: 1px solid var(--kp-border-strong);
    border-radius: 10px;
    font-family: inherit;
    font-size: 0.83rem;
    background: var(--kp-subtle);
    color: var(--kp-text-main);
  }

  .fin-search-input {
    min-width: 245px;
  }

  .fin-search-input:focus,
  .fin-status-select:focus {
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

  .doc-code-pill {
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
    min-width: 205px;
  }

  .col-bank {
    min-width: 225px;
  }

  .bank-pill {
    font-size: 0.81rem;
    color: var(--kp-text-sub);
    line-height: 1.5;
  }

  .proof-link-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.2rem 0.6rem;
    border-radius: 8px;
    background: #eef5f0;
    border: 1px solid #c9ddcf;
    color: var(--kp-forest-800);
    font-size: 0.75rem;
    font-weight: 700;
    text-decoration: none;
    white-space: nowrap;
  }

  .proof-link-pill:hover {
    background: var(--kp-forest-800);
    color: #ffffff;
    border-color: var(--kp-forest-800);
  }

  /* Box Info Modal */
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
    .fin-toolbar-right,
    .fin-search-input,
    .fin-status-select {
      width: 100%;
    }
  }
</style>

<?php if ($flashSuccess !== ''): ?>
  <div class="alert alert-success"><?= e((string) $flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
  <div class="alert alert-danger"><?= e((string) $flashError) ?></div>
<?php endif; ?>

<div class="fin-kpi-grid">
  <div class="fin-kpi-card">
    <div class="fin-kpi-label">Tagihan Buyer Belum Lunas</div>
    <div class="fin-kpi-val"><?= formatRupiah($unpaidInvTotal) ?></div>
    <div class="fin-kpi-sub"><?= number_format($unpaidInvCount, 0, ',', '.') ?> invoice menunggu pelunasan</div>
  </div>
  <div class="fin-kpi-card accent">
    <div class="fin-kpi-label">Tagihan Terverifikasi Lunas</div>
    <div class="fin-kpi-val"><?= formatRupiah($paidInvTotal) ?></div>
    <div class="fin-kpi-sub"><?= number_format($paidInvCount, 0, ',', '.') ?> invoice masuk escrow Sekunder</div>
  </div>
  <div class="fin-kpi-card">
    <div class="fin-kpi-label">Hak Primer Belum Cair</div>
    <div class="fin-kpi-val"><?= formatRupiah($pendingDisburseTotal) ?></div>
    <div class="fin-kpi-sub"><?= number_format($pendingDisburseCount, 0, ',', '.') ?> jurnal PRIMER_NET aktif</div>
  </div>
  <div class="fin-kpi-card accent">
    <div class="fin-kpi-label">Total Dana Cair ke Primer</div>
    <div class="fin-kpi-val"><?= formatRupiah($transferredPrimerTotal) ?></div>
    <div class="fin-kpi-sub"><?= number_format($transferredPrimerCount, 0, ',', '.') ?> transfer berhasil dicatat</div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">1. Verifikasi Pembayaran Tagihan (Invoice) dari Buyer</h2>
      <p class="card-subtitle">Cek bukti transfer masuk, sahkan pelunasan DP maupun BAST akhir, dan buka kunci pencairan Primer</p>
    </div>
    <div class="fin-toolbar-right">
      <input type="text" id="invSearchInput" class="fin-search-input" placeholder="Cari No. Invoice, kontrak, tiket, atau Buyer...">
      <select id="invStatusFilter" class="fin-status-select">
        <option value="">Semua Status Bayar</option>
        <option value="UNPAID">UNPAID</option>
        <option value="PARTIAL">PARTIAL</option>
        <option value="OVERDUE">OVERDUE</option>
        <option value="PAID_VERIFIED">PAID_VERIFIED</option>
      </select>
      <span class="badge badge-neutral">Total: <?= count($invoices) ?> Invoice</span>
    </div>
  </div>
  <div class="table-wrap">
    <table id="invoicesTable">
      <thead>
        <tr>
          <th>Nomor Invoice &amp; Jenis</th>
          <th>Perusahaan Buyer</th>
          <th>Nominal Tagihan</th>
          <th>Jatuh Tempo</th>
          <th>Bukti Bayar</th>
          <th>Status</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($invoices)): ?>
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada invoice yang diterbitkan.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($invoices as $inv): ?>
            <?php
              $invSearch = strtolower(
                  ($inv['invoice_number'] ?? '') . ' ' .
                  ($inv['invoice_type'] ?? '') . ' ' .
                  ($inv['buyer_name'] ?? '') . ' ' .
                  ($inv['contract_number'] ?? '') . ' ' .
                  ($inv['ticket_code'] ?? '')
              );
              $invPayload = json_encode([
                  'id'             => (int) $inv['id'],
                  'invoice_number' => (string) ($inv['invoice_number'] ?? ''),
                  'invoice_type'   => (string) ($inv['invoice_type'] ?? ''),
                  'buyer_name'     => (string) ($inv['buyer_name'] ?? ''),
                  'amount'         => formatRupiah($inv['gross_amount']),
              ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            ?>
            <tr data-search="<?= e($invSearch) ?>" data-status="<?= e((string) ($inv['payment_status'] ?? '')) ?>">
              <td class="col-nowrap">
                <span class="doc-code-pill"><?= e((string) ($inv['invoice_number'] ?? '-')) ?></span><br>
                <span class="badge badge-neutral"><?= e((string) ($inv['invoice_type'] ?? '-')) ?></span>
              </td>
              <td class="col-entity">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($inv['buyer_name'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-muted);">
                  Kontrak: <strong><?= e((string) ($inv['contract_number'] ?? '-')) ?></strong>
                  <?= !empty($inv['ticket_code']) ? ' &bull; Tiket: ' . e((string) $inv['ticket_code']) : '' ?>
                </small>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-900); font-size: 0.9rem;"><?= formatRupiah($inv['gross_amount']) ?></strong>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-text-sub);"><?= e((string) ($inv['due_date'] ?? '-')) ?></strong>
              </td>
              <td class="col-nowrap">
                <?php if (!empty($inv['payment_proof'])): ?>
                  <a href="<?= e(BASE_URL . '/' . ltrim((string) $inv['payment_proof'], '/')) ?>" target="_blank" rel="noopener" class="proof-link-pill">
                    Lihat Bukti Transfer
                  </a>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted); font-size: 0.8rem;">Belum diunggah</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <?php if ($inv['payment_status'] === 'PAID_VERIFIED'): ?>
                  <span class="badge badge-success">PAID_VERIFIED</span>
                <?php elseif ($inv['payment_status'] === 'PARTIAL'): ?>
                  <span class="badge badge-warning">PARTIAL</span>
                <?php else: ?>
                  <span class="badge badge-danger"><?= e((string) ($inv['payment_status'] ?? '-')) ?></span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <?php if ($inv['payment_status'] !== 'PAID_VERIFIED'): ?>
                  <button
                    type="button"
                    class="btn btn-primary btn-sm"
                    onclick='openVerifyInvModal(<?= $invPayload ?>)'>
                    Konfirmasi Lunas
                  </button>
                <?php else: ?>
                  <small style="color: var(--kp-text-muted);">Terverifikasi <?= e((string) ($inv['verified_at'] ?? '-')) ?></small>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="invNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada dokumen invoice yang sesuai dengan pencarian atau filter status Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="invPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="invPaginationInfo" class="kp-pagination-info"></div>
      <div id="invPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">2. Buku Besar Split-Ledger &amp; Pencairan Dana ke Koperasi Primer</h2>
      <p class="card-subtitle">Distribusi otomatis hak bersih Primer, fee operator Sekunder, dan dana cadangan risiko setelah BAST terbit</p>
    </div>
    <div class="fin-toolbar-right">
      <input type="text" id="ldgSearchInput" class="fin-search-input" placeholder="Cari kode ledger, Primer, No. Invoice, atau lot...">
      <select id="ldgStatusFilter" class="fin-status-select">
        <option value="">Semua Status Pencairan</option>
        <option value="PENDING_TRANSFER">PENDING_TRANSFER</option>
        <option value="WAIT_BUYER">TUNGGU BAYAR BUYER</option>
        <option value="PENDING_BANK_DATA">PENDING_BANK_DATA</option>
        <option value="TRANSFERRED">TRANSFERRED</option>
        <option value="ALLOCATED">ALOKASI INTERNAL SEKUNDER</option>
      </select>
      <span class="badge badge-neutral">Total: <?= count($ledgers) ?> Jurnal</span>
    </div>
  </div>
  <div class="table-wrap">
    <table id="ledgersTable">
      <thead>
        <tr>
          <th>Kode Ledger &amp; Pos</th>
          <th>Penerima Dana</th>
          <th>Rekening Tujuan</th>
          <th>Referensi Invoice &amp; Lot</th>
          <th>Nominal Bersih</th>
          <th>Status Pencairan</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($ledgers)): ?>
          <tr data-empty-row="true">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.75rem;">
              Belum ada pembukuan Split-Ledger (terbentuk otomatis setelah BUYER_FINAL_BAST diterbitkan).
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($ledgers as $lg): ?>
            <?php
              $isInvoicePaid = ($lg['invoice_payment_status'] === 'PAID_VERIFIED');
              $hasBankAccount = !empty($lg['bank_account_number']);
              $isSekunderInternal = in_array($lg['recipient_type'], ['SEKUNDER_FEE', 'KOPERASI_RESERVE'], true);

              $filterState = 'TRANSFERRED';
              if ($isSekunderInternal && $lg['disbursement_status'] === 'ALLOCATED') {
                  $filterState = 'ALLOCATED';
              } elseif ($lg['disbursement_status'] !== 'TRANSFERRED') {
                  if (!$isInvoicePaid) {
                      $filterState = 'WAIT_BUYER';
                  } elseif (!$hasBankAccount) {
                      $filterState = 'PENDING_BANK_DATA';
                  } else {
                      $filterState = 'PENDING_TRANSFER';
                  }
              }

              $ldgSearch = strtolower(
                  ($lg['ledger_code'] ?? '') . ' ' .
                  ($lg['recipient_type'] ?? '') . ' ' .
                  ($lg['primer_name'] ?? '') . ' ' .
                  ($lg['coop_code'] ?? '') . ' ' .
                  ($lg['invoice_number'] ?? '') . ' ' .
                  ($lg['allocation_lot_code'] ?? '') . ' ' .
                  ($lg['bank_account_number'] ?? '')
              );

              $bankSummary = trim(
                  ($lg['bank_name'] ?? '-') . ' - ' .
                  ($lg['bank_account_number'] ?? '-') .
                  ' (a.n. ' . ($lg['bank_account_holder'] ?? '-') . ')'
              );

              $disbursePayload = json_encode([
                  'id'          => (int) $lg['id'],
                  'ledger_code' => (string) ($lg['ledger_code'] ?? '-'),
                  'primer_name' => (string) ($lg['primer_name'] ?? '-'),
                  'bank_info'   => $bankSummary,
                  'amount'      => formatRupiah($lg['net_amount']),
              ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            ?>
            <tr data-search="<?= e($ldgSearch) ?>" data-status="<?= e($filterState) ?>">
              <td class="col-nowrap">
                <span class="doc-code-pill"><?= e((string) ($lg['ledger_code'] ?? '-')) ?></span><br>
                <span class="badge <?= $lg['recipient_type'] === 'PRIMER_NET' ? 'badge-info' : 'badge-neutral' ?>">
                  <?= e((string) ($lg['recipient_type'] ?? '-')) ?>
                </span>
              </td>
              <td class="col-entity">
                <strong style="color: var(--kp-forest-900);"><?= e((string) ($lg['primer_name'] ?? '-')) ?></strong><br>
                <small style="color: var(--kp-text-muted);"><?= e((string) ($lg['coop_code'] ?? '-')) ?></small>
              </td>
              <td class="col-bank bank-pill">
                <?php if ($hasBankAccount): ?>
                  <strong style="color: var(--kp-forest-900);"><?= e((string) ($lg['bank_name'] ?? '-')) ?></strong> &mdash;
                  <strong><?= e((string) $lg['bank_account_number']) ?></strong><br>
                  <small style="color: var(--kp-text-muted);">a.n. <?= e((string) ($lg['bank_account_holder'] ?? '-')) ?></small>
                <?php else: ?>
                  <span style="color: var(--warning-text); font-weight: 700;">Rekening belum diisi</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap bank-pill">
                Inv: <strong style="color: var(--kp-forest-900);"><?= e((string) ($lg['invoice_number'] ?? '-')) ?></strong>
                <small>(<?= e((string) ($lg['invoice_payment_status'] ?? '-')) ?>)</small><br>
                Lot: <strong><?= e((string) ($lg['allocation_lot_code'] ?? '-')) ?></strong>
              </td>
              <td class="col-nowrap">
                <strong style="color: var(--kp-forest-800); font-size: 0.9rem;"><?= formatRupiah($lg['net_amount']) ?></strong>
              </td>
              <td class="col-nowrap">
                <?php if ($isSekunderInternal && $lg['disbursement_status'] === 'ALLOCATED'): ?>
                  <span class="badge badge-success">ALOKASI INTERNAL SEKUNDER</span>
                <?php elseif ($lg['disbursement_status'] === 'TRANSFERRED'): ?>
                  <span class="badge badge-success">TRANSFERRED</span><br>
                  <small style="color: var(--kp-text-muted);">Ref: <?= e((string) ($lg['transfer_ref'] ?? '-')) ?></small>
                <?php elseif (!$isInvoicePaid): ?>
                  <span class="badge badge-warning">TUNGGU BAYAR BUYER</span>
                <?php elseif (!$hasBankAccount): ?>
                  <span class="badge badge-warning">PENDING_BANK_DATA</span>
                <?php else: ?>
                  <span class="badge badge-info">PENDING_TRANSFER</span>
                <?php endif; ?>
              </td>
              <td class="col-nowrap">
                <?php if ($lg['recipient_type'] === 'PRIMER_NET' && $lg['disbursement_status'] !== 'TRANSFERRED'): ?>
                  <?php if (!$isInvoicePaid): ?>
                    <small style="color: var(--kp-text-muted);">Lunasi Invoice Buyer dahulu</small>
                  <?php elseif (!$hasBankAccount): ?>
                    <a href="<?= e(BASE_URL . '/sekunder/primers.php') ?>" class="btn btn-secondary btn-sm">Isi Rekening</a>
                  <?php else: ?>
                    <button
                      type="button"
                      class="btn btn-primary btn-sm"
                      onclick='openDisburseModal(<?= $disbursePayload ?>)'>
                      Catat Transfer Cair
                    </button>
                  <?php endif; ?>
                <?php else: ?>
                  <span style="color: var(--kp-text-muted); font-size: 0.8rem;">&mdash;</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="ldgNoMatchRow" data-empty-row="true" style="display: none;">
            <td colspan="7" style="text-align: center; color: var(--kp-text-muted); padding: 1.5rem;">
              Tidak ada entri Split-Ledger yang sesuai dengan pencarian atau filter status Anda.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="ldgPaginationBar" class="kp-pagination-bar" style="display: none;">
      <div id="ldgPaginationInfo" class="kp-pagination-info"></div>
      <div id="ldgPaginationControls" class="kp-pagination-controls"></div>
    </div>
  </div>
</div>

<!-- Modal Konfirmasi Invoice Buyer Lunas -->
<div id="modalVerifyInv" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="verifyInvTitle">Konfirmasi Pelunasan Invoice</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeVerifyInvModal()">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="verify_invoice_paid">
      <input type="hidden" name="invoice_id" id="ver_inv_id">

      <div class="modal-summary-box" id="verifyInvSummary"></div>

      <div class="form-group">
        <label class="form-label">Nomor Mutasi / Catatan Verifikasi Bank (Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Dana masuk ke rekening escrow Kopsera Garut sesuai mutasi BJB"></textarea>
      </div>
      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeVerifyInvModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Sahkan Lunas</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Catat Pencairan ke Rekening Primer -->
<div id="modalDisburse" class="modal-backdrop">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="card-title" id="disburseTitle">Catat Transfer Pencairan ke Primer</h3>
      <button type="button" class="btn btn-secondary btn-sm" onclick="closeDisburseModal()">Tutup</button>
    </div>
    <form method="POST" action="">
      <?= csrfField() ?>
      <input type="hidden" name="form_action" value="disburse_primer_ledger">
      <input type="hidden" name="ledger_id" id="disb_ledger_id">

      <div class="modal-summary-box" id="disburseSummary"></div>

      <div class="form-group">
        <label class="form-label">Nomor Referensi / Bukti Transfer Bank</label>
        <input type="text" name="transfer_reference" class="form-control" required placeholder="Contoh: TRF-BJB-20261205-001">
      </div>

      <div class="form-group">
        <label class="form-label">Catatan Pencairan (Wajib Audit Log)</label>
        <textarea name="audit_reason" class="form-control" rows="2" required placeholder="Contoh: Pencairan bersih hasil panen ke rekening resmi Koperasi Primer"></textarea>
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn btn-secondary" onclick="closeDisburseModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Bukti Cair</button>
      </div>
    </form>
  </div>
</div>

<script>
  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function openVerifyInvModal(data) {
    document.getElementById('verifyInvTitle').textContent = 'Konfirmasi Lunas: ' + (data.invoice_number || '');
    document.getElementById('ver_inv_id').value = data.id || '';

    const sumBox = document.getElementById('verifyInvSummary');
    if (sumBox) {
      sumBox.style.display = 'block';
      sumBox.innerHTML =
        'Perusahaan Buyer: <strong>' + escapeHtml(data.buyer_name) + '</strong><br>' +
        'Jenis Tagihan: <strong>' + escapeHtml(data.invoice_type) + '</strong><br>' +
        'Nominal Diterima Escrow: <strong>' + escapeHtml(data.amount) + '</strong>';
    }

    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalVerifyInv');
    } else {
      document.getElementById('modalVerifyInv').classList.add('open');
    }
  }

  function closeVerifyInvModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalVerifyInv');
    } else {
      document.getElementById('modalVerifyInv').classList.remove('open');
    }
  }

  function openDisburseModal(data) {
    document.getElementById('disburseTitle').textContent = 'Transfer ' + (data.amount || '') + ' ke ' + (data.primer_name || '');
    document.getElementById('disb_ledger_id').value = data.id || '';

    const sumBox = document.getElementById('disburseSummary');
    if (sumBox) {
      sumBox.innerHTML =
        'Kode Jurnal: <strong>' + escapeHtml(data.ledger_code || '-') + '</strong><br>' +
        'Penerima Dana: <strong>' + escapeHtml(data.primer_name || '-') + '</strong><br>' +
        'Rekening Tujuan: <strong>' + escapeHtml(data.bank_info || '-') + '</strong><br>' +
        'Nominal Transfer Bersih: <strong>' + escapeHtml(data.amount || '-') + '</strong>';
    }

    if (typeof Kopsera !== 'undefined' && Kopsera.openModal) {
      Kopsera.openModal('modalDisburse');
    } else {
      document.getElementById('modalDisburse').classList.add('open');
    }
  }

  function closeDisburseModal() {
    if (typeof Kopsera !== 'undefined' && Kopsera.closeModal) {
      Kopsera.closeModal('modalDisburse');
    } else {
      document.getElementById('modalDisburse').classList.remove('open');
    }
  }

  function initFinanceTable(config) {
    const table = document.getElementById(config.tableId);
    if (!table) return;

    const allRows = Array.from(table.querySelectorAll('tbody tr:not([data-empty-row="true"])'));
    const noMatchRow = document.getElementById(config.noMatchRowId);
    const searchInput = document.getElementById(config.searchInputId);
    const statusFilter = document.getElementById(config.statusFilterId);
    const bar = document.getElementById(config.barId);
    const info = document.getElementById(config.infoId);
    const controls = document.getElementById(config.controlsId);

    if (allRows.length === 0) return;

    const PER_PAGE = config.perPage || 5;
    let currentPage = 1;
    let filteredRows = allRows.slice();

    function applyFilters() {
      const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const st = statusFilter ? statusFilter.value : '';

      filteredRows = allRows.filter(function (row) {
        const matchText = q === '' || (row.getAttribute('data-search') || '').includes(q);
        const matchStatus = st === '' || (row.getAttribute('data-status') || '') === st;
        return matchText && matchStatus;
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
    if (statusFilter) statusFilter.addEventListener('change', applyFilters);

    renderPage(1);
  }

  document.addEventListener('DOMContentLoaded', function () {
    initFinanceTable({
      tableId: 'invoicesTable',
      noMatchRowId: 'invNoMatchRow',
      searchInputId: 'invSearchInput',
      statusFilterId: 'invStatusFilter',
      barId: 'invPaginationBar',
      infoId: 'invPaginationInfo',
      controlsId: 'invPaginationControls',
      perPage: 5,
      entityLabel: 'dokumen invoice'
    });

    initFinanceTable({
      tableId: 'ledgersTable',
      noMatchRowId: 'ldgNoMatchRow',
      searchInputId: 'ldgSearchInput',
      statusFilterId: 'ldgStatusFilter',
      barId: 'ldgPaginationBar',
      infoId: 'ldgPaginationInfo',
      controlsId: 'ldgPaginationControls',
      perPage: 5,
      entityLabel: 'entri ledger'
    });
  });
</script>
<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>