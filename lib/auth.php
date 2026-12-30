<?php

function token_from_header(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        foreach ($headers as $key => $value) {
            if (strtolower($key) === 'authorization') {
                $header = $value;
            }
            if (strtolower($key) === 'x-auth-token' && !$header) {
                $header = 'Bearer ' . $value;
            }
        }
    }
    if (preg_match('/Bearer\s+(\S+)/i', $header, $m)) {
        return $m[1];
    }
    $token = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? input('token');
    return $token ? (string) $token : null;
}

function current_user(?string $requiredRole = null): array
{
    $token = token_from_header();
    if (!$token) {
        json_error('Please sign in', 401);
    }

    $row = db_query(
        'SELECT u.*, t.expires_at
         FROM tokens t
         JOIN users u ON u.id = t.user_id
         WHERE t.token = ? AND u.is_active = 1
         LIMIT 1',
        [$token]
    )->fetch();

    if (!$row || strtotime($row['expires_at']) < time()) {
        json_error('Session expired. Sign in again.', 401);
    }

    if ($requiredRole && $row['role'] !== $requiredRole) {
        json_error('Not allowed', 403);
    }

    unset($row['password']);
    return $row;
}

function optional_user(): ?array
{
    $token = token_from_header();
    if (!$token) {
        return null;
    }
    $row = db_query(
        'SELECT u.*, t.expires_at FROM tokens t JOIN users u ON u.id = t.user_id WHERE t.token = ? AND u.is_active = 1 LIMIT 1',
        [$token]
    )->fetch();
    if (!$row || strtotime($row['expires_at']) < time()) {
        return null;
    }
    unset($row['password']);
    return $row;
}

function issue_token(int $userId): string
{
    $token = bin2hex(random_bytes(32));
    db_query(
        'INSERT INTO tokens (user_id, token, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 14 DAY))',
        [$userId, $token]
    );
    return $token;
}

function public_user(array $user): array
{
    $out = [
        'id' => (int) $user['id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'phone' => $user['phone'],
        'role' => $user['role'],
        'address' => $user['address'] ?? null,
        'city' => $user['city'] ?? null,
        'state' => $user['state'] ?? null,
        'pincode' => $user['pincode'] ?? null,
        'dob' => $user['dob'] ?? null,
        'referral_code' => $user['referral_code'] ?? null,
        'coins' => (int) ($user['coins'] ?? 0),
        'wallet_balance' => money($user['wallet_balance'] ?? 0),
        'notify_email' => (int) ($user['notify_email'] ?? 1) === 1,
        'notify_offers' => (int) ($user['notify_offers'] ?? 1) === 1,
        'notify_whatsapp' => (int) ($user['notify_whatsapp'] ?? 1) === 1,
    ];
    if (($user['role'] ?? '') === 'customer') {
        $out['birthday'] = birthday_status($user);
        $out['is_first_order'] = customer_order_count((int) $user['id']) === 0;
        $out['new_user_coupon'] = $out['is_first_order'] ? shop_config()['new_user_code'] : null;
    }
    return $out;
}
