import crypto from 'crypto';
import bcrypt from 'bcrypt';
import { one, q } from './db.js';
import { HttpError, money } from './lib.js';
import { config } from './config.js';
import { birthdayStatus, customerOrderCount } from './rewards.js';

export function tokenFromReq(req) {
  const header = req.headers.authorization || req.headers.Authorization || '';
  const m = String(header).match(/Bearer\s+(\S+)/i);
  if (m) return m[1];
  return req.headers['x-auth-token'] || req.body?.token || req.query.token || null;
}

function normHash(hash) {
  return String(hash || '').replace(/^\$2y\$/, '$2b$');
}

export async function checkPassword(plain, hash) {
  return bcrypt.compare(String(plain), normHash(hash));
}

export async function hashPassword(plain) {
  return bcrypt.hash(String(plain), 10);
}

export async function currentUser(req, requiredRole = null) {
  const token = tokenFromReq(req);
  if (!token) throw new HttpError('Please sign in', 401);
  const row = await one(
    `SELECT u.*, t.expires_at
     FROM tokens t JOIN users u ON u.id = t.user_id
     WHERE t.token = ? AND u.is_active = 1 LIMIT 1`,
    [token]
  );
  if (!row || new Date(row.expires_at) < new Date()) {
    throw new HttpError('Session expired. Sign in again.', 401);
  }
  if (requiredRole && row.role !== requiredRole) throw new HttpError('Not allowed', 403);
  delete row.password;
  return row;
}

export async function optionalUser(req) {
  try {
    return await currentUser(req);
  } catch {
    return null;
  }
}

export async function shopUser(req) {
  const user = await currentUser(req);
  if (user.role === 'admin') throw new HttpError('Use a customer account on the shop', 403);
  return user;
}

export async function issueToken(userId) {
  const token = crypto.randomBytes(32).toString('hex');
  await q(
    'INSERT INTO tokens (user_id, token, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 14 DAY))',
    [userId, token]
  );
  return token;
}

export async function publicUser(user) {
  const out = {
    id: Number(user.id),
    name: user.name,
    email: user.email,
    phone: user.phone,
    role: user.role,
    address: user.address || null,
    city: user.city || null,
    state: user.state || null,
    pincode: user.pincode || null,
    dob: user.dob || null,
    referral_code: user.referral_code || null,
    coins: Number(user.coins || 0),
    wallet_balance: money(user.wallet_balance || 0),
    notify_email: Number(user.notify_email ?? 1) === 1,
    notify_offers: Number(user.notify_offers ?? 1) === 1,
    notify_whatsapp: Number(user.notify_whatsapp ?? 1) === 1,
  };
  if (user.role === 'customer') {
    out.birthday = birthdayStatus(user);
    out.is_first_order = (await customerOrderCount(Number(user.id))) === 0;
    out.new_user_coupon = out.is_first_order ? config.newUserCode : null;
  }
  return out;
}

export async function makeReferralCode() {
  for (;;) {
    const code = 'VJ' + crypto.randomBytes(3).toString('hex').toUpperCase();
    const exists = await one('SELECT id FROM users WHERE referral_code = ?', [code]);
    if (!exists) return code;
  }
}
