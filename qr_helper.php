<?php
/**
 * helpers/qr_helper.php
 * Simple VietQR (EMVCo) payload builder for amount + account.
 * This implements only a minimal subset sufficient to create a static payload
 * that many Vietnamese banking/wallet apps accept (including amount field).
 *
 * Usage:
 *   require_once 'helpers/qr_helper.php';
 *   $payload = build_vietqr_payload(['merchant' => 'NGUYEN TAN DUNG', 'account' => '0383177942', 'amount' => 4500000, 'bank' => 'VPBank']);
 */

if (!function_exists('crc16_ccitt')) {
    function crc16_ccitt($data)
    {
        $crc = 0xFFFF;
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($j = 0; $j < 8; $j++) {
                if ($crc & 0x8000) {
                    $crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
                } else {
                    $crc = ($crc << 1) & 0xFFFF;
                }
            }
        }
        return strtoupper(dechex($crc));
    }
}

if (!function_exists('vietqr_pack')) {
    function vietqr_pack($id, $value)
    {
        $len = str_pad(strlen($value), 2, '0', STR_PAD_LEFT);
        return $id . $len . $value;
    }
}

if (!function_exists('build_vietqr_payload')) {
    function build_vietqr_payload(array $opts)
    {
        // Minimal EMV tags for VietQR static payload
        // Payload format assembled as string of 'ID' + len(2) + value
        // Reference: VietQR specifications (simplified for static account payload)

        $merchant = $opts['merchant'] ?? '';
        $account = $opts['account'] ?? '';
        $amount = isset($opts['amount']) ? number_format((float)$opts['amount'], 2, '.', '') : '';
        $bank = $opts['bank'] ?? '';
        $type = $opts['type'] ?? 'BANK';

        // Payload structure (simplified):
        // 00: Payload Format Indicator (01)
        // 01: Point of Initiation Method (12 = dynamic / 11 = static). We'll use 12 for dynamic.
        // 26: Merchant Account Information (subfields) — we'll put account in 00 subfield
        // 52: Merchant Category Code (0000)
        // 53: Transaction Currency (704 for VND)
        // 54: Transaction Amount (optional)
        // 58: Country Code (VN)
        // 59: Merchant Name
        // 60: Merchant City (we'll leave empty)
        // 62: Additional Data Field Template (e.g., bill number) - omitted
        // 63: CRC

        $payload = '';
        $payload .= vietqr_pack('00', '01');
        // 12 means dynamic QR that commonly supports amount; some apps accept with 11/12
        $payload .= vietqr_pack('01', '12');

        // Merchant Account Information (ID 26), subfield 00 = global unique identifier like 'A000000677010112' for VietQR
        // We'll include subfield 00 = 'A000000677010112' (VietQR), subfield 01 = account
        $mai = '';
        $mai .= vietqr_pack('00', 'A000000677010112');
        $mai .= vietqr_pack('01', $account);
        $payload .= vietqr_pack('26', $mai);

        $payload .= vietqr_pack('52', '0000');
        $payload .= vietqr_pack('53', '704');
        if ($amount !== '') {
            $payload .= vietqr_pack('54', $amount);
        }
        $payload .= vietqr_pack('58', 'VN');
        $payload .= vietqr_pack('59', $merchant);
        $payload .= vietqr_pack('60', '');

        // CRC placeholder
        $payloadForCrc = $payload . '63' . '04';
        $crc = crc16_ccitt($payloadForCrc);
        $crc = str_pad($crc, 4, '0', STR_PAD_LEFT);
        $payload .= vietqr_pack('63', $crc);

        return $payload;
    }
}
