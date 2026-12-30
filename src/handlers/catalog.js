import crypto from 'crypto';
import { config } from '../config.js';
import { one, q, insertId } from '../db.js';
import { HttpError, input, money, ok, parseColors, parseSizes, slugify, truthy } from '../lib.js';
import { currentUser, optionalUser, shopUser } from '../auth.js';
import { imageUrl, saveUpload, deleteUpload } from '../s3.js';
import { activeOffersMap, applyOffer, calcCoupon, productImages, shapeProduct, uniqueSlug } from '../pricing.js';

export async function categoriesList(req, res, admin = false) {
  if (admin) await currentUser(req, 'admin');
  let sql = `SELECT c.*,
    (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id${admin ? '' : ' AND p.is_active = 1'}) AS product_count
    FROM categories c`;
  if (!admin) sql += ' WHERE c.is_active = 1';
  sql += ' ORDER BY c.sort_order ASC, c.name ASC';
  const rows = await q(sql);
  return ok(
    res,
    rows.map((row) => ({
      ...row,
      id: Number(row.id),
      product_count: Number(row.product_count),
      is_active: Number(row.is_active) === 1,
      image_url: imageUrl(row.image),
    }))
  );
}

export async function categorySave(req, res, id = null) {
  await currentUser(req, 'admin');
  const name = String(input(req, 'name', '')).trim();
  if (!name) throw new HttpError('Category name is required');
  const description = String(input(req, 'description', '')).trim();
  const sort = Number(input(req, 'sort_order', 0));
  const active = truthy(input(req, 'is_active', 1)) ? 1 : 0;
  const slug = await uniqueSlug('categories', String(input(req, 'slug', name)), id);
  let image = null;
  const file = req.files?.image?.[0] || req.files?.images?.[0];
  if (file) image = await saveUpload(file, 'categories');
  else if (input(req, 'image_url')) image = String(input(req, 'image_url'));
  if (id) {
    const fields = ['name = ?', 'slug = ?', 'description = ?', 'sort_order = ?', 'is_active = ?'];
    const params = [name, slug, description, sort, active];
    if (image) {
      fields.push('image = ?');
      params.push(image);
    }
    params.push(id);
    await q(`UPDATE categories SET ${fields.join(', ')} WHERE id = ?`, params);
  } else {
    const result = await q(
      'INSERT INTO categories (name, slug, description, image, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?)',
      [name, slug, description, image, sort, active]
    );
    id = insertId(result);
  }
  const row = await one('SELECT * FROM categories WHERE id = ?', [id]);
  row.image_url = imageUrl(row.image);
  return ok(res, row, id ? 200 : 201);
}

export async function categoryDelete(req, res, id) {
  await currentUser(req, 'admin');
  const count = await one('SELECT COUNT(*) AS n FROM products WHERE category_id = ?', [id]);
  if (Number(count?.n) > 0) throw new HttpError('Move or delete products in this category first');
  await q('DELETE FROM categories WHERE id = ?', [id]);
  return ok(res, { deleted: true });
}

export async function productsQuery(req, admin = false) {
  const where = [];
  const params = [];
  if (!admin) {
    where.push('p.is_active = 1');
    where.push('c.is_active = 1');
  }
  const category = input(req, 'category_id', input(req, 'category'));
  if (category) {
    if (/^\d+$/.test(String(category))) {
      where.push('p.category_id = ?');
      params.push(Number(category));
    } else {
      where.push('c.slug = ?');
      params.push(category);
    }
  }
  const search = String(input(req, 'q', '')).trim();
  if (search) {
    where.push('(p.name LIKE ? OR p.description LIKE ? OR p.sku LIKE ? OR p.brand LIKE ?)');
    const like = `%${search}%`;
    params.push(like, like, like, like);
  }
  const gender = input(req, 'gender');
  if (gender) {
    where.push('p.gender = ?');
    params.push(gender);
  }
  const size = input(req, 'size');
  if (size) {
    where.push('FIND_IN_SET(?, REPLACE(p.sizes, " ", ""))');
    params.push(size);
  }
  const color = input(req, 'color');
  if (color) {
    where.push('p.colors LIKE ?');
    params.push(`%${color}%`);
  }
  let sql = 'SELECT p.*, c.name AS category_name FROM products p JOIN categories c ON c.id = p.category_id';
  if (where.length) sql += ' WHERE ' + where.join(' AND ');
  const sort = String(input(req, 'sort', 'newest'));
  if (sort === 'price_asc') sql += ' ORDER BY p.price ASC';
  else if (sort === 'price_desc') sql += ' ORDER BY p.price DESC';
  else if (sort === 'name') sql += ' ORDER BY p.name ASC';
  else sql += ' ORDER BY p.id DESC';
  const rows = await q(sql, params);
  const offers = await activeOffersMap();
  const min = input(req, 'min_price');
  const max = input(req, 'max_price');
  const hasOffer = input(req, 'has_offer');
  const out = [];
  for (const row of rows) {
    const item = await shapeProduct(row, offers[Number(row.id)] || null);
    if (min !== null && min !== '' && min != null && item.selling_price < Number(min)) continue;
    if (max !== null && max !== '' && max != null && item.selling_price > Number(max)) continue;
    if (hasOffer && !item.offer) continue;
    out.push(item);
  }
  if (sort === 'discount') out.sort((a, b) => b.discount_pct - a.discount_pct);
  return out;
}

