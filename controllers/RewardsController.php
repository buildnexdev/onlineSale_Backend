<?php

function rewards_me(): void
{
    $user = shop_user();
    $fresh = db_query('SELECT * FROM users WHERE id = ?', [$user['id']])->fetch();
    $wallet = db_query(
        'SELECT * FROM wallet_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 30',
        [$user['id']]
    )->fetchAll();
    $coins = db_query(
        'SELECT * FROM coin_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 30',
        [$user['id']]
    )->fetchAll();
    json_ok([
        'user' => public_user($fresh),
        'wallet' => array_map(static function ($row) {
            $row['amount'] = money($row['amount']);
            $row['balance_after'] = money($row['balance_after']);
            return $row;
        }, $wallet),
        'coins' => $coins,
        'rules' => [
            'coins_per_100' => shop_config()['coins_per_100'],
            'coin_batch' => shop_config()['coin_batch'],
            'coin_batch_value' => money(shop_config()['coin_batch_value']),
            'referral_reward' => money(shop_config()['referral_reward']),
            'new_user_coupon' => shop_config()['new_user_code'],
        ],
    ]);
}

function refer_info(): void
{
    $user = shop_user();
    $fresh = db_query('SELECT * FROM users WHERE id = ?', [$user['id']])->fetch();
    if (empty($fresh['referral_code'])) {
        $code = make_referral_code();
        db_query('UPDATE users SET referral_code = ? WHERE id = ?', [$code, $user['id']]);
        $fresh['referral_code'] = $code;
    }
    $friends = db_query(
        'SELECT id, name, created_at FROM users WHERE referred_by = ? ORDER BY id DESC',
        [$user['id']]
    )->fetchAll();
    $earned = money(db_query(
        'SELECT COALESCE(SUM(amount),0) FROM wallet_ledger WHERE user_id = ? AND source = ? AND direction = ?',
        [$user['id'], 'referral', 'credit']
    )->fetchColumn());
    json_ok([
        'code' => $fresh['referral_code'],
        'reward' => money(shop_config()['referral_reward']),
        'earned' => $earned,
        'friends' => array_map(static function ($row) {
            return [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'joined' => $row['created_at'],
            ];
        }, $friends),
        'user' => public_user($fresh),
    ]);
}
