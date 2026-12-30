import mysql from 'mysql2/promise';
import { config } from './config.js';

export const pool = mysql.createPool({
  ...config.db,
  waitForConnections: true,
  connectionLimit: 10,
  namedPlaceholders: false,
  dateStrings: true,
});

export async function q(sql, params = [], conn = pool) {
  const clean = (params || []).map((p) => (p === undefined ? null : p));
  if (!clean.length) {
    const [rows] = await conn.query(sql);
    return rows;
  }
  const [rows] = await conn.execute(sql, clean);
  return rows;
}

export async function one(sql, params = [], conn = pool) {
  const rows = await q(sql, params, conn);
  return Array.isArray(rows) ? rows[0] || null : null;
}

export function insertId(result) {
  return Number(result?.insertId || 0);
}
