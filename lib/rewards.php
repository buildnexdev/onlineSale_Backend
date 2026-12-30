<?php

function birthday_status(array $user): array
{
    $cfg = shop_config();
    $percent = (float) $cfg['birthday_percent'];
    $max = money($cfg['birthday_max']);
    $min = money($cfg['birthday_min_order']);
    $base = [
        'eligible' => false,
        'percent' => $percent,
        'max' => $max,
        'min_order' => $min,
        'reason' => '',
    ];
    if (empty($user['dob'])) {
        $base['reason'] = 'Add your date of birth in Profile to unlock a birthday offer';
        return $base;
    }
    $month = (int) date('n', strtotime($user['dob']));
    if ($month !== (int) date('n')) {
        $base['reason'] = 'Birthday offer is available only in your birth month, once per year';
        return $base;
    }
    $year = (int) date('Y');
    if ((int) ($user['birthday_offer_year'] ?? 0) === $year) {
        $base['reason'] = 'You have already used the birthday offer this year';
        return $base;
    }
    $base['eligible'] = true;
    $base['reason'] = 'Happy birthday month — ' . rtrim(rtrim(number_format($percent, 2), '0'), '.') . '% off, once this year';
    return $base;
}

function calc_birthday_off(array $user, float $subtotal): array
{
    $status = birthday_status($user);
    if (!$status['eligible']) {
        throw new RuntimeException($status['reason'] ?: 'Birthday offer is not available');
    }
    if ($subtotal < $status['min_order']) {
        throw new RuntimeException('Add items worth ₹' . number_format($status['min_order'], 0) . ' to use the birthday offer');
    }
    $off = money($subtotal * ($status['percent'] / 100));
    $off = min($off, $status['max'], $subtotal);
    return ['amount' => $off, 'label' => 'BIRTHDAY'];
}

function customer_order_count(int $userId): int
{
    return (int) db_query(
        "SELECT COUNT(*) FROM orders WHERE customer_id = ? AND order_status <> 'cancelled'",
        [$userId]
    )->fetchColumn();
}

function wallet_credit(int $userId, float $amount, string $source, string $note, ?string $refId = null): float
{
    $amount = money($amount);
    if ($amount <= 0) {
        return money(db_query('SELECT wallet_balance FROM users WHERE id = ?', [$userId])->fetchColumn());
    }
    db_query('UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?', [$amount, $userId]);
    $bal = money(db_query('SELECT wallet_balance FROM users WHERE id = ?', [$userId])->fetchColumn());
    db_query(
        'INSERT INTO wallet_ledger (user_id, direction, source, amount, balance_after, ref_id, note) VALUES (?,?,?,?,?,?,?)',
        [$userId, 'credit', $source, $amount, $bal, $refId, $note]
    );
    return $bal;
}

function wallet_debit(int $userId, float $amount, string $source, string $note, ?string $refId = null): float
{
    $amount = money($amount);
    $bal = money(db_query('SELECT wallet_balance FROM users WHERE id = ? FOR UPDATE', [$userId])->fetchColumn());
    if ($amount <= 0) {
        return $bal;
    }
    if ($amount > $bal) {
        throw new RuntimeException('Wallet balance is not enough');
    }
    $next = money($bal - $amount);
    db_query('UPDATE users SET wallet_balance = ? WHERE id = ?', [$next, $userId]);
    db_query(
        'INSERT INTO wallet_ledger (user_id, direction, source, amount, balance_after, ref_id, note) VALUES (?,?,?,?,?,?,?)',
        [$userId, 'debit', $source, $amount, $next, $refId, $note]
    );
    return $next;
}

function add_coins(int $userId, int $coins, string $source, string $note, ?string $refId = null): array
{
    if ($coins === 0) {
        $row = db_query('SELECT coins, wallet_balance FROM users WHERE id = ?', [$userId])->fetch();
        return ['coins' => (int) $row['coins'], 'converted' => 0, 'wallet' => money($row['wallet_balance'])];
    }
    db_query('UPDATE users SET coins = coins + ? WHERE id = ?', [$coins, $userId]);
    $after = (int) db_query('SELECT coins FROM users WHERE id = ?', [$userId])->fetchColumn();
    db_query(
        'INSERT INTO coin_ledger (user_id, coins, source, coins_after, ref_id, note) VALUES (?,?,?,?,?,?)',
        [$userId, $coins, $source, $after, $refId, $note]
    );
    return convert_coins_if_ready($userId);
}

function convert_coins_if_ready(int $userId): array
{
    $cfg = shop_config();
    $batch = (int) $cfg['coin_batch'];
    $value = money($cfg['coin_batch_value']);
    $coins = (int) db_query('SELECT coins FROM users WHERE id = ? FOR UPDATE', [$userId])->fetchColumn();
    $converted = 0;
    $walletAdd = 0.0;
    while ($coins >= $batch) {
        $coins -= $batch;
        $converted += $batch;
        $walletAdd += $value;
        db_query('UPDATE users SET coins = ? WHERE id = ?', [$coins, $userId]);
        db_query(
            'INSERT INTO coin_ledger (user_id, coins, source, coins_after, ref_id, note) VALUES (?,?,?,?,?,?)',
            [$userId, -$batch, 'convert', $coins, null, $batch . ' coins converted to wallet ₹' . number_format($value, 0)]
        );
    }
    if ($walletAdd > 0) {
        wallet_credit($userId, $walletAdd, 'coins_convert', $converted . ' coins converted to wallet', null);
    }
    $row = db_query('SELECT coins, wallet_balance FROM users WHERE id = ?', [$userId])->fetch();
    return [
        'coins' => (int) $row['coins'],
        'converted' => $converted,
        'wallet' => money($row['wallet_balance']),
        'wallet_added' => money($walletAdd),
    ];
}

function coins_for_order(float $amount): int
{
    $cfg = shop_config();
    $per = (int) $cfg['coins_per_100'];
    $blocks = (int) floor($amount / 100);
    return $blocks * $per;
}

function credit_referrer_on_first_order(array $user, string $orderNo): void
{
    $refId = (int) ($user['referred_by'] ?? 0);
    if ($refId < 1) {
        return;
    }
    if (customer_order_count((int) $user['id']) !== 1) {
        return;
    }
    $already = db_query(
        'SELECT id FROM wallet_ledger WHERE user_id = ? AND source = ? AND ref_id = ?',
        [$refId, 'referral', 'user:' . $user['id']]
    )->fetch();
    if ($already) {
        return;
    }
    $amount = money(shop_config()['referral_reward']);
    wallet_credit(
        $refId,
        $amount,
        'referral',
        'Referral reward for ' . ($user['name'] ?? 'a friend') . ' first order ' . $orderNo,
        'user:' . $user['id']
    );
}
