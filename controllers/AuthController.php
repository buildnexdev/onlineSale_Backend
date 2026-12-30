<?php

function auth_login(): void
{
    $email = trim((string) input('email', ''));
    $password = (string) input('password', '');
    $role = input('role');

    if ($email === '' || $password === '') {
        json_error('Email and password are required');
    }

    $sql = 'SELECT * FROM users WHERE email = ? AND is_active = 1 LIMIT 1';
    $user = db_query($sql, [$email])->fetch();
    if (!$user || !password_verify($password, $user['password'])) {
        json_error('Invalid email or password', 401);
    }
    if ($role && $user['role'] !== $role) {
        json_error('Use the correct portal for this account', 403);
    }

    $token = issue_token((int) $user['id']);
    json_ok(['token' => $token, 'user' => public_user($user)]);
}

function auth_register(): void
{
    $name = trim((string) input('name', ''));
    $email = strtolower(trim((string) input('email', '')));
    $phone = trim((string) input('phone', ''));
    $password = (string) input('password', '');
    $dob = trim((string) input('dob', ''));
    $refCode = strtoupper(trim((string) input('referral_code', '')));

    if ($name === '' || $email === '' || $phone === '' || $password === '') {
        json_error('Name, email, phone and password are required');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error('Enter a valid email');
    }
    if (strlen($password) < 6) {
        json_error('Password must be at least 6 characters');
    }
    if ($dob !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
        json_error('Date of birth must be YYYY-MM-DD');
    }
    $exists = db_query('SELECT id FROM users WHERE email = ?', [$email])->fetch();
    if ($exists) {
        json_error('Email is already registered');
    }

    $referredBy = null;
    if ($refCode !== '') {
        $ref = db_query('SELECT id FROM users WHERE referral_code = ? AND role = "customer" AND is_active = 1', [$refCode])->fetch();
        if (!$ref) {
            json_error('Referral code is not valid');
        }
        $referredBy = (int) $ref['id'];
    }

    $code = make_referral_code();
    db_query(
        'INSERT INTO users (name, email, phone, password, role, dob, referral_code, referred_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$name, $email, $phone, password_hash($password, PASSWORD_BCRYPT), 'customer', $dob !== '' ? $dob : null, $code, $referredBy]
    );
    $id = (int) db()->lastInsertId();
    $user = db_query('SELECT * FROM users WHERE id = ?', [$id])->fetch();
    $token = issue_token($id);
    json_ok(['token' => $token, 'user' => public_user($user), 'new_user_coupon' => shop_config()['new_user_code']], 201);
}

function auth_captcha(): void
{
    db_query('DELETE FROM captchas WHERE expires_at < NOW()');
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $answer = '';
    for ($i = 0; $i < 5; $i++) {
        $answer .= $chars[random_int(0, strlen($chars) - 1)];
    }
    $id = bin2hex(random_bytes(16));
    db_query(
        'INSERT INTO captchas (id, answer_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))',
        [$id, password_hash(strtoupper($answer), PASSWORD_BCRYPT)]
    );
    json_ok([
        'captcha_id' => $id,
        'image' => captcha_svg($answer),
    ]);
}

