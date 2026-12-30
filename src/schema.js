import { pool, q } from './db.js';
import { makeReferralCode } from './auth.js';
import { config } from './config.js';

let done = false;

export async function ensureSchema() {
  if (done) return;
  done = true;
  const cols = {
    users: {
      dob: 'DATE DEFAULT NULL',
      referral_code: 'VARCHAR(16) DEFAULT NULL',
      referred_by: 'INT DEFAULT NULL',
      coins: 'INT NOT NULL DEFAULT 0',
      wallet_balance: 'DECIMAL(10,2) NOT NULL DEFAULT 0',
      birthday_offer_year: 'INT DEFAULT NULL',
      notify_email: 'TINYINT(1) NOT NULL DEFAULT 1',
      notify_offers: 'TINYINT(1) NOT NULL DEFAULT 1',
      notify_whatsapp: 'TINYINT(1) NOT NULL DEFAULT 1',
    },
    discounts: {
      first_order_only: 'TINYINT(1) NOT NULL DEFAULT 0',
      per_user_limit: 'INT DEFAULT NULL',
    },
    orders: {
      wallet_used: 'DECIMAL(10,2) NOT NULL DEFAULT 0',
      coins_earned: 'INT NOT NULL DEFAULT 0',
      birthday_offer: 'TINYINT(1) NOT NULL DEFAULT 0',
      tracking_id: 'VARCHAR(80) DEFAULT NULL',
      tracking_note: 'VARCHAR(255) DEFAULT NULL',
    },
  };

  for (const [table, fields] of Object.entries(cols)) {
    for (const [name, ddl] of Object.entries(fields)) {
      const rows = await q(
        'SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [table, name]
      );
      if (!Number(rows[0]?.n)) {
        await pool.query(`ALTER TABLE \`${table}\` ADD COLUMN \`${name}\` ${ddl}`);
      }
    }
  }

  const missing = await q('SELECT id FROM users WHERE role = "customer" AND (referral_code IS NULL OR referral_code = "")');
  for (const row of missing) {
    await q('UPDATE users SET referral_code = ? WHERE id = ?', [await makeReferralCode(), row.id]);
  }

  const idx = await q(
    "SELECT COUNT(*) AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'uniq_referral_code'"
  );
  if (!Number(idx[0]?.n)) {
    try {
      await pool.query('ALTER TABLE users ADD UNIQUE KEY uniq_referral_code (referral_code)');
    } catch {
      /* already exists */
    }
  }

  await pool.query(`CREATE TABLE IF NOT EXISTS otp_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(150) NOT NULL,
    purpose VARCHAR(40) NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    attempts INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_otp_email (email, purpose)
  ) ENGINE=InnoDB`);

  await pool.query(`CREATE TABLE IF NOT EXISTS captchas (
    id VARCHAR(40) PRIMARY KEY,
    answer_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
  ) ENGINE=InnoDB`);

  await pool.query(`CREATE TABLE IF NOT EXISTS wallet_ledger (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    direction ENUM('credit','debit') NOT NULL,
    source VARCHAR(40) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    balance_after DECIMAL(10,2) NOT NULL,
    ref_id VARCHAR(80) DEFAULT NULL,
    note VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_wallet_user (user_id)
  ) ENGINE=InnoDB`);

  await pool.query(`CREATE TABLE IF NOT EXISTS coin_ledger (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    coins INT NOT NULL,
    source VARCHAR(40) NOT NULL,
    coins_after INT NOT NULL,
    ref_id VARCHAR(80) DEFAULT NULL,
    note VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_coin_user (user_id)
  ) ENGINE=InnoDB`);

  await pool.query(`CREATE TABLE IF NOT EXISTS product_questions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    user_id INT NOT NULL,
    question TEXT NOT NULL,
    answer TEXT DEFAULT NULL,
    answered_by INT DEFAULT NULL,
    answered_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_q_product (product_id)
  ) ENGINE=InnoDB`);

  await pool.query(`CREATE TABLE IF NOT EXISTS coupon_redemptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    discount_id INT NOT NULL,
    order_id INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_redeem_user (user_id, discount_id)
  ) ENGINE=InnoDB`);

  const nu = await q('SELECT id FROM discounts WHERE code = ?', [config.newUserCode]);
  if (!nu.length) {
    const start = new Date().toISOString().slice(0, 10);
    const end = new Date(Date.now() + 5 * 365 * 24 * 3600 * 1000).toISOString().slice(0, 10);
    await q(
      'INSERT INTO discounts (code, title, discount_type, discount_value, min_order, max_discount, first_order_only, per_user_limit, usage_limit, used_count, start_date, end_date, is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [config.newUserCode, 'New user — ₹100 off first order', 'amount', 100, 499, 100, 1, 1, 10000, 0, start, end, 1]
    );
  }

  await q("UPDATE products SET brand = ? WHERE brand IN ('Buildnex','Velora') OR brand IS NULL OR brand = ''", [config.shopName]);
}
