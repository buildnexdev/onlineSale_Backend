<?php

function whatsapp_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/../config/whatsapp.php';
    }
    return $cfg;
}

function whatsapp_number(string $phone): string
{
    $cfg = whatsapp_config();
    $n = preg_replace('/\D+/', '', $phone);
    if ($n === '') {
        return '';
    }
    if (str_starts_with($n, '00')) {
        $n = substr($n, 2);
    }
    if (strlen($n) === 11 && str_starts_with($n, '0')) {
        $n = substr($n, 1);
    }
    $cc = preg_replace('/\D+/', '', (string) ($cfg['country_code'] ?? '91')) ?: '91';
    if (strlen($n) === 10) {
        $n = $cc . $n;
    }
    return $n;
}

function format_order_bill(array $order, array $items): string
{
    $cfg = whatsapp_config();
    $store = $cfg['store_name'] ?? 'Buildnex';
    $lines = [];
    $lines[] = '*' . $store . ' — Order bill*';
    $lines[] = 'Order: ' . ($order['order_no'] ?? '');
    $when = $order['created_at'] ?? date('Y-m-d H:i:s');
    $lines[] = 'Date: ' . date('d M Y, h:i A', strtotime($when) ?: time());
    $lines[] = '';
    $lines[] = '*Items*';
    foreach ($items as $item) {
        $meta = trim(($item['size'] ?? '') . (($item['size'] ?? '') && ($item['color'] ?? '') ? ' / ' : '') . ($item['color'] ?? ''));
        $name = $item['product_name'] ?? 'Item';
        $qty = (int) ($item['qty'] ?? 1);
        $total = number_format((float) ($item['line_total'] ?? 0), 0);
        $lines[] = '• ' . $name . ($meta ? ' (' . $meta . ')' : '') . ' x' . $qty . ' — ₹' . $total;
    }
    $lines[] = '';
    $lines[] = 'Subtotal: ₹' . number_format((float) ($order['subtotal'] ?? 0), 0);
    if ((float) ($order['discount_amount'] ?? 0) > 0) {
        $code = $order['coupon_code'] ? ' (' . $order['coupon_code'] . ')' : '';
        $lines[] = 'Discount' . $code . ': −₹' . number_format((float) $order['discount_amount'], 0);
    }
    $ship = (float) ($order['shipping_fee'] ?? 0);
    $lines[] = 'Shipping: ' . ($ship <= 0 ? 'Free' : '₹' . number_format($ship, 0));
    if ((float) ($order['wallet_used'] ?? 0) > 0) {
        $lines[] = 'Wallet: −₹' . number_format((float) $order['wallet_used'], 0);
    }
    $lines[] = '*Total: ₹' . number_format((float) ($order['total'] ?? 0), 0) . '*';
    $lines[] = '';
    $pay = strtoupper((string) ($order['payment_method'] ?? 'cod'));
    $payStatus = $order['payment_status'] ?? 'pending';
    $lines[] = 'Payment: ' . $pay . ' (' . $payStatus . ')';
    $lines[] = 'Status: ' . ($order['order_status'] ?? 'placed');
    $lines[] = '';
    $lines[] = '*Deliver to*';
    $lines[] = $order['customer_name'] ?? '';
    $lines[] = $order['customer_phone'] ?? '';
    $addr = trim(($order['address'] ?? '') . ', ' . ($order['city'] ?? '') . ' ' . ($order['pincode'] ?? ''));
    $lines[] = $addr;
    $lines[] = '';
    $lines[] = 'Thank you for shopping with ' . $store . '.';
    return implode("\n", array_filter($lines, static fn($l) => $l !== null));
}

function whatsapp_url(string $phone, string $text): string
{
    $n = whatsapp_number($phone);
    $q = rawurlencode($text);
    if ($n !== '') {
        return 'https://wa.me/' . $n . '?text=' . $q;
    }
    return 'https://wa.me/?text=' . $q;
}

function whatsapp_share_url(string $text): string
{
    return 'https://wa.me/?text=' . rawurlencode($text);
}

function attach_whatsapp_bill(array $order, array $items, bool $send = false): array
{
    $bill = format_order_bill($order, $items);
    $phone = (string) ($order['customer_phone'] ?? '');
    $order['bill_text'] = $bill;
    $order['whatsapp_url'] = whatsapp_share_url($bill);
    $order['whatsapp_customer_url'] = whatsapp_url($phone, $bill);
    $order['whatsapp_sent'] = false;
    $order['whatsapp_error'] = null;

    if ($send) {
        $result = send_whatsapp_bill($phone, $bill);
        $order['whatsapp_sent'] = $result['sent'];
        $order['whatsapp_error'] = $result['error'];
    }
    return $order;
}

function send_whatsapp_bill(string $phone, string $text): array
{
    $cfg = whatsapp_config();
    if (empty($cfg['enabled'])) {
        return ['sent' => false, 'error' => 'WhatsApp is turned off'];
    }
    $to = whatsapp_number($phone);
    if ($to === '') {
        return ['sent' => false, 'error' => 'Customer phone is missing'];
    }

    if (!empty($cfg['ultramsg_instance']) && !empty($cfg['ultramsg_token'])) {
        return whatsapp_send_ultramsg($to, $text, $cfg);
    }
    if (!empty($cfg['cloud_token']) && !empty($cfg['cloud_phone_number_id'])) {
        return whatsapp_send_cloud($to, $text, $cfg);
    }

    return ['sent' => false, 'error' => null];
}

function whatsapp_http(string $url, array $payload, array $headers = []): array
{
    $ch = curl_init($url);
    $hdrs = array_merge(['Content-Type: application/json'], $headers);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => $hdrs,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = is_string($body) ? json_decode($body, true) : null;
    return ['code' => $code, 'error' => $err ?: null, 'json' => is_array($json) ? $json : null, 'raw' => $body];
}

function whatsapp_send_ultramsg(string $to, string $text, array $cfg): array
{
    $instance = trim($cfg['ultramsg_instance']);
    $url = 'https://api.ultramsg.com/' . rawurlencode($instance) . '/messages/chat';
    $res = whatsapp_http($url, [
        'token' => $cfg['ultramsg_token'],
        'to' => '+' . $to,
        'body' => $text,
    ]);
    if ($res['error']) {
        return ['sent' => false, 'error' => $res['error']];
    }
    $ok = $res['code'] >= 200 && $res['code'] < 300;
    if (!$ok) {
        $msg = $res['json']['error'] ?? $res['json']['message'] ?? ('HTTP ' . $res['code']);
        return ['sent' => false, 'error' => is_string($msg) ? $msg : 'WhatsApp send failed'];
    }
    return ['sent' => true, 'error' => null];
}

function whatsapp_send_cloud(string $to, string $text, array $cfg): array
{
    $url = 'https://graph.facebook.com/v21.0/' . rawurlencode($cfg['cloud_phone_number_id']) . '/messages';
    $res = whatsapp_http(
        $url,
        [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $text],
        ],
        ['Authorization: Bearer ' . $cfg['cloud_token']]
    );
    if ($res['error']) {
        return ['sent' => false, 'error' => $res['error']];
    }
    $ok = $res['code'] >= 200 && $res['code'] < 300;
    if (!$ok) {
        $msg = $res['json']['error']['message'] ?? ('HTTP ' . $res['code']);
        return ['sent' => false, 'error' => $msg];
    }
    return ['sent' => true, 'error' => null];
}
