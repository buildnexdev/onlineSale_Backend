import crypto from 'crypto';
import { pool, one, q, insertId } from '../db.js';
import { HttpError, input, money, ok, truthy } from '../lib.js';
import { currentUser, publicUser, shopUser } from '../auth.js';
import { activeOffersMap, calcCoupon, shapeProduct } from '../pricing.js';
import {
  addCoins,
  calcBirthdayOff,
  coinsForOrder,
  creditReferrerOnFirstOrder,
  walletDebit,
} from '../rewards.js';
import { attachWhatsappBill } from '../whatsapp.js';

async function nextOrderNo(conn) {
  const row = await one('SELECT COUNT(*) AS n FROM orders', [], conn);
  const n = Number(row?.n || 0) + 1;
  const d = new Date();
  const ymd = String(d.getFullYear()).slice(2) + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0');
  return 'VJS' + ymd + String(n).padStart(4, '0');
}

function orderTracking(order) {
  const flow = { placed: 'Placed', confirmed: 'Confirmed', packed: 'Packed', shipped: 'Shipped', delivered: 'Delivered' };
  const current = String(order.order_status || 'placed');
  const keys = Object.keys(flow);
  const idx = keys.indexOf(current);
  const steps = keys.map((key, pos) => ({
    key,
    label: flow[key],
    done: current !== 'cancelled' && idx !== -1 && pos <= idx,
    current: current === key,
  }));
  return {
    status: current,
    cancelled: current === 'cancelled',
    tracking_id: order.tracking_id || null,
    tracking_note: order.tracking_note || null,
    steps,
  };
}

function shapeOrderRow(row) {
  return {
    ...row,
    id: Number(row.id),
    subtotal: money(row.subtotal),
    discount_amount: money(row.discount_amount),
    shipping_fee: money(row.shipping_fee),
    total: money(row.total),
    wallet_used: money(row.wallet_used || 0),
    coins_earned: Number(row.coins_earned || 0),
    birthday_offer: Number(row.birthday_offer || 0) === 1,
    tracking: orderTracking(row),
    needs_payment: row.payment_method === 'online' && (row.payment_status || '') === 'pending',
  };
}

export async function ordersList(req, res) {
  await currentUser(req, 'admin');
  let sql = 'SELECT * FROM orders WHERE 1=1';
  const params = [];
  const status = input(req, 'status');
  if (status) {
    sql += ' AND order_status = ?';
    params.push(status);
  }
  const pay = input(req, 'payment_status');
  if (pay) {
    sql += ' AND payment_status = ?';
    params.push(pay);
  }
  const search = String(input(req, 'q', '')).trim();
  if (search) {
    sql += ' AND (order_no LIKE ? OR customer_name LIKE ? OR customer_phone LIKE ?)';
    const like = `%${search}%`;
    params.push(like, like, like);
  }
  sql += ' ORDER BY id DESC';
  const rows = await q(sql, params);
  return ok(res, rows.map(shapeOrderRow));
}

export async function orderGet(req, res, id) {
  const user = await currentUser(req);
  const row = await one('SELECT * FROM orders WHERE id = ?', [id]);
  if (!row) throw new HttpError('Order not found', 404);
  if (user.role !== 'admin' && Number(row.customer_id) !== Number(user.id)) throw new HttpError('Not allowed', 403);
  const items = await q('SELECT * FROM order_items WHERE order_id = ?', [id]);
  const payments = await q('SELECT * FROM payments WHERE order_id = ? ORDER BY id DESC', [id]);
  const shaped = shapeOrderRow(row);
  shaped.items = items;
  shaped.payments = payments;
  return ok(res, await attachWhatsappBill(shaped, items, truthy(input(req, 'send_whatsapp', false))));
}

