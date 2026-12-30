import { config } from './config.js';
import { one, q, insertId } from './db.js';
import { HttpError, money } from './lib.js';

export function birthdayStatus(user) {
  const percent = Number(config.birthdayPercent);
  const max = money(config.birthdayMax);
  const min = money(config.birthdayMinOrder);
  const base = { eligible: false, percent, max, min_order: min, reason: '' };
  if (!user.dob) {
    base.reason = 'Add your date of birth in Profile to unlock a birthday offer';
    return base;
  }
  const month = new Date(user.dob).getMonth() + 1;
  const nowMonth = new Date().getMonth() + 1;
  if (month !== nowMonth) {
    base.reason = 'Birthday offer is available only in your birth month, once per year';
    return base;
  }
  const year = new Date().getFullYear();
  if (Number(user.birthday_offer_year || 0) === year) {
    base.reason = 'You have already used the birthday offer this year';
    return base;
  }
  base.eligible = true;
  base.reason = `Happy birthday month — ${percent}% off, once this year`;
  return base;
}

export function calcBirthdayOff(user, subtotal) {
  const status = birthdayStatus(user);
  if (!status.eligible) throw new HttpError(status.reason || 'Birthday offer is not available');
  if (subtotal < status.min_order) {
    throw new HttpError(`Add items worth ₹${Math.round(status.min_order)} to use the birthday offer`);
  }
  let off = money(subtotal * (status.percent / 100));
  off = Math.min(off, status.max, subtotal);
  return { amount: off, label: 'BIRTHDAY' };
}

export async function customerOrderCount(userId, conn) {
  const row = await one(
    "SELECT COUNT(*) AS n FROM orders WHERE customer_id = ? AND order_status <> 'cancelled'",
    [userId],
    conn
  );
  return Number(row?.n || 0);
}

export async function walletCredit(userId, amount, source, note, refId = null, conn) {
  amount = money(amount);
  if (amount <= 0) {
    const row = await one('SELECT wallet_balance FROM users WHERE id = ?', [userId], conn);
    return money(row?.wallet_balance);
  }
  await q('UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?', [amount, userId], conn);
  const row = await one('SELECT wallet_balance FROM users WHERE id = ?', [userId], conn);
  const bal = money(row.wallet_balance);
  const result = await q(
    'INSERT INTO wallet_ledger (user_id, direction, source, amount, balance_after, ref_id, note) VALUES (?,?,?,?,?,?,?)',
    [userId, 'credit', source, amount, bal, refId, note],
    conn
  );
  return { balance: bal, id: insertId(result) };
}

export async function walletDebit(userId, amount, source, note, refId = null, conn) {
  amount = money(amount);
  const row = await one('SELECT wallet_balance FROM users WHERE id = ? FOR UPDATE', [userId], conn);
  const bal = money(row?.wallet_balance);
  if (amount <= 0) return { balance: bal, id: 0 };
  if (amount > bal) throw new HttpError('Wallet balance is not enough');
  const next = money(bal - amount);
  await q('UPDATE users SET wallet_balance = ? WHERE id = ?', [next, userId], conn);
  const result = await q(
    'INSERT INTO wallet_ledger (user_id, direction, source, amount, balance_after, ref_id, note) VALUES (?,?,?,?,?,?,?)',
    [userId, 'debit', source, amount, next, refId, note],
    conn
  );
  return { balance: next, id: insertId(result) };
}

export async function convertCoinsIfReady(userId, conn) {
  const batch = config.coinBatch;
  const value = money(config.coinBatchValue);
  let coins = Number((await one('SELECT coins FROM users WHERE id = ? FOR UPDATE', [userId], conn))?.coins || 0);
  let converted = 0;
  let walletAdd = 0;
  while (coins >= batch) {
    coins -= batch;
    converted += batch;
    walletAdd += value;
    await q('UPDATE users SET coins = ? WHERE id = ?', [coins, userId], conn);
    await q(
      'INSERT INTO coin_ledger (user_id, coins, source, coins_after, ref_id, note) VALUES (?,?,?,?,?,?)',
      [userId, -batch, 'convert', coins, null, `${batch} coins converted to wallet ₹${Math.round(value)}`],
      conn
    );
  }
  if (walletAdd > 0) {
    await walletCredit(userId, walletAdd, 'coins_convert', `${converted} coins converted to wallet`, null, conn);
  }
  const row = await one('SELECT coins, wallet_balance FROM users WHERE id = ?', [userId], conn);
  return {
    coins: Number(row.coins),
    converted,
    wallet: money(row.wallet_balance),
    wallet_added: money(walletAdd),
  };
}

export async function addCoins(userId, coins, source, note, refId = null, conn) {
  if (!coins) {
    const row = await one('SELECT coins, wallet_balance FROM users WHERE id = ?', [userId], conn);
    return { coins: Number(row.coins), converted: 0, wallet: money(row.wallet_balance) };
  }
  await q('UPDATE users SET coins = coins + ? WHERE id = ?', [coins, userId], conn);
  const after = Number((await one('SELECT coins FROM users WHERE id = ?', [userId], conn)).coins);
  await q(
    'INSERT INTO coin_ledger (user_id, coins, source, coins_after, ref_id, note) VALUES (?,?,?,?,?,?)',
    [userId, coins, source, after, refId, note],
    conn
  );
  return convertCoinsIfReady(userId, conn);
}

export function coinsForOrder(amount) {
  return Math.floor(amount / 100) * config.coinsPer100;
}

export async function creditReferrerOnFirstOrder(user, orderNo, conn) {
  const refId = Number(user.referred_by || 0);
  if (refId < 1) return;
  if ((await customerOrderCount(Number(user.id), conn)) !== 1) return;
  const already = await one(
    'SELECT id FROM wallet_ledger WHERE user_id = ? AND source = ? AND ref_id = ?',
    [refId, 'referral', `user:${user.id}`],
    conn
  );
  if (already) return;
  await walletCredit(
    refId,
    money(config.referralReward),
    'referral',
    `Referral reward for ${user.name || 'a friend'} first order ${orderNo}`,
    `user:${user.id}`,
    conn
  );
}