export async function productsList(req, res, admin = false) {
  if (admin) await currentUser(req, 'admin');
  return ok(res, await productsQuery(req, admin));
}

export async function productGet(req, res, id) {
  const row = await one(
    'SELECT p.*, c.name AS category_name FROM products p JOIN categories c ON c.id = p.category_id WHERE p.id = ?',
    [id]
  );
  if (!row) throw new HttpError('Product not found', 404);
  const offers = await activeOffersMap();
  return ok(res, await shapeProduct(row, offers[id] || null));
}

function collectFiles(req) {
  const files = [];
  if (req.files?.images) files.push(...req.files.images);
  if (req.files?.image) files.push(...req.files.image);
  if (req.file) files.push(req.file);
  return files;
}

export async function productSave(req, res, id = null) {
  await currentUser(req, 'admin');
  const name = String(input(req, 'name', '')).trim();
  const categoryId = Number(input(req, 'category_id', 0));
  const price = money(input(req, 'price', 0));
  if (!name || !categoryId || price <= 0) throw new HttpError('Name, category and price are required');
  if (!(await one('SELECT id FROM categories WHERE id = ?', [categoryId]))) throw new HttpError('Category not found');
  let sku = String(input(req, 'sku', '')).trim();
  if (!sku) sku = 'BNX-' + slugify(name).slice(0, 8).toUpperCase() + '-' + crypto.randomInt(100, 999);
  const existsSku = id
    ? await one('SELECT id FROM products WHERE sku = ? AND id <> ?', [sku, id])
    : await one('SELECT id FROM products WHERE sku = ?', [sku]);
  if (existsSku) throw new HttpError('SKU already exists');
  const slug = await uniqueSlug('products', String(input(req, 'slug', name)), id);
  const sizes = parseSizes(input(req, 'sizes', ''));
  const colors = parseColors(input(req, 'colors', ''));
  const data = [
    categoryId,
    name,
    slug,
    sku,
    String(input(req, 'description', '')).trim(),
    price,
    money(input(req, 'mrp', price)),
    Number(input(req, 'stock', 0)),
    Number(input(req, 'min_stock', 5)),
    sizes.join(','),
    JSON.stringify(colors),
    String(input(req, 'brand', config.shopName)).trim() || config.shopName,
    String(input(req, 'material', '')).trim() || null,
    input(req, 'gender', 'unisex') || 'unisex',
    truthy(input(req, 'is_active', 1)) ? 1 : 0,
  ];
  if (id) {
    await q(
      'UPDATE products SET category_id=?, name=?, slug=?, sku=?, description=?, price=?, mrp=?, stock=?, min_stock=?, sizes=?, colors=?, brand=?, material=?, gender=?, is_active=? WHERE id=?',
      [...data, id]
    );
  } else {
    const result = await q(
      'INSERT INTO products (category_id, name, slug, sku, description, price, mrp, stock, min_stock, sizes, colors, brand, material, gender, is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
      data
    );
    id = insertId(result);
  }
  const files = collectFiles(req);
  const existingCount = Number((await one('SELECT COUNT(*) AS n FROM product_images WHERE product_id = ?', [id]))?.n || 0);
  for (let i = 0; i < files.length; i++) {
    const stored = await saveUpload(files[i], 'products');
    if (stored) {
      const primary = existingCount === 0 && i === 0 ? 1 : 0;
      await q(
        'INSERT INTO product_images (product_id, image_path, is_primary, sort_order) VALUES (?, ?, ?, ?)',
        [id, stored, primary, existingCount + i]
      );
    }
  }
  const imageUrlIn = String(input(req, 'image_url', '')).trim();
  if (imageUrlIn) {
    const primary = existingCount === 0 ? 1 : 0;
    await q(
      'INSERT INTO product_images (product_id, image_path, is_primary, sort_order) VALUES (?, ?, ?, 0)',
      [id, imageUrlIn, primary]
    );
  }
  return productGet(req, res, id);
}

export async function productDelete(req, res, id) {
  await currentUser(req, 'admin');
  await q('DELETE FROM products WHERE id = ?', [id]);
  return ok(res, { deleted: true });
}

