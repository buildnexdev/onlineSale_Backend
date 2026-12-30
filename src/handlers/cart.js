import { one, q } from '../db.js';
import { HttpError, input, money, ok } from '../lib.js';
import { shopUser } from '../auth.js';
import { activeOffersMap, shapeProduct } from '../pricing.js';

export async function cartRows(userId) {
  const rows = await q(
    `SELECT p.*, c.name AS category_name,
            ci.id AS cart_item_id, ci.product_id, ci.size, ci.color, ci.qty
     FROM cart_items ci
     JOIN products p ON p.id = ci.product_id
     JOIN categories c ON c.id = p.category_id
     WHERE ci.user_id = ?
     ORDER BY ci.id DESC`,
    [userId]
  );
  const offers = await activeOffersMap();
  const out = [];
  for (const row of rows) {
    const product = await shapeProduct(row, offers[Number(row.product_id)] || null);
    const qty = Number(row.qty);
    out.push({
      id: Number(row.cart_item_id),
      product_id: Number(row.product_id),
      name: product.name,
      image: product.image,
      size: row.size,
      color: row.color,
      qty,
      price: product.selling_price,
      mrp: product.mrp,
      line_total: money(product.selling_price * qty),
      stock: product.stock,
    });
  }
  return out;
}

export async function cartList(req, res) {
  const user = await shopUser(req);
  return ok(res, await cartRows(Number(user.id)));
}

export async function cartAdd(req, res) {
  const user = await shopUser(req);
  const productId = Number(input(req, 'product_id', 0));
  const qty = Math.max(1, Number(input(req, 'qty', 1)));
  const size = String(input(req, 'size', '')).trim();
  const color = String(input(req, 'color', '')).trim();
  const product = await one('SELECT id, stock, is_active FROM products WHERE id = ?', [productId]);
  if (!product || !Number(product.is_active)) throw new HttpError('Product not found', 404);
  if (Number(product.stock) < 1) throw new HttpError('This product is out of stock');
  const existing = await one(
    'SELECT id, qty FROM cart_items WHERE user_id = ? AND product_id = ? AND size = ? AND color = ? LIMIT 1',
    [user.id, productId, size, color]
  );
  if (existing) {
    const next = Number(existing.qty) + qty;
    if (next > Number(product.stock)) throw new HttpError('Not enough stock for this quantity');
    await q('UPDATE cart_items SET qty = ? WHERE id = ?', [next, existing.id]);
  } else {
    if (qty > Number(product.stock)) throw new HttpError('Not enough stock for this quantity');
    await q(
      'INSERT INTO cart_items (user_id, product_id, size, color, qty) VALUES (?, ?, ?, ?, ?)',
      [user.id, productId, size, color, qty]
    );
  }
  return ok(res, await cartRows(Number(user.id)));
}

export async function cartUpdate(req, res, id) {
  const user = await shopUser(req);
  const item = await one('SELECT * FROM cart_items WHERE id = ? AND user_id = ?', [id, user.id]);
  if (!item) throw new HttpError('Cart item not found', 404);
  const qty = Number(input(req, 'qty', 0));
  if (qty < 1) await q('DELETE FROM cart_items WHERE id = ?', [id]);
  else await q('UPDATE cart_items SET qty = ? WHERE id = ?', [qty, id]);
  return ok(res, await cartRows(Number(user.id)));
}

export async function cartDelete(req, res, id) {
  const user = await shopUser(req);
  await q('DELETE FROM cart_items WHERE id = ? AND user_id = ?', [id, user.id]);
  return ok(res, await cartRows(Number(user.id)));
}

async function wishlistIds(userId) {
  const rows = await q('SELECT product_id FROM wishlist_items WHERE user_id = ?', [userId]);
  return rows.map((r) => Number(r.product_id));
}

export async function wishlistList(req, res) {
  const user = await shopUser(req);
  const ids = await wishlistIds(Number(user.id));
  if (!ids.length) return ok(res, { ids: [], products: [] });
  const rows = await q(
    `SELECT p.*, c.name AS category_name
     FROM wishlist_items w
     JOIN products p ON p.id = w.product_id
     JOIN categories c ON c.id = p.category_id
     WHERE w.user_id = ?
     ORDER BY w.id DESC`,
    [user.id]
  );
  const offers = await activeOffersMap();
  const products = [];
  for (const row of rows) products.push(await shapeProduct(row, offers[Number(row.id)] || null));
  return ok(res, { ids, products });
}

export async function wishlistAdd(req, res) {
  const user = await shopUser(req);
  const productId = Number(input(req, 'product_id', 0));
  if (!(await one('SELECT id FROM products WHERE id = ? AND is_active = 1', [productId]))) {
    throw new HttpError('Product not found', 404);
  }
  await q('INSERT IGNORE INTO wishlist_items (user_id, product_id) VALUES (?, ?)', [user.id, productId]);
  return ok(res, { ids: await wishlistIds(Number(user.id)) });
}

export async function wishlistDelete(req, res, productId) {
  const user = await shopUser(req);
  await q('DELETE FROM wishlist_items WHERE user_id = ? AND product_id = ?', [user.id, productId]);
  return ok(res, { ids: await wishlistIds(Number(user.id)) });
}
