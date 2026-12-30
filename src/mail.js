import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import { config } from './config.js';

const dir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'storage');

export function sendOtpMail(email, otp, purpose = 'reset') {
  const why = purpose === 'reset' ? 'reset your password' : 'verify your account';
  const body = `Your ${config.shopName} code to ${why} is ${otp}.\n\nThis code expires in 10 minutes. If you did not ask for this, ignore this email.`;
  try {
    fs.mkdirSync(dir, { recursive: true });
    fs.appendFileSync(
      path.join(dir, 'mail.log'),
      `${new Date().toISOString()}\tto=${email}\totp=${otp}\n${body}\n---\n`
    );
  } catch {
    /* ignore */
  }
  return { sent: false, debug: true };
}
