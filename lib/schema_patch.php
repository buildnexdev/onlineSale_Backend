<?php

function ensure_loyalty_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $db = db();

    $cols = [
        'users' => [
            'dob' => 'DATE DEFAULT NULL',
            'referral_code' => 'VARCHAR(16) DEFAULT NULL',
            'referred_by' => 'INT DEFAULT NULL',
            'coins' => 'INT NOT NULL DEFAULT 0',
            'wallet_balance' => 'DECIMAL(10,2) NOT NULL DEFAULT 0',
            'birthday_offer_year' => 'INT DEFAULT NULL',
            'notify_email' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'notify_offers' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'notify_whatsapp' => 'TINYINT(1) NOT NULL DEFAULT 1',
        ],
        'discounts' => [
            'first_order_only' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'per_user_limit' => 'INT DEFAULT NULL',
        ],
        'orders' => [
            'wallet_used' => 'DECIMAL(10,2) NOT NULL DEFAULT 0',
            'coins_earned' => 'INT NOT NULL DEFAULT 0',
            'birthday_offer' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'tracking_id' => 'VARCHAR(80) DEFAULT NULL',
            'tracking_note' => 'VARCHAR(255) DEFAULT NULL',
        ],
    ];

    foreach ($cols as $table => $fields) {
        foreach ($fields as $name => $ddl) {
            $exists = db_query(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $name]
            )->fetchColumn();
            if (!(int) $exists) {
                $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$ddl}");
            }
        }
    }

    $missing = db_query('SELECT id FROM users WHERE role = "customer" AND (referral_code IS NULL OR referral_code = "")')->fetchAll();
    foreach ($missing as $row) {
        db_query('UPDATE users SET referral_code = ? WHERE id = ?', [make_referral_code(), $row['id']]);
    }
    db_query("UPDATE users SET referral_code = NULL WHERE referral_code = ''");

    $idx = db_query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'uniq_referral_code'"
    )->fetchColumn();
    if (!(int) $idx) {
        $db->exec('ALTER TABLE users ADD UNIQUE KEY uniq_referral_code (referral_code)');
    }

    $db->exec(
        'CREATE TABLE IF NOT EXISTS otp_codes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(150) NOT NULL,
            purpose VARCHAR(40) NOT NULL,
            code_hash VARCHAR(255) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME DEFAULT NULL,
            attempts INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_otp_email (email, purpose)
        ) ENGINE=InnoDB'
    );
    $db->exec(
        'CREATE TABLE IF NOT EXISTS captchas (
            id VARCHAR(40) PRIMARY KEY,
            answer_hash VARCHAR(255) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB'
    );
    $db->exec(
        "CREATE TABLE IF NOT EXISTS wallet_ledger (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            direction ENUM('credit','debit') NOT NULL,
            source VARCHAR(40) NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            balance_after DECIMAL(10,2) NOT NULL,
            ref_id VARCHAR(80) DEFAULT NULL,
            note VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_wallet_user (user_id),
            CONSTRAINT fk_wallet_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );
    $db->exec(
        'CREATE TABLE IF NOT EXISTS coin_ledger (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            coins INT NOT NULL,
            source VARCHAR(40) NOT NULL,
            coins_after INT NOT NULL,
            ref_id VARCHAR(80) DEFAULT NULL,
            note VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_coin_user (user_id),
            CONSTRAINT fk_coin_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB'
    );
    $db->exec(
        "ALTER TABLE orders MODIFY payment_method ENUM('cod','upi','card','online') NOT NULL DEFAULT 'cod'"
    );
    $db->exec(
        "ALTER TABLE payments MODIFY method ENUM('cod','upi','card','online') NOT NULL"
    );
    $db->exec(
        'CREATE TABLE IF NOT EXISTS product_questions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            user_id INT NOT NULL,
            question TEXT NOT NULL,
            answer TEXT DEFAULT NULL,
            answered_by INT DEFAULT NULL,
            answered_at DATETIME DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_q_product (product_id),
            CONSTRAINT fk_q_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
            CONSTRAINT fk_q_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB'
    );
    $db->exec(
        'CREATE TABLE IF NOT EXISTS coupon_redemptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            discount_id INT NOT NULL,
            order_id INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_redeem_user (user_id, discount_id)
        ) ENGINE=InnoDB'
    );

    $newUser = db_query('SELECT id FROM discounts WHERE code = ?', ['NEWUSER'])->fetch();
    if (!$newUser) {
        db_query(
            'INSERT INTO discounts (code, title, discount_type, discount_value, min_order, max_discount, first_order_only, per_user_limit, usage_limit, used_count, start_date, end_date, is_active)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
            ['NEWUSER', 'New user — ₹100 off first order', 'amount', 100, 499, 100, 1, 1, 10000, 0, date('Y-m-d'), date('Y-m-d', strtotime('+5 years')), 1]
        );
    } else {
        db_query('UPDATE discounts SET first_order_only = 1, per_user_limit = 1, is_active = 1 WHERE code = ?', ['NEWUSER']);
    }

    db_query("UPDATE products SET brand = ? WHERE brand IN ('Buildnex','Velora') OR brand IS NULL OR brand = ''", ["Viji's Shop"]);
    db_query("UPDATE users SET name = ? WHERE email = 'admin@velora.com' AND name LIKE '%Admin'", ["Viji's Shop Admin"]);
}

function shop_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/../config/shop.php';
    }
    return $cfg;
}

function shop_name(): string
{
    return shop_config()['name'];
}

function enquiry_whatsapp_links(): array
{
    $nums = shop_config()['enquiry_whatsapp'] ?? [];
    $out = [];
    $labels = ['Contact 1', 'Contact 2'];
    $text = rawurlencode('Hi, I have a query for ' . shop_name());
    foreach (array_values($nums) as $i => $raw) {
        $n = preg_replace('/\D+/', '', (string) $raw);
        if ($n === '') {
            continue;
        }
        if (strlen($n) === 10) {
            $n = '91' . $n;
        }
        $out[] = [
            'id' => $i + 1,
            'label' => $labels[$i] ?? ('WhatsApp ' . ($i + 1)),
            'url' => 'https://wa.me/' . $n . '?text=' . $text,
        ];
    }
    return $out;
}

function shop_public_info(): void
{
    json_ok([
        'name' => shop_name(),
        'whatsapp' => enquiry_whatsapp_links(),
    ]);
}

function make_referral_code(): string
{
    do {
        $code = 'VJ' . strtoupper(bin2hex(random_bytes(3)));
    } while (db_query('SELECT id FROM users WHERE referral_code = ?', [$code])->fetch());
    return $code;
}
