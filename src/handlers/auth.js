import crypto from 'crypto';
import { config } from '../config.js';
import { one, q, insertId } from '../db.js';
import { HttpError, input, money, ok, truthy } from '../lib.js';
import {
  checkPassword,
  currentUser,
  hashPassword,
  issueToken,
  makeReferralCode,
  publicUser,
  shopUser,
} from '../auth.js';
import { sendOtpMail } from '../mail.js';

function captchaSvg(text) {
  const w = 160;
  const h = 48;
  let svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}" viewBox="0 0 ${w} ${h}">`;
  svg += '<rect width="100%" height="100%" fill="#f5f5f6"/>';
  for (let i = 0; i < 6; i++) {
    svg += `<line x1="${rnd(w)}" y1="${rnd(h)}" x2="${rnd(w)}" y2="${rnd(h)}" stroke="#cfcfd4" stroke-width="1"/>`;
  }
  let x = 12;
  for (const ch of text) {
    const rot = rnd(36) - 18;
    const y = 30 + rnd(8);
    svg += `<text x="${x}" y="${y}" font-size="22" font-family="Georgia, serif" fill="#282c3f" transform="rotate(${rot} ${x} ${y})">${escapeXml(ch)}</text>`;
    x += 28;
  }
  svg += '</svg>';
  return 'data:image/svg+xml;base64,' + Buffer.from(svg).toString('base64');
}

function rnd(n) {
  return crypto.randomInt(0, n);
}

function escapeXml(s) {
  return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

async function consumeCaptcha(id, answer) {
  if (!id || !answer) throw new HttpError('Captcha is required');
  const row = await one('SELECT * FROM captchas WHERE id = ?', [id]);
  await q('DELETE FROM captchas WHERE id = ?', [id]);
  if (!row || new Date(row.expires_at) < new Date()) throw new HttpError('Captcha expired. Refresh and try again.');
  if (!(await checkPassword(String(answer).toUpperCase().trim(), row.answer_hash))) {
    throw new HttpError('Captcha is incorrect');
  }
}

export async function authLogin(req, res) {
  const email = String(input(req, 'email', '')).trim();
  const password = String(input(req, 'password', ''));
  const role = input(req, 'role');
  if (!email || !password) throw new HttpError('Email and password are required');
  const user = await one('SELECT * FROM users WHERE email = ? AND is_active = 1 LIMIT 1', [email]);
  if (!user || !(await checkPassword(password, user.password))) {
    throw new HttpError('Invalid email or password', 401);
  }
  if (role && user.role !== role) throw new HttpError('Use the correct portal for this account', 403);
  const token = await issueToken(Number(user.id));
  return ok(res, { token, user: await publicUser(user) });
}

export async function authRegister(req, res) {
  const name = String(input(req, 'name', '')).trim();
  const email = String(input(req, 'email', '')).toLowerCase().trim();
  const phone = String(input(req, 'phone', '')).trim();
  const password = String(input(req, 'password', ''));
  const dob = String(input(req, 'dob', '')).trim();
  const refCode = String(input(req, 'referral_code', '')).toUpperCase().trim();
  if (!name || !email || !phone || !password) throw new HttpError('Name, email, phone and password are required');
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) throw new HttpError('Enter a valid email');
  if (password.length < 6) throw new HttpError('Password must be at least 6 characters');
  if (dob && !/^\d{4}-\d{2}-\d{2}$/.test(dob)) throw new HttpError('Date of birth must be YYYY-MM-DD');
  if (await one('SELECT id FROM users WHERE email = ?', [email])) throw new HttpError('Email is already registered');
  let referredBy = null;
  if (refCode) {
    const ref = await one('SELECT id FROM users WHERE referral_code = ? AND role = "customer" AND is_active = 1', [refCode]);
    if (!ref) throw new HttpError('Referral code is not valid');
    referredBy = Number(ref.id);
  }
  const code = await makeReferralCode();
  const result = await q(
    'INSERT INTO users (name, email, phone, password, role, dob, referral_code, referred_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    [name, email, phone, await hashPassword(password), 'customer', dob || null, code, referredBy]
  );
  const user = await one('SELECT * FROM users WHERE id = ?', [insertId(result)]);
  const token = await issueToken(Number(user.id));
  return ok(res, { token, user: await publicUser(user), new_user_coupon: config.newUserCode }, 201);
}

