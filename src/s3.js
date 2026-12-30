import { S3Client, PutObjectCommand, DeleteObjectCommand } from '@aws-sdk/client-s3';
import crypto from 'crypto';
import path from 'path';
import { config } from './config.js';
import { HttpError } from './lib.js';

function client() {
  if (!config.s3.key || !config.s3.secret) return null;
  return new S3Client({
    region: config.s3.region,
    credentials: { accessKeyId: config.s3.key, secretAccessKey: config.s3.secret },
  });
}

export function s3PublicUrl(key) {
  return `https://${config.s3.bucket}.s3.${config.s3.region}.amazonaws.com/${key}`;
}

export function imageUrl(stored) {
  if (!stored) return null;
  if (/^https?:\/\//i.test(stored)) return stored;
  return s3PublicUrl(stored.replace(/^\/+/, ''));
}

const MIME = {
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  png: 'image/png',
  webp: 'image/webp',
  gif: 'image/gif',
};

export async function saveUpload(file, folder) {
  if (!file) return null;
  const ext = path.extname(file.originalname || '').slice(1).toLowerCase();
  if (!MIME[ext]) throw new HttpError('Only JPG, PNG, WEBP or GIF images are allowed');
  if ((file.size || 0) > 5 * 1024 * 1024) throw new HttpError('Image must be under 5MB');
  const key = `${folder}/img_${crypto.randomBytes(8).toString('hex')}.${ext}`;
  const s3 = client();
  if (!s3) {
    throw new HttpError('S3 is on but AWS keys are missing. Set AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY on the host', 500);
  }
  await s3.send(new PutObjectCommand({
    Bucket: config.s3.bucket,
    Key: key,
    Body: file.buffer,
    ContentType: MIME[ext],
  }));
  return s3PublicUrl(key);
}

export async function deleteUpload(stored) {
  if (!stored || !/^https?:\/\//i.test(stored)) return;
  const host = `${config.s3.bucket}.s3.${config.s3.region}.amazonaws.com`;
  try {
    const u = new URL(stored);
    if (u.host !== host) return;
    const key = decodeURIComponent(u.pathname.replace(/^\/+/, ''));
    const s3 = client();
    if (!s3) return;
    await s3.send(new DeleteObjectCommand({ Bucket: config.s3.bucket, Key: key }));
  } catch {
    /* ignore */
  }
}
