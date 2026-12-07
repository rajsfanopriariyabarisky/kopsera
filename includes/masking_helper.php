<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('403 Forbidden - Direct access is not allowed.');
}

require_once dirname(__DIR__) . '/config/constants.php';

/**
 * Menyaring dan menyamarkan kolom sensitif sesuai role pengguna yang meminta data.
 *
 * @param array  $record           Baris hasil query SQL yang memuat data Buyer / Primer.
 * @param string $viewerRole       Role user saat ini (SEKUNDER_ADMIN / PRIMER_ADMIN / BUYER_PIC).
 * @param string $allocationStatus Status alokasi (opsional, untuk membuka alamat drop saat siap kirim).
 * @param string $deliveryMode     Mode pengiriman (SEKUNDER_WAREHOUSE / DIRECT_DROP_WHITELABEL).
 * @return array
 */
function maskSensitiveEntityData(
    array $record,
    string $viewerRole,
    string $allocationStatus = '',
    string $deliveryMode = ''
): array {
    // Koperasi Sekunder melihat 100% data tanpa penyamaran
    if ($viewerRole === ROLE_SEKUNDER) {
        return $record;
    }

    // Koperasi Primer: buta total terhadap identitas asli Buyer
    if ($viewerRole === ROLE_PRIMER) {
        $sensitiveBuyerKeys = [
            'company_name',
            'buyer_company_name',
            'npwp',
            'nib',
            'legal_doc_file',
            'pic_name',
            'pic_phone',
            'finance_pic_name',
            'finance_pic_phone',
        ];

        foreach ($sensitiveBuyerKeys as $key) {
            if (array_key_exists($key, $record)) {
                $record[$key] = '[TERLINDUNGI - VIA KOPSERA GARUT]';
            }
        }

        // Alamat bongkar hanya tampil saat pengiriman langsung (Direct Drop) sudah disetujui/jalan
        $allowDropAddress = (
            $deliveryMode === 'DIRECT_DROP_WHITELABEL'
            && in_array($allocationStatus, ['APPROVED_BY_SEKUNDER', 'DISPATCHED', 'DELIVERED'], true)
        );

        if (!$allowDropAddress) {
            if (array_key_exists('drop_address', $record)) {
                $record['drop_address'] = 'Tujuan Pengiriman: Gudang Konsolidasi Koperasi Sekunder Kab. Garut / Menunggu Surat Jalan Resmi';
            }
            if (array_key_exists('drop_coordinates', $record)) {
                $record['drop_coordinates'] = null;
            }
        }

        return $record;
    }

    // Buyer Korporat: buta terhadap identitas internal Koperasi Primer & petani anggotanya
    if ($viewerRole === ROLE_BUYER) {
        $sensitivePrimerKeys = [
            'primer_name',
            'coop_name',
            'coop_code',
            'bank_name',
            'bank_account_number',
            'bank_account_holder',
            'source_member_name',
            'contact_phones',
            'email',
        ];

        foreach ($sensitivePrimerKeys as $key) {
            if (array_key_exists($key, $record)) {
                $record[$key] = APP_FULL_NAME;
            }
        }
    }

    return $record;
}

/**
 * Menghasilkan label identitas Buyer yang aman ditampilkan di dashboard Koperasi Primer.
 */
function formatBuyerForPrimer(array $row): string
{
    $code   = $row['masked_code'] ?? $row['buyer_masked_code'] ?? 'BUYER-ANON';
    $sector = $row['business_sector'] ?? $row['buyer_sector'] ?? 'Korporat B2B';
    return $code . ' (' . $sector . ')';
}