export async function authCaptcha(_req, res) {
  await q('DELETE FROM captchas WHERE expires_at < NOW()');
  const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  let answer = '';
  for (let i = 0; i < 5; i++) answer += chars[crypto.randomInt(0, chars.length)];
  const id = crypto.randomBytes(16).toString('hex');
  await q(
    'INSERT INTO captchas (id, answer_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))',
    [id, await hashPassword(answer)]
  );
  return ok(res, { captcha_id: id, image: captchaSvg(answer) });
}

export async function authForgot(req, res) {
  const email = String(input(req, 'email', '')).toLowerCase().trim();
  await consumeCaptcha(String(input(req, 'captcha_id', '')), String(input(req, 'captcha', '')));
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) throw new HttpError('Enter a valid email');
  const payload = { sent: true, message: 'If this email is registered, an OTP has been sent.' };
  const user = await one('SELECT id FROM users WHERE email = ? AND role = "customer" AND is_active = 1', [email]);
  if (!user) return ok(res, payload);
  const otp = String(crypto.randomInt(0, 1000000)).padStart(6, '0');
  await q('UPDATE otp_codes SET used_at = NOW() WHERE email = ? AND purpose = ? AND used_at IS NULL', [email, 'reset']);
  await q(
    'INSERT INTO otp_codes (email, purpose, code_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))',
    [email, 'reset', await hashPassword(otp)]
  );
  const mail = sendOtpMail(email, otp, 'reset');
  payload.mail_sent = mail.sent;
  if (!mail.sent && mail.debug) {
    payload.debug_otp = otp;
    payload.message = 'Mail is not configured on this computer. Use this OTP: ' + otp;
  }
  return ok(res, payload);
}

export async function authReset(req, res) {
  const email = String(input(req, 'email', '')).toLowerCase().trim();
  const otp = String(input(req, 'otp', '')).trim();
  const password = String(input(req, 'password', ''));
  if (!email || !otp || password.length < 6) {
    throw new HttpError('Email, 6-digit OTP and a new password (6+) are required');
  }
  const row = await one(
    'SELECT * FROM otp_codes WHERE email = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1',
    [email, 'reset']
  );
  if (!row || new Date(row.expires_at) < new Date()) throw new HttpError('OTP expired. Request a new one.');
  if (Number(row.attempts) >= 5) throw new HttpError('Too many attempts. Request a new OTP.');
  if (!(await checkPassword(otp, row.code_hash))) {
    await q('UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ?', [row.id]);
    throw new HttpError('Incorrect OTP');
  }
  const user = await one('SELECT * FROM users WHERE email = ? AND role = "customer"', [email]);
  if (!user) throw new HttpError('Account not found');
  await q('UPDATE users SET password = ? WHERE id = ?', [await hashPassword(password), user.id]);
  await q('UPDATE otp_codes SET used_at = NOW() WHERE id = ?', [row.id]);
  await q('DELETE FROM tokens WHERE user_id = ?', [user.id]);
  return ok(res, { reset: true, message: 'Password updated. Please login.' });
}

export async function profileUpdate(req, res) {
  const user = await shopUser(req);
  const name = String(input(req, 'name', user.name)).trim();
  const phone = String(input(req, 'phone', user.phone || '')).trim();
  const dob = String(input(req, 'dob', user.dob || '')).trim();
  const address = String(input(req, 'address', user.address || '')).trim();
  const city = String(input(req, 'city', user.city || '')).trim();
  const state = String(input(req, 'state', user.state || '')).trim();
  const pincode = String(input(req, 'pincode', user.pincode || '')).trim();
  if (!name || !phone) throw new HttpError('Name and phone are required');
  if (dob && !/^\d{4}-\d{2}-\d{2}$/.test(dob)) throw new HttpError('Date of birth must be YYYY-MM-DD');
  await q(
    'UPDATE users SET name=?, phone=?, dob=?, address=?, city=?, state=?, pincode=? WHERE id=?',
    [name, phone, dob || null, address || null, city || null, state || null, pincode || null, user.id]
  );
  const fresh = await one('SELECT * FROM users WHERE id = ?', [user.id]);
  return ok(res, { user: await publicUser(fresh) });
}

