<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth_guard.php';

$isAjax = (
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
);

function respondReassign(bool $ok, string $message, bool $isAjax = false): never
{
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($ok ? 200 : 422);
        echo json_encode(['success' => $ok, 'message' => $message]);
        exit;
    }
    $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $message;
    $param = $ok ? 'msg=' . urlencode($message) : 'err=' . urlencode($message);
    header('Location: ' . BASE_URL . '/sekunder/ticket_allocation.php?' . $param);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondReassign(false, 'Metode permintaan tidak valid.', $isAjax);
}

$db = getDB();
requireAuth([ROLE_SEKUNDER]);
requireValidCsrf();

$allocationId = (int) ($_POST['allocation_id'] ?? 0);
$backupPrimerId = (int) ($_POST['backup_primer_id'] ?? 0);
$reassignQty = round((float) ($_POST['reassign_qty'] ?? 0), 2);
$penalizeDefault = (($_POST['penalize_default'] ?? '1') === '1');
$reason = trim($_POST['reason'] ?? 'Pengalihan pasokan darurat oleh Koperasi Sekunder');

if ($allocationId <= 0) {
    respondReassign(false, 'ID alokasi asal wajib dipilih.', $isAjax);
}

try {
    $db->beginTransaction();

    $stmt = $db->prepare("
        SELECT
            ta.*,
            dt.id AS ticket_id,
            dt.primer_unit_price,
            dt.remaining_qty AS ticket_remaining_qty,
            c.product_id
        FROM ticket_allocations ta
        INNER JOIN demand_tickets dt ON ta.ticket_id = dt.id
        INNER JOIN contracts c ON dt.contract_id = c.id
        WHERE ta.id = :id
        FOR UPDATE
    ");
    $stmt->execute([':id' => $allocationId]);
    $orig = $stmt->fetch();

    if (!$orig) {
        throw new RuntimeException('Data alokasi asal tidak ditemukan.');
    }
    if (in_array($orig['status'], ['QC_PASSED', 'CANCELLED'], true)) {
        throw new RuntimeException('Alokasi dengan status ' . $orig['status'] . ' tidak dapat dialihkan.');
    }

    $origQty = (float) $orig['allocated_qty'];
    if ($reassignQty <= 0 || $reassignQty > $origQty) {
        $reassignQty = $origQty;
    }

    // 1. Tandai alokasi lama sebagai DEFAULTED_H2 (jika belum berstatus gagal)
    if (!in_array($orig['status'], ['DEFAULTED_H2', 'QC_PARTIAL_REJECT'], true)) {
        $db->prepare("
            UPDATE ticket_allocations
            SET status = 'DEFAULTED_H2',
                notes = CONCAT(COALESCE(notes, ''), ' | Dialihkan Sekunder: ', :rsn)
            WHERE id = :id
        ")->execute([
            ':rsn' => $reason,
            ':id'  => $allocationId,
        ]);

        if ($penalizeDefault) {
            $db->prepare("
                UPDATE cooperatives
                SET reliability_score = GREATEST(0, reliability_score - 15)
                WHERE id = :pid AND type = 'PRIMER'
            ")->execute([':pid' => (int) $orig['primer_id']]);
        }
    }

    // 2. Jika ditunjuk Koperasi Primer cadangan, buat alokasi baru berstatus APPROVED_BY_SEKUNDER
    if ($backupPrimerId > 0) {
        if ($backupPrimerId === (int) $orig['primer_id']) {
            throw new RuntimeException('Koperasi Primer cadangan tidak boleh sama dengan Primer yang gagal memenuhi jadwal.');
        }

        $chkBackup = $db->prepare("
            SELECT c.id, c.name
            FROM cooperatives c
            INNER JOIN primer_product_capabilities ppc ON ppc.primer_id = c.id AND ppc.is_active = 1
            WHERE c.id = :bpid AND c.type = 'PRIMER' AND ppc.product_id = :prod_id
            LIMIT 1
        ");
        $chkBackup->execute([
            ':bpid'    => $backupPrimerId,
            ':prod_id' => (int) $orig['product_id'],
        ]);
        $backupCoop = $chkBackup->fetch();

        if (!$backupCoop) {
            throw new RuntimeException('Koperasi Primer cadangan tidak aktif atau tidak memiliki kapabilitas pada komoditas ini.');
        }

        $newCode = 'ALC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $insNew = $db->prepare("
            INSERT INTO ticket_allocations (
                allocation_code, ticket_id, primer_id, allocated_qty, agreed_primer_unit_price,
                allocation_source, status, notes
            ) VALUES (
                :acode, :tid, :pid, :qty, :price,
                'SEKUNDER_DIRECT_ASSIGN', 'APPROVED_BY_SEKUNDER', :notes
            )
        ");
        $insNew->execute([
            ':acode' => $newCode,
            ':tid'   => (int) $orig['ticket_id'],
            ':pid'   => $backupPrimerId,
            ':qty'   => $reassignQty,
            ':price' => $orig['agreed_primer_unit_price'],
            ':notes' => 'Pengalihan pasokan dari ' . $orig['allocation_code'] . ' (' . $reason . ')',
        ]);

        // Jika masih ada sisa selisih yang belum tertampung Primer cadangan, kembalikan ke sisa kuota tiket
        $unassignedDiff = round($origQty - $reassignQty, 2);
        if ($unassignedDiff > 0) {
            $newTicketRem = round((float) $orig['ticket_remaining_qty'] + $unassignedDiff, 2);
            $db->prepare("
                UPDATE demand_tickets
                SET remaining_qty = :rem,
                    status = 'PARTIALLY_ALLOCATED'
                WHERE id = :tid
            ")->execute([
                ':rem' => $newTicketRem,
                ':tid' => (int) $orig['ticket_id'],
            ]);
        }

        $db->commit();
        respondReassign(
            true,
            'Pasokan sebesar ' . number_format($reassignQty, 2, ',', '.') . ' berhasil dialihkan ke ' . $backupCoop['name'] . ' (' . $newCode . ').',
            $isAjax
        );
    } else {
        // 3. Jika belum ada Primer cadangan langsung, buka kembali kuota di demand_tickets
        $newTicketRem = round((float) $orig['ticket_remaining_qty'] + $origQty, 2);
        $db->prepare("
            UPDATE demand_tickets
            SET remaining_qty = :rem,
                status = 'PARTIALLY_ALLOCATED'
            WHERE id = :tid
        ")->execute([
            ':rem' => $newTicketRem,
            ':tid' => (int) $orig['ticket_id'],
        ]);

        $db->commit();
        respondReassign(
            true,
            'Alokasi ' . $orig['allocation_code'] . ' ditandai gagal H-2 dan kuota ' . number_format($origQty, 2, ',', '.') . ' dibuka kembali di bursa tiket.',
            $isAjax
        );
    }
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    respondReassign(false, $e->getMessage(), $isAjax);
}