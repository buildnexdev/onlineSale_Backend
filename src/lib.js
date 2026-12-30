export class HttpError extends Error {
  constructor(message, status = 400) {
    super(message);
    this.status = status;
  }
}

export function money(n) {
  return Number(Number(n || 0).toFixed(2));
}

export function slugify(text) {
  const s = String(text || '')
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
  return s || 'item';
}

export function parseSizes(raw) {
  if (Array.isArray(raw)) return raw.map((x) => String(x).trim()).filter(Boolean);
  const s = String(raw || '').trim();
  if (!s) return [];
  return s.split(',').map((x) => x.trim()).filter(Boolean);
}

export function parseColors(raw) {
  if (Array.isArray(raw)) return raw;
  const s = String(raw || '').trim();
  if (!s) return [];
  try {
    const decoded = JSON.parse(s);
    if (Array.isArray(decoded)) return decoded;
  } catch {
    /* list of names */
  }
  return s.split(',').map((name) => ({ name: name.trim(), hex: '#4A1622' })).filter((c) => c.name);
}

export function input(req, key, fallback = null) {
  if (req.body && Object.prototype.hasOwnProperty.call(req.body, key) && req.body[key] !== undefined) {
    return req.body[key];
  }
  if (req.query && Object.prototype.hasOwnProperty.call(req.query, key) && req.query[key] !== undefined) {
    return req.query[key];
  }
  return fallback;
}

export function truthy(v) {
  return v === true || v === 1 || v === '1' || v === 'true' || v === 'on';
}

export function apiRoute(req) {
  if (req.query.r) return String(req.query.r).replace(/^\/+|\/+$/g, '');
  let p = req.path || '/';
  p = p.replace(/^\/api(?=\/|$)/, '');
  p = p.replace(/^\/index\.php/, '');
  return p.replace(/^\/+|\/+$/g, '');
}

export function ok(res, data = {}, status = 200) {
  return res.status(status).json({ success: true, data });
}

export function fail(res, message, status = 400) {
  return res.status(status).json({ success: false, message });
}