export async function productImageDelete(req, res, productId, imageId) {
  await currentUser(req, 'admin');
  const row = await one('SELECT image_path FROM product_images WHERE id = ? AND product_id = ?', [imageId, productId]);
  if (row) await deleteUpload(row.image_path);
  await q('DELETE FROM product_images WHERE id = ? AND product_id = ?', [imageId, productId]);
  return ok(res, { deleted: true });
}

export async function offersList(req, res, admin = false) {
  if (admin) await currentUser(req, 'admin');
  let sql = `SELECT o.*, p.name AS product_name, p.price, p.mrp, p.category_id, c.name AS category_name
             FROM offers o JOIN products p ON p.id = o.product_id JOIN categories c ON c.id = p.category_id`;
  const params = [];
  if (!admin) {
    sql += ` WHERE o.is_active = 1 AND (o.start_date IS NULL OR o.start_date <= CURDATE())
             AND (o.end_date IS NULL OR o.end_date >= CURDATE()) AND p.is_active = 1`;
  }
  const category = input(req, 'category_id');
  if (category) {
    sql += (admin ? ' WHERE' : ' AND') + ' p.category_id = ?';
    params.push(Number(category));
  }
  sql += ' ORDER BY o.id DESC';
  const rows = await q(sql, params);
  const data = [];
  for (const row of rows) {
    const pricing = applyOffer(row, row);
    const images = await productImages(Number(row.product_id));
    data.push({
      id: Number(row.id),
      product_id: Number(row.product_id),
      category_id: Number(row.category_id),
      category_name: row.category_name,
      product_name: row.product_name,
      title: row.title,
      offer_type: row.offer_type,
      offer_value: money(row.offer_value),
      start_date: row.start_date,
      end_date: row.end_date,
      is_active: Number(row.is_active) === 1,
      price: money(row.price),
      selling_price: pricing.selling_price,
      offer_label: pricing.offer_label,
      image: images[0]?.url ?? null,
    });
  }
  return ok(res, data);
}

export async function offerSave(req, res, id = null) {
  await currentUser(req, 'admin');
  const productId = Number(input(req, 'product_id', 0));
  const type = input(req, 'offer_type', 'percent');
  const value = money(input(req, 'offer_value', 0));
  if (!productId || value <= 0) throw new HttpError('Product and offer value are required');
  if (!['percent', 'amount'].includes(type)) throw new HttpError('Offer type must be percent or amount');
  if (type === 'percent' && value > 90) throw new HttpError('Percent offer cannot exceed 90%');
  const product = await one('SELECT id, category_id FROM products WHERE id = ?', [productId]);
  if (!product) throw new HttpError('Product not found');
  const payload = [
    productId,
    Number(product.category_id),
    String(input(req, 'title', '')).trim() || null,
    type,
    value,
    input(req, 'start_date') || null,
    input(req, 'end_date') || null,
    truthy(input(req, 'is_active', 1)) ? 1 : 0,
  ];
  const existing = await one('SELECT id FROM offers WHERE product_id = ?', [productId]);
  if (existing && (!id || Number(existing.id) !== id)) id = Number(existing.id);
  if (id) {
    await q(
      'UPDATE offers SET product_id=?, category_id=?, title=?, offer_type=?, offer_value=?, start_date=?, end_date=?, is_active=? WHERE id=?',
      [...payload, id]
    );
  } else {
    const result = await q(
      'INSERT INTO offers (product_id, category_id, title, offer_type, offer_value, start_date, end_date, is_active) VALUES (?,?,?,?,?,?,?,?)',
      payload
    );
    id = insertId(result);
  }
  return ok(res, await one('SELECT * FROM offers WHERE id = ?', [id]));
}

export async function offerDelete(req, res, id) {
  await currentUser(req, 'admin');
  await q('DELETE FROM offers WHERE id = ?', [id]);
  return ok(res, { deleted: true });
}

export async function discountsList(req, res) {
  await currentUser(req, 'admin');
  const rows = await q(
    'SELECT d.*, c.name AS category_name FROM discounts d LEFT JOIN categories c ON c.id = d.category_id ORDER BY d.id DESC'
  );
  return ok(
    res,
    rows.map((row) => ({
      ...row,
      id: Number(row.id),
      is_active: Number(row.is_active) === 1,
      discount_value: money(row.discount_value),
      min_order: money(row.min_order),
    }))
  );
}