function captcha_svg(string $text): string
{
    $w = 160;
    $h = 48;
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '">';
    $svg .= '<rect width="100%" height="100%" fill="#f5f5f6"/>';
    for ($i = 0; $i < 6; $i++) {
        $svg .= '<line x1="' . random_int(0, $w) . '" y1="' . random_int(0, $h) . '" x2="' . random_int(0, $w) . '" y2="' . random_int(0, $h) . '" stroke="#cfcfd4" stroke-width="1"/>';
    }
    $x = 12;
    foreach (str_split($text) as $ch) {
        $rot = random_int(-18, 18);
        $y = random_int(30, 38);
        $svg .= '<text x="' . $x . '" y="' . $y . '" font-size="22" font-family="Georgia, serif" fill="#282c3f" transform="rotate(' . $rot . ' ' . $x . ' ' . $y . ')">' . htmlspecialchars($ch) . '</text>';
        $x += 28;
    }
    $svg .= '</svg>';
    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

function consume_captcha(string $id, string $answer): void
{
    if ($id === '' || $answer === '') {
        json_error('Captcha is required');
    }
    $row = db_query('SELECT * FROM captchas WHERE id = ?', [$id])->fetch();
    db_query('DELETE FROM captchas WHERE id = ?', [$id]);
    if (!$row || strtotime($row['expires_at']) < time()) {
        json_error('Captcha expired. Refresh and try again.');
    }
    if (!password_verify(strtoupper(trim($answer)), $row['answer_hash'])) {
        json_error('Captcha is incorrect');
    }
}

function auth_forgot(): void
{
    $email = strtolower(trim((string) input('email', '')));
    consume_captcha((string) input('captcha_id', ''), (string) input('captcha', ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error('Enter a valid email');
    }
    $user = db_query('SELECT id FROM users WHERE email = ? AND role = "customer" AND is_active = 1', [$email])->fetch();
    $payload = ['sent' => true, 'message' => 'If this email is registered, an OTP has been sent.'];
    if (!$user) {
        json_ok($payload);
    }
    $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    db_query('UPDATE otp_codes SET used_at = NOW() WHERE email = ? AND purpose = ? AND used_at IS NULL', [$email, 'reset']);
    db_query(
        'INSERT INTO otp_codes (email, purpose, code_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))',
        [$email, 'reset', password_hash($otp, PASSWORD_BCRYPT)]
    );
    $mail = send_otp_mail($email, $otp, 'reset');
    $payload['mail_sent'] = $mail['sent'];
    if (!$mail['sent'] && $mail['debug']) {
        $payload['debug_otp'] = $otp;
        $payload['message'] = 'Mail is not configured on this computer. Use this OTP: ' . $otp;
    }
    json_ok($payload);
}

function auth_reset(): void
{
    $email = strtolower(trim((string) input('email', '')));
    $otp = trim((string) input('otp', ''));
    $password = (string) input('password', '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $otp === '' || strlen($password) < 6) {
        json_error('Email, 6-digit OTP and a new password (6+) are required');
    }
    $row = db_query(
        'SELECT * FROM otp_codes WHERE email = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1',
        [$email, 'reset']
    )->fetch();
    if (!$row || strtotime($row['expires_at']) < time()) {
        json_error('OTP expired. Request a new one.');
    }
    if ((int) $row['attempts'] >= 5) {
        json_error('Too many attempts. Request a new OTP.');
    }
    if (!password_verify($otp, $row['code_hash'])) {
        db_query('UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
        json_error('Incorrect OTP');
    }
    $user = db_query('SELECT * FROM users WHERE email = ? AND role = "customer"', [$email])->fetch();
    if (!$user) {
        json_error('Account not found');
    }
    db_query('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_BCRYPT), $user['id']]);
    db_query('UPDATE otp_codes SET used_at = NOW() WHERE id = ?', [$row['id']]);
    db_query('DELETE FROM tokens WHERE user_id = ?', [$user['id']]);
    json_ok(['reset' => true, 'message' => 'Password updated. Please login.']);
}

function profile_update(): void
{
    $user = shop_user();
    $name = trim((string) input('name', $user['name']));
    $phone = trim((string) input('phone', $user['phone'] ?? ''));
    $dob = trim((string) input('dob', $user['dob'] ?? ''));
    $address = trim((string) input('address', $user['address'] ?? ''));
    $city = trim((string) input('city', $user['city'] ?? ''));
    $state = trim((string) input('state', $user['state'] ?? ''));
    $pincode = trim((string) input('pincode', $user['pincode'] ?? ''));
    if ($name === '' || $phone === '') {
        json_error('Name and phone are required');
    }
    if ($dob !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
        json_error('Date of birth must be YYYY-MM-DD');
    }
    db_query(
        'UPDATE users SET name=?, phone=?, dob=?, address=?, city=?, state=?, pincode=? WHERE id=?',
        [$name, $phone, $dob !== '' ? $dob : null, $address ?: null, $city ?: null, $state ?: null, $pincode ?: null, $user['id']]
    );
    $fresh = db_query('SELECT * FROM users WHERE id = ?', [$user['id']])->fetch();
    json_ok(['user' => public_user($fresh)]);
}

function password_change(): void
{
    $user = shop_user();
    $current = (string) input('current_password', '');
    $next = (string) input('password', '');
    $row = db_query('SELECT password FROM users WHERE id = ?', [$user['id']])->fetch();
    if (!$row || !password_verify($current, $row['password'])) {
        json_error('Current password is incorrect');
    }
    if (strlen($next) < 6) {
        json_error('New password must be at least 6 characters');
    }
    db_query('UPDATE users SET password = ? WHERE id = ?', [password_hash($next, PASSWORD_BCRYPT), $user['id']]);
    json_ok(['changed' => true]);
}

function settings_update(): void
{
    $user = shop_user();
    $emailN = input('notify_email', $user['notify_email'] ?? 1) ? 1 : 0;
    $offers = input('notify_offers', $user['notify_offers'] ?? 1) ? 1 : 0;
    $wa = input('notify_whatsapp', $user['notify_whatsapp'] ?? 1) ? 1 : 0;
    db_query(
        'UPDATE users SET notify_email=?, notify_offers=?, notify_whatsapp=? WHERE id=?',
        [$emailN, $offers, $wa, $user['id']]
    );
    $fresh = db_query('SELECT * FROM users WHERE id = ?', [$user['id']])->fetch();
    json_ok(['user' => public_user($fresh)]);
}

function auth_me(): void
{
    json_ok(['user' => public_user(current_user())]);
}

function auth_logout(): void
{
    $token = token_from_header();
    if ($token) {
        db_query('DELETE FROM tokens WHERE token = ?', [$token]);
    }
    json_ok(['logged_out' => true]);
}