export async function orderCreate(req, res) {
  const user = await shopUser(req);
  let items = input(req, 'items', []);
  if (typeof items === 'string') {
    try {
      items = JSON.parse(items);
    } catch {
      items = [];
    }
  }
  if (!Array.isArray(items) || !items.length) throw new HttpError('Cart is empty');
  const name = String(input(req, 'customer_name', user.name || '')).trim();
  const phone = String(input(req, 'customer_phone', user.phone || '')).trim();
  const email = String(input(req, 'customer_email', user.email || '')).trim();
  const address = String(input(req, 'address', '')).trim();
  const city = String(input(req, 'city', '')).trim();
  const state = String(input(req, 'state', '')).trim();
  const pincode = String(input(req, 'pincode', '')).trim();
  let method = input(req, 'payment_method', 'cod');
  if (!name || !phone || !address || !city || !pincode) {
    throw new HttpError('Name, phone, address, city and pincode are required');
  }
  if (method === 'upi' || method === 'card') method = 'online';
  if (!['cod', 'online'].includes(method)) throw new HttpError('Choose Cash on delivery or Online payment');

  const conn = await pool.getConnection();
  let orderId;
  try {
    await conn.beginTransaction();
    const offers = await activeOffersMap();
    const lineItems = [];
    let subtotal = 0;
    for (const item of items) {
      const pid = Number(item.product_id || item.id || 0);
      const qty = Math.max(1, Number(item.qty || item.quantity || 1));
      const product = await one(
        'SELECT p.*, c.name AS category_name FROM products p JOIN categories c ON c.id = p.category_id WHERE p.id = ? FOR UPDATE',
        [pid],
        conn
      );
      if (!product || !Number(product.is_active)) throw new HttpError('One of the products is unavailable');
      if (Number(product.stock) < qty) throw new HttpError(`${product.name} is low on stock`);
      const priced = await shapeProduct(product, offers[pid] || null);
      const line = money(priced.selling_price * qty);
      subtotal += line;
      lineItems.push({
        product,
        name: product.name,
        size: item.size || null,
        color: item.color || null,
        qty,
        price: priced.selling_price,
        line_total: line,
      });
      await q('UPDATE products SET stock = stock - ? WHERE id = ?', [qty, pid], conn);
    }

    let couponAmount = 0;
    let couponRow = null;
    let couponCode = String(input(req, 'coupon_code', '')).toUpperCase().trim();
    const bdayFlag = input(req, 'use_birthday_offer', false);
    const wantBirthday = couponCode === 'BIRTHDAY' || truthy(bdayFlag);
    if (couponCode === 'BIRTHDAY') couponCode = '';
    if (couponCode) {
      couponRow = await one('SELECT * FROM discounts WHERE code = ? FOR UPDATE', [couponCode], conn);
      if (!couponRow) throw new HttpError('Coupon not found');
      const applied = await calcCoupon(couponRow, subtotal, null, user);
      couponAmount = applied.amount;
      await q('UPDATE discounts SET used_count = used_count + 1 WHERE id = ?', [couponRow.id], conn);
    }
    let birthdayAmount = 0;
    if (wantBirthday) birthdayAmount = calcBirthdayOff(user, subtotal).amount;
    let discountAmount = money(couponAmount + birthdayAmount);
    if (discountAmount > subtotal) discountAmount = subtotal;
    const shipping = subtotal >= 499 ? 0 : 49;
    let payable = Math.max(0, money(subtotal - discountAmount + shipping));
    let walletUsed = money(input(req, 'wallet_amount', 0));
    let walletLedgerId = 0;
    if (walletUsed > 0) {
      walletUsed = Math.min(walletUsed, payable, money(user.wallet_balance || 0));
      const deb = await walletDebit(Number(user.id), walletUsed, 'order', 'Used on order', null, conn);
      walletLedgerId = deb.id;
      payable = money(payable - walletUsed);
    } else walletUsed = 0;
    const total = payable;
    let payStatus = method === 'online' && total > 0 ? 'pending' : method === 'cod' ? 'pending' : 'paid';
    if (total <= 0) payStatus = 'paid';
    const orderNo = await nextOrderNo(conn);
    const codes = [];
    if (couponCode) codes.push(couponCode);
    if (birthdayAmount > 0) codes.push('BIRTHDAY');
    const result = await q(
      `INSERT INTO orders (order_no, customer_id, customer_name, customer_email, customer_phone, address, city, state, pincode, subtotal, discount_amount, coupon_code, shipping_fee, total, payment_method, payment_status, order_status, notes, wallet_used, coins_earned, birthday_offer)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)`,
      [
        orderNo, user.id, name, email || null, phone, address, city, state, pincode,
        subtotal, discountAmount, codes.length ? codes.join('+') : null, shipping, total,
        method, payStatus, 'placed', input(req, 'notes') || null, walletUsed, 0, birthdayAmount > 0 ? 1 : 0,
      ],
      conn
    );
    orderId = insertId(result);
    for (const line of lineItems) {
      await q(
        'INSERT INTO order_items (order_id, product_id, product_name, size, color, qty, price, line_total) VALUES (?,?,?,?,?,?,?,?)',
        [orderId, line.product.id, line.name, line.size, line.color, line.qty, line.price, line.line_total],
        conn
      );
    }
    const txn = method === 'cod' ? null : `${method.toUpperCase()}-${crypto.randomBytes(4).toString('hex').toUpperCase()}`;
    await q(
      'INSERT INTO payments (order_id, method, amount, status, txn_id, paid_at) VALUES (?,?,?,?,?,?)',
      [orderId, method, total, payStatus, txn, method === 'cod' ? null : new Date()],
      conn
    );
    if (couponRow) {
      await q('INSERT INTO coupon_redemptions (user_id, discount_id, order_id) VALUES (?,?,?)', [user.id, couponRow.id, orderId], conn);
    }
    if (birthdayAmount > 0) {
      await q('UPDATE users SET birthday_offer_year = ? WHERE id = ?', [new Date().getFullYear(), user.id], conn);
    }
    if (walletLedgerId) {
      await q('UPDATE wallet_ledger SET ref_id = ? WHERE id = ?', [`order:${orderId}`, walletLedgerId], conn);
    }
    const earnOn = money(subtotal - discountAmount + shipping);
    const coins = coinsForOrder(earnOn);
    if (coins > 0) {
      await addCoins(Number(user.id), coins, 'order', `Earned on ${orderNo}`, `order:${orderId}`, conn);
      await q('UPDATE orders SET coins_earned = ? WHERE id = ?', [coins, orderId], conn);
    }
    await creditReferrerOnFirstOrder(user, orderNo, conn);
    await q('DELETE FROM cart_items WHERE user_id = ?', [user.id], conn);
    await conn.commit();
  } catch (e) {
    await conn.rollback();
    throw e;
  } finally {
    conn.release();
  }

  const row = await one('SELECT * FROM orders WHERE id = ?', [orderId]);
  const oitems = await q('SELECT * FROM order_items WHERE order_id = ?', [orderId]);
  const payments = await q('SELECT * FROM payments WHERE order_id = ? ORDER BY id DESC', [orderId]);
  const shaped = shapeOrderRow(row);
  shaped.items = oitems;
  shaped.payments = payments;
  const fresh = await one('SELECT * FROM users WHERE id = ?', [user.id]);
  const out = await attachWhatsappBill(shaped, oitems, true);
  out.user = await publicUser(fresh);
  out.coins_earned = Number(shaped.coins_earned || 0);
  return ok(res, out);
}

