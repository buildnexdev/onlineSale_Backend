import { one, q } from './db.js';
import { money, parseColors, parseSizes, HttpError, slugify } from './lib.js';
import { imageUrl } from './s3.js';
import { customerOrderCount } from './rewards.js';

export async function activeOffersMap() {
  const rows = await q(
    `SELECT * FROM offers
     WHERE is_active = 1
       AND (start_date IS NULL OR start_date <= CURDATE())
       AND (end_date IS NULL OR end_date >= CURDATE())`
  );
  const map = {};
  for (const row of rows) map[Number(row.product_id)] = row;
  return map;
}

export function applyOffer(product, offer) {
  const price = money(product.price);
  const mrp = money(product.mrp ?? price) || price;
  let discount = 0;
  let label = null;
  if (offer) {
    if (offer.offer_type === 'percent') {
      discount = money(price * (Number(offer.offer_value) / 100));
      label = `${String(Number(offer.offer_value)).replace(/\.0+$/, '')}% OFF`;
    } else {
      discount = money(offer.offer_value);
      label = `₹${Math.round(discount)} OFF`;
    }
  }
  const selling = Math.max(0, money(price - discount));
  const pct = mrp > 0 ? Math.round(((mrp - selling) / mrp) * 100) : 0;
  return {
    mrp,
    base_price: price,
    selling_price: selling,
    offer_discount: discount,
    offer_label: label,
    discount_pct: Math.max(0, pct),
    offer: offer
      ? { id: Number(offer.id), title: offer.title, type: offer.offer_type, value: money(offer.offer_value) }
      : null,
  };
}

export async function productImages(productId) {
  const rows = await q(
    'SELECT id, image_path, is_primary, sort_order FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order ASC, id ASC',
    [productId]
  );
  return rows.map((row) => ({
    id: Number(row.id),
    url: imageUrl(row.image_path),
    path: row.image_path,
    is_primary: Number(row.is_primary) === 1,
  }));
}

export async function shapeProduct(row, offer = null) {
  const pricing = applyOffer(row, offer);
  const images = await productImages(Number(row.id));
  return {
    id: Number(row.id),
    category_id: Number(row.category_id),
    category_name: row.category_name ?? null,
    name: row.name,
    slug: row.slug,
    sku: row.sku,
    description: row.description,
    price: pricing.base_price,
    mrp: pricing.mrp,
    selling_price: pricing.selling_price,
    offer_discount: pricing.offer_discount,
    offer_label: pricing.offer_label,
    discount_pct: pricing.discount_pct,
    offer: pricing.offer,
    stock: Number(row.stock),
    min_stock: Number(row.min_stock),
    sizes: parseSizes(row.sizes || ''),
    colors: parseColors(row.colors || ''),
    brand: row.brand,
    material: row.material,
    gender: row.gender,
    is_active: Number(row.is_active) === 1,
    image: images[0]?.url ?? null,
    images,
    created_at: row.created_at ?? null,
  };
}

export async function calcCoupon(discount, subtotal, categoryId = null, user = null) {
  if (Number(discount.is_active) !== 1) throw new HttpError('This coupon is not active');
  const today = new Date().toISOString().slice(0, 10);
  if (discount.start_date && String(discount.start_date).slice(0, 10) > today) {
    throw new HttpError('This coupon is not valid yet');
  }
  if (discount.end_date && String(discount.end_date).slice(0, 10) < today) {
    throw new HttpError('This coupon has expired');
  }
  if (discount.usage_limit != null && Number(discount.used_count) >= Number(discount.usage_limit)) {
    throw new HttpError('This coupon has been fully used');
  }
  if (discount.category_id && categoryId && Number(discount.category_id) !== Number(categoryId)) {
    throw new HttpError('Coupon is not valid for this category');
  }
  if (subtotal < money(discount.min_order)) {
    throw new HttpError(`Add items worth ₹${Math.round(Number(discount.min_order))} to use this coupon`);
  }
  if (user && Number(discount.first_order_only || 0) === 1 && (await customerOrderCount(Number(user.id))) > 0) {
    throw new HttpError('This coupon is only for your first order');
  }
  if (user && discount.per_user_limit) {
    const used = await one(
      'SELECT COUNT(*) AS n FROM coupon_redemptions WHERE user_id = ? AND discount_id = ?',
      [user.id, discount.id]
    );
    if (Number(used?.n || 0) >= Number(discount.per_user_limit)) {
      throw new HttpError('You have already used this coupon');
    }
  }
  let off;
  if (discount.discount_type === 'percent') {
    off = money(subtotal * (Number(discount.discount_value) / 100));
    if (discount.max_discount != null) off = Math.min(off, money(discount.max_discount));
  } else {
    off = money(discount.discount_value);
  }
  off = Math.min(off, subtotal);
  return {
    code: discount.code,
    title: discount.title,
    type: discount.discount_type,
    value: money(discount.discount_value),
    amount: off,
  };
}

export async function uniqueSlug(table, base, ignoreId = null) {
  let slug = slugify(base);
  let i = 1;
  let trySlug = slug;
  for (;;) {
    const row = ignoreId
      ? await one(`SELECT id FROM ${table} WHERE slug = ? AND id <> ?`, [trySlug, ignoreId])
      : await one(`SELECT id FROM ${table} WHERE slug = ?`, [trySlug]);
    if (!row) return trySlug;
    trySlug = `${slug}-${++i}`;
  }
}
