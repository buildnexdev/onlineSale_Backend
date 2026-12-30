import dotenv from 'dotenv';
import path from 'path';
import { fileURLToPath } from 'url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
dotenv.config({ path: path.join(root, '.env') });
dotenv.config({ path: path.join(root, '..', '.env') });

export const config = {
  port: Number(process.env.PORT || 3001),
  shopName: "Viji's Shop",
  referralReward: 50,
  coinsPer100: 2,
  coinBatch: 100,
  coinBatchValue: 100,
  birthdayPercent: 15,
  birthdayMax: 250,
  birthdayMinOrder: 299,
  newUserCode: 'NEWUSER',
  enquiryWhatsapp: ['9486075434', '9790875933'],
  db: {
    host: process.env.DB_HOST || '127.0.0.1',
    port: Number(process.env.DB_PORT || 3306),
    database: process.env.DB_NAME || 'onlinestore',
    user: process.env.DB_USER || 'root',
    password: process.env.DB_PASS || 'root',
  },
  s3: {
    bucket: process.env.AWS_S3_BUCKET || 'online-sale-platfrom',
    region: process.env.AWS_S3_REGION || 'ap-southeast-2',
    key: process.env.AWS_ACCESS_KEY_ID || '',
    secret: process.env.AWS_SECRET_ACCESS_KEY || '',
  },
  whatsapp: {
    enabled: true,
    countryCode: '91',
    storeName: "Viji's Shop",
    ultramsgInstance: process.env.WA_ULTRAMSG_INSTANCE || '',
    ultramsgToken: process.env.WA_ULTRAMSG_TOKEN || '',
    cloudToken: process.env.WA_CLOUD_TOKEN || '',
    cloudPhoneNumberId: process.env.WA_CLOUD_PHONE_NUMBER_ID || '',
  },
};