export async function passwordChange(req, res) {
  const user = await shopUser(req);
  const current = String(input(req, 'current_password', ''));
  const next = String(input(req, 'password', ''));
  const row = await one('SELECT password FROM users WHERE id = ?', [user.id]);
  if (!row || !(await checkPassword(current, row.password))) throw new HttpError('Current password is incorrect');
  if (next.length < 6) throw new HttpError('New password must be at least 6 characters');
  await q('UPDATE users SET password = ? WHERE id = ?', [await hashPassword(next), user.id]);
  return ok(res, { changed: true });
}

export async function settingsUpdate(req, res) {
  const user = await shopUser(req);
  const emailN = truthy(input(req, 'notify_email', user.notify_email ?? 1)) ? 1 : 0;
  const offers = truthy(input(req, 'notify_offers', user.notify_offers ?? 1)) ? 1 : 0;
  const wa = truthy(input(req, 'notify_whatsapp', user.notify_whatsapp ?? 1)) ? 1 : 0;
  await q('UPDATE users SET notify_email=?, notify_offers=?, notify_whatsapp=? WHERE id=?', [emailN, offers, wa, user.id]);
  const fresh = await one('SELECT * FROM users WHERE id = ?', [user.id]);
  return ok(res, { user: await publicUser(fresh) });
}

export async function authMe(req, res) {
  return ok(res, { user: await publicUser(await currentUser(req)) });
}

export async function authLogout(req, res) {
  const { tokenFromReq } = await import('../auth.js');
  const token = tokenFromReq(req);
  if (token) await q('DELETE FROM tokens WHERE token = ?', [token]);
  return ok(res, { logged_out: true });
}

export async function rewardsMe(req, res) {
  const user = await shopUser(req);
  const fresh = await one('SELECT * FROM users WHERE id = ?', [user.id]);
  const wallet = await q('SELECT * FROM wallet_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 30', [user.id]);
  const coins = await q('SELECT * FROM coin_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 30', [user.id]);
  return ok(res, {
    user: await publicUser(fresh),
    wallet: wallet.map((row) => ({ ...row, amount: money(row.amount), balance_after: money(row.balance_after) })),
    coins,
    rules: {
      coins_per_100: config.coinsPer100,
      coin_batch: config.coinBatch,
      coin_batch_value: money(config.coinBatchValue),
      referral_reward: money(config.referralReward),
      new_user_coupon: config.newUserCode,
    },
  });
}

export async function referInfo(req, res) {
  const user = await shopUser(req);
  const fresh = await one('SELECT * FROM users WHERE id = ?', [user.id]);
  if (!fresh.referral_code) {
    fresh.referral_code = await makeReferralCode();
    await q('UPDATE users SET referral_code = ? WHERE id = ?', [fresh.referral_code, user.id]);
  }
  const friends = await q('SELECT id, name, created_at FROM users WHERE referred_by = ? ORDER BY id DESC', [user.id]);
  const earnedRow = await one(
    'SELECT COALESCE(SUM(amount),0) AS n FROM wallet_ledger WHERE user_id = ? AND source = ? AND direction = ?',
    [user.id, 'referral', 'credit']
  );
  return ok(res, {
    code: fresh.referral_code,
    reward: money(config.referralReward),
    earned: money(earnedRow?.n),
    friends: friends.map((row) => ({ id: Number(row.id), name: row.name, joined: row.created_at })),
    user: await publicUser(fresh),
  });
}