export async function orderSendWhatsapp(req, res, id) {
  const user = await currentUser(req);
  const row = await one('SELECT * FROM orders WHERE id = ?', [id]);
  if (!row) throw new HttpError('Order not found', 404);
  if (user.role !== 'admin' && Number(row.customer_id) !== Number(user.id)) throw new HttpError('Not allowed', 403);
  const items = await q('SELECT * FROM order_items WHERE order_id = ?', [id]);
  return ok(res, await attachWhatsappBill(shapeOrderRow(row), items, true));
}

export async function orderUpdateStatus(req, res, id) {
  await currentUser(req, 'admin');
  const order = await one('SELECT * FROM orders WHERE id = ?', [id]);
  if (!order) throw new HttpError('Order not found', 404);
  const status = input(req, 'order_status', order.order_status);
  const pay = input(req, 'payment_status', order.payment_status);
  if (!['placed', 'confirmed', 'packed', 'shipped', 'delivered', 'cancelled'].includes(status)) throw new HttpError('Invalid status');
  if (!['pending', 'paid', 'failed', 'refunded'].includes(pay)) throw new HttpError('Invalid status');
  if (status === 'cancelled' && order.order_status !== 'cancelled') {
    const items = await q('SELECT product_id, qty FROM order_items WHERE order_id = ?', [id]);
    for (const item of items) {
      if (item.product_id) await q('UPDATE products SET stock = stock + ? WHERE id = ?', [item.qty, item.product_id]);
    }
  }
  const trackingId = input(req, 'tracking_id', order.tracking_id || '');
  const trackingNote = input(req, 'tracking_note', order.tracking_note || '');
  await q(
    'UPDATE orders SET order_status = ?, payment_status = ?, tracking_id = ?, tracking_note = ? WHERE id = ?',
    [status, pay, trackingId !== '' ? trackingId : null, trackingNote !== '' ? trackingNote : null, id]
  );
  if (input(req, 'payment_status')) {
    await q(
      'UPDATE payments SET status = ?, paid_at = CASE WHEN ? = "paid" THEN NOW() ELSE paid_at END WHERE order_id = ?',
      [pay, pay, id]
    );
  }
  return orderGet(req, res, id);
}