export async function discountSave(req, res, id = null) {
  await currentUser(req, 'admin');
  const code = String(input(req, 'code', '')).toUpperCase().trim();
  const type = input(req, 'discount_type', 'percent');
  const value = money(input(req, 'discount_value', 0));
  if (!code || value <= 0) throw new HttpError('Coupon code and value are required');
  if (!['percent', 'amount'].includes(type)) throw new HttpError('Discount type must be percent or amount');
  const exists = id
    ? await one('SELECT id FROM discounts WHERE code = ? AND id <> ?', [code, id])
    : await one('SELECT id FROM discounts WHERE code = ?', [code]);
  if (exists) throw new HttpError('This coupon code already exists');
  const maxD = input(req, 'max_discount');
  const usage = input(req, 'usage_limit');
  const payload = [
    code,
    String(input(req, 'title', '')).trim() || code,
    type,
    value,
    money(input(req, 'min_order', 0)),
    maxD !== null && maxD !== '' && maxD != null ? money(maxD) : null,
    input(req, 'category_id') ? Number(input(req, 'category_id')) : null,
    usage !== null && usage !== '' && usage != null ? Number(usage) : null,
    input(req, 'start_date') || null,
    input(req, 'end_date') || null,
    truthy(input(req, 'is_active', 1)) ? 1 : 0,
  ];
  if (id) {
    await q(
      'UPDATE discounts SET code=?, title=?, discount_type=?, discount_value=?, min_order=?, max_discount=?, category_id=?, usage_limit=?, start_date=?, end_date=?, is_active=? WHERE id=?',
      [...payload, id]
    );
  } else {
    const result = await q(
      'INSERT INTO discounts (code, title, discount_type, discount_value, min_order, max_discount, category_id, usage_limit, start_date, end_date, is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
      payload
    );
    id = insertId(result);
  }
  return ok(res, await one('SELECT * FROM discounts WHERE id = ?', [id]));
}

export async function discountDelete(req, res, id) {
  await currentUser(req, 'admin');
  await q('DELETE FROM discounts WHERE id = ?', [id]);
  return ok(res, { deleted: true });
}

export async function discountValidate(req, res) {
  const code = String(input(req, 'code', '')).toUpperCase().trim();
  const subtotal = money(input(req, 'subtotal', 0));
  const categoryId = input(req, 'category_id') ? Number(input(req, 'category_id')) : null;
  if (!code) throw new HttpError('Coupon code is required');
  const row = await one('SELECT * FROM discounts WHERE code = ?', [code]);
  if (!row) throw new HttpError('Coupon not found');
  return ok(res, await calcCoupon(row, subtotal, categoryId, await optionalUser(req)));
}

function shapeQuestion(row, viewerId = null) {
  return {
    id: Number(row.id),
    product_id: Number(row.product_id),
    question: row.question,
    answer: row.answer,
    asked_by: row.asked_by || row.name || 'Customer',
    created_at: row.created_at,
    answered_at: row.answered_at,
    mine: !!(viewerId && Number(row.user_id) === viewerId),
  };
}

export async function questionsList(req, res, productId) {
  const viewer = await optionalUser(req);
  const viewerId = viewer ? Number(viewer.id) : null;
  let sql = 'SELECT q.*, u.name AS asked_by FROM product_questions q JOIN users u ON u.id = q.user_id WHERE q.product_id = ?';
  const params = [productId];
  if (viewerId) {
    sql += ' AND (q.answer IS NOT NULL OR q.user_id = ?)';
    params.push(viewerId);
  } else sql += ' AND q.answer IS NOT NULL';
  sql += ' ORDER BY q.id DESC';
  const rows = await q(sql, params);
  return ok(res, rows.map((row) => shapeQuestion(row, viewerId)));
}

export async function questionAsk(req, res, productId) {
  const user = await shopUser(req);
  const question = String(input(req, 'question', '')).trim();
  if (question.length < 8) throw new HttpError('Please write a bit more in your question');
  if (!(await one('SELECT id FROM products WHERE id = ? AND is_active = 1', [productId]))) {
    throw new HttpError('Product not found', 404);
  }
  await q('INSERT INTO product_questions (product_id, user_id, question) VALUES (?,?,?)', [productId, user.id, question]);
  return questionsList(req, res, productId);
}

export async function adminQuestions(req, res) {
  await currentUser(req, 'admin');
  let sql = `SELECT q.*, u.name AS asked_by, p.name AS product_name
             FROM product_questions q JOIN users u ON u.id = q.user_id JOIN products p ON p.id = q.product_id`;
  if (input(req, 'open')) sql += ' WHERE q.answer IS NULL';
  sql += ' ORDER BY q.id DESC';
  const rows = await q(sql);
  return ok(res, rows.map((row) => ({ ...shapeQuestion(row), product_name: row.product_name })));
}

export async function adminQuestionAnswer(req, res, id) {
  const admin = await currentUser(req, 'admin');
  const answer = String(input(req, 'answer', '')).trim();
  if (!answer) throw new HttpError('Answer is required');
  if (!(await one('SELECT id FROM product_questions WHERE id = ?', [id]))) throw new HttpError('Question not found', 404);
  await q('UPDATE product_questions SET answer = ?, answered_by = ?, answered_at = NOW() WHERE id = ?', [answer, admin.id, id]);
  return ok(res, { answered: true });
}
