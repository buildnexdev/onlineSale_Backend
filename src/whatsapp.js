import { config } from './config.js';

export function enquiryWhatsappLinks() {
  const text = encodeURIComponent(`Hi, I have a query for ${config.shopName}`);
  const labels = ['Contact 1', 'Contact 2'];
  return (config.enquiryWhatsapp || [])
    .map((raw, i) => {
      let n = String(raw).replace(/\D+/g, '');
      if (!n) return null;
      if (n.length === 10) n = '91' + n;
      return { id: i + 1, label: labels[i] || `WhatsApp ${i + 1}`, url: `https://wa.me/${n}?text=${text}` };
    })
    .filter(Boolean);
}

export function whatsappNumber(phone) {
  let n = String(phone || '').replace(/\D+/g, '');
  if (!n) return '';
  if (n.startsWith('00')) n = n.slice(2);
  if (n.length === 11 && n.startsWith('0')) n = n.slice(1);
  const cc = config.whatsapp.countryCode || '91';
  if (n.length === 10) n = cc + n;
  return n;
}

export function formatOrderBill(order, items) {
  const store = config.whatsapp.storeName;
  const lines = [
    `*${store} — Order bill*`,
    `Order: ${order.order_no || ''}`,
    `Date: ${order.created_at || ''}`,
    '',
    '*Items*',
  ];
  for (const item of items) {
    const meta = [item.size, item.color].filter(Boolean).join(' / ');
    const name = item.product_name || 'Item';
    const qty = Number(item.qty || 1);
    const total = Math.round(Number(item.line_total || 0));
    lines.push(`• ${name}${meta ? ` (${meta})` : ''} x${qty} — ₹${total}`);
  }
  lines.push('', `Subtotal: ₹${Math.round(Number(order.subtotal || 0))}`);
  if (Number(order.discount_amount || 0) > 0) {
    const code = order.coupon_code ? ` (${order.coupon_code})` : '';
    lines.push(`Discount${code}: −₹${Math.round(Number(order.discount_amount))}`);
  }
  const ship = Number(order.shipping_fee || 0);
  lines.push(`Shipping: ${ship <= 0 ? 'Free' : '₹' + Math.round(ship)}`);
  if (Number(order.wallet_used || 0) > 0) {
    lines.push(`Wallet: −₹${Math.round(Number(order.wallet_used))}`);
  }
  lines.push(`*Total: ₹${Math.round(Number(order.total || 0))}*`, '');
  lines.push(`Payment: ${String(order.payment_method || 'cod').toUpperCase()} (${order.payment_status || 'pending'})`);
  lines.push(`Status: ${order.order_status || 'placed'}`, '', '*Deliver to*');
  lines.push(order.customer_name || '', order.customer_phone || '');
  lines.push(`${order.address || ''}, ${order.city || ''} ${order.pincode || ''}`.trim());
  lines.push('', `Thank you for shopping with ${store}.`);
  return lines.join('\n');
}

async function postJson(url, payload, headers = {}) {
  const res = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...headers },
    body: JSON.stringify(payload),
  });
  const json = await res.json().catch(() => null);
  return { ok: res.ok, json, status: res.status };
}

export async function sendWhatsappBill(phone, text) {
  const cfg = config.whatsapp;
  if (!cfg.enabled) return { sent: false, error: 'WhatsApp is turned off' };
  const to = whatsappNumber(phone);
  if (!to) return { sent: false, error: 'Customer phone is missing' };
  if (cfg.ultramsgInstance && cfg.ultramsgToken) {
    const url = `https://api.ultramsg.com/${encodeURIComponent(cfg.ultramsgInstance)}/messages/chat`;
    const res = await postJson(url, { token: cfg.ultramsgToken, to: '+' + to, body: text });
    if (!res.ok) return { sent: false, error: res.json?.error || res.json?.message || `HTTP ${res.status}` };
    return { sent: true, error: null };
  }
  if (cfg.cloudToken && cfg.cloudPhoneNumberId) {
    const url = `https://graph.facebook.com/v21.0/${encodeURIComponent(cfg.cloudPhoneNumberId)}/messages`;
    const res = await postJson(
      url,
      { messaging_product: 'whatsapp', to, type: 'text', text: { preview_url: false, body: text } },
      { Authorization: `Bearer ${cfg.cloudToken}` }
    );
    if (!res.ok) return { sent: false, error: res.json?.error?.message || `HTTP ${res.status}` };
    return { sent: true, error: null };
  }
  return { sent: false, error: null };
}

export async function attachWhatsappBill(order, items, send = false) {
  const bill = formatOrderBill(order, items);
  const phone = String(order.customer_phone || '');
  order.bill_text = bill;
  order.whatsapp_url = `https://wa.me/?text=${encodeURIComponent(bill)}`;
  const n = whatsappNumber(phone);
  order.whatsapp_customer_url = n
    ? `https://wa.me/${n}?text=${encodeURIComponent(bill)}`
    : order.whatsapp_url;
  order.whatsapp_sent = false;
  order.whatsapp_error = null;
  if (send) {
    const result = await sendWhatsappBill(phone, bill);
    order.whatsapp_sent = result.sent;
    order.whatsapp_error = result.error;
  }
  return order;
}