export async function myOrders(req, res) {
  const user = await currentUser(req);
  const rows = await q(
    'SELECT * FROM orders WHERE customer_id = ? OR customer_email = ? ORDER BY id DESC',
    [user.id, user.email]
  );
  return ok(res, rows.map(shapeOrderRow));
}

export async function orderPayOnline(req, res, id) {
  const user = await shopUser(req);
  const order = await one('SELECT * FROM orders WHERE id = ?', [id]);
  if (!order) throw new HttpError('Order not found', 404);
  if (Number(order.customer_id) !== Number(user.id)) throw new HttpError('Not allowed', 403);
  if (order.payment_method === 'cod') throw new HttpError('This order is cash on delivery');
  if (order.payment_status === 'paid') return orderGet(req, res, id);
  const txn = String(input(req, 'txn_id', '')).toUpperCase().trim() || 'ONLINE-' + crypto.randomBytes(4).toString('hex').toUpperCase();
  await q("UPDATE orders SET payment_status = 'paid' WHERE id = ?", [id]);
  await q("UPDATE payments SET status = 'paid', txn_id = ?, paid_at = NOW() WHERE order_id = ?", [txn, id]);
  return orderGet(req, res, id);
}

export async function dashboardStats(req, res) {
  await currentUser(req, 'admin');
  const products = Number((await one('SELECT COUNT(*) AS n FROM products'))?.n);
  const categories = Number((await one('SELECT COUNT(*) AS n FROM categories'))?.n);
  const orders = Number((await one('SELECT COUNT(*) AS n FROM orders'))?.n);
  const revenue = money((await one("SELECT COALESCE(SUM(total),0) AS n FROM orders WHERE order_status <> 'cancelled' AND payment_status = 'paid'"))?.n);
  const pendingPay = money((await one("SELECT COALESCE(SUM(total),0) AS n FROM orders WHERE payment_status = 'pending' AND order_status <> 'cancelled'"))?.n);
  const lowStock = Number((await one('SELECT COUNT(*) AS n FROM products WHERE stock <= min_stock'))?.n);
  const today = Number((await one('SELECT COUNT(*) AS n FROM orders WHERE DATE(created_at) = CURDATE()'))?.n);
  return ok(res, {
    products,
    categories,
    orders,
    today_orders: today,
    revenue,
    pending_payments: pendingPay,
    low_stock: lowStock,
  });
}

export async function reportStock(req, res) {
  await currentUser(req, 'admin');
  const rows = await q(
    `SELECT p.id, p.name, p.sku, p.stock, p.min_stock, p.price, c.name AS category_name,
            CASE WHEN p.stock <= 0 THEN "out" WHEN p.stock <= p.min_stock THEN "low" ELSE "ok" END AS stock_status
     FROM products p JOIN categories c ON c.id = p.category_id
     ORDER BY p.stock ASC, p.name ASC`
  );
  return ok(res, rows);
}

export async function reportPayments(req, res) {
  await currentUser(req, 'admin');
  const from = input(req, 'from') || new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().slice(0, 10);
  const to = input(req, 'to') || new Date().toISOString().slice(0, 10);
  const rows = await q(
    `SELECT p.id, p.method, p.amount, p.status, p.txn_id, p.paid_at, p.created_at,
            o.order_no, o.customer_name, o.payment_method
     FROM payments p JOIN orders o ON o.id = p.order_id
     WHERE DATE(p.created_at) BETWEEN ? AND ? ORDER BY p.id DESC`,
    [from, to]
  );
  const summary = await q(
    `SELECT method, status, COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total
     FROM payments WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY method, status`,
    [from, to]
  );
  return ok(res, { from, to, summary, rows });
}

export async function reportOrders(req, res) {
  await currentUser(req, 'admin');
  const from = input(req, 'from') || new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().slice(0, 10);
  const to = input(req, 'to') || new Date().toISOString().slice(0, 10);
  const rows = await q(
    `SELECT id, order_no, customer_name, customer_phone, total, payment_method, payment_status, order_status, created_at
     FROM orders WHERE DATE(created_at) BETWEEN ? AND ? ORDER BY id DESC`,
    [from, to]
  );
  const summary = await q(
    `SELECT order_status, COUNT(*) AS cnt, COALESCE(SUM(total),0) AS total
     FROM orders WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY order_status`,
    [from, to]
  );
  return ok(res, { from, to, summary, rows });
}
