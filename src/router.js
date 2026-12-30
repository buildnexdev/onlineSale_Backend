import { apiRoute, HttpError, ok } from './lib.js';
import { config } from './config.js';
import { enquiryWhatsappLinks } from './whatsapp.js';
import { currentUser } from './auth.js';
import * as auth from './handlers/auth.js';
import * as catalog from './handlers/catalog.js';
import * as cart from './handlers/cart.js';
import * as orders from './handlers/orders.js';

function match(path, re) {
  const m = path.match(re);
  return m ? m.slice(1).map(Number) : null;
}

export async function dispatch(req, res) {
  const method = req.method.toUpperCase();
  const path = apiRoute(req);

  if (path === '' || path === 'health') {
    return ok(res, { name: config.shopName + ' API', ok: true, whatsapp: enquiryWhatsappLinks() });
  }
  if (path === 'shop/info' && method === 'GET') {
    return ok(res, { name: config.shopName, whatsapp: enquiryWhatsappLinks() });
  }

  if (path === 'auth/login' && method === 'POST') return auth.authLogin(req, res);
  if (path === 'auth/register' && method === 'POST') return auth.authRegister(req, res);
  if (path === 'auth/me' && method === 'GET') return auth.authMe(req, res);
  if (path === 'auth/logout' && method === 'POST') return auth.authLogout(req, res);
  if (path === 'auth/captcha' && method === 'GET') return auth.authCaptcha(req, res);
  if (path === 'auth/forgot' && method === 'POST') return auth.authForgot(req, res);
  if (path === 'auth/reset' && method === 'POST') return auth.authReset(req, res);
  if (path === 'profile' && ['POST', 'PUT', 'PATCH'].includes(method)) return auth.profileUpdate(req, res);
  if (path === 'profile/password' && method === 'POST') return auth.passwordChange(req, res);
  if (path === 'profile/settings' && method === 'POST') return auth.settingsUpdate(req, res);
  if (path === 'wallet' && method === 'GET') return auth.rewardsMe(req, res);
  if (path === 'refer' && method === 'GET') return auth.referInfo(req, res);

  if (path === 'categories' && method === 'GET') return catalog.categoriesList(req, res, false);
  if (path === 'admin/categories' && method === 'GET') return catalog.categoriesList(req, res, true);
  if (path === 'admin/categories' && method === 'POST') return catalog.categorySave(req, res);
  let m = match(path, /^admin\/categories\/(\d+)$/);
  if (m) {
    if (['POST', 'PUT', 'PATCH'].includes(method)) return catalog.categorySave(req, res, m[0]);
    if (method === 'DELETE') return catalog.categoryDelete(req, res, m[0]);
  }

  if (path === 'products' && method === 'GET') return catalog.productsList(req, res, false);
  m = match(path, /^products\/(\d+)$/);
  if (m && method === 'GET') return catalog.productGet(req, res, m[0]);
  m = match(path, /^products\/(\d+)\/questions$/);
  if (m && method === 'GET') return catalog.questionsList(req, res, m[0]);
  if (m && method === 'POST') return catalog.questionAsk(req, res, m[0]);
  if (path === 'admin/products' && method === 'GET') return catalog.productsList(req, res, true);
  if (path === 'admin/products' && method === 'POST') return catalog.productSave(req, res);
  m = match(path, /^admin\/products\/(\d+)\/images\/(\d+)$/);
  if (m && method === 'DELETE') return catalog.productImageDelete(req, res, m[0], m[1]);
  m = match(path, /^admin\/products\/(\d+)$/);
  if (m) {
    if (method === 'GET') {
      await currentUser(req, 'admin');
      return catalog.productGet(req, res, m[0]);
    }
    if (['POST', 'PUT', 'PATCH'].includes(method)) return catalog.productSave(req, res, m[0]);
    if (method === 'DELETE') return catalog.productDelete(req, res, m[0]);
  }

  if (path === 'offers' && method === 'GET') return catalog.offersList(req, res, false);
  if (path === 'admin/offers' && method === 'GET') return catalog.offersList(req, res, true);
  if (path === 'admin/offers' && method === 'POST') return catalog.offerSave(req, res);
  m = match(path, /^admin\/offers\/(\d+)$/);
  if (m) {
    if (['POST', 'PUT', 'PATCH'].includes(method)) return catalog.offerSave(req, res, m[0]);
    if (method === 'DELETE') return catalog.offerDelete(req, res, m[0]);
  }

  if (path === 'admin/discounts' && method === 'GET') return catalog.discountsList(req, res);
  if (path === 'admin/discounts' && method === 'POST') return catalog.discountSave(req, res);
  m = match(path, /^admin\/discounts\/(\d+)$/);
  if (m) {
    if (['POST', 'PUT', 'PATCH'].includes(method)) return catalog.discountSave(req, res, m[0]);
    if (method === 'DELETE') return catalog.discountDelete(req, res, m[0]);
  }
  if (path === 'discounts/validate' && method === 'POST') return catalog.discountValidate(req, res);

  if (path === 'cart' && method === 'GET') return cart.cartList(req, res);
  if (path === 'cart' && method === 'POST') return cart.cartAdd(req, res);
  m = match(path, /^cart\/(\d+)$/);
  if (m) {
    if (['POST', 'PUT', 'PATCH'].includes(method)) return cart.cartUpdate(req, res, m[0]);
    if (method === 'DELETE') return cart.cartDelete(req, res, m[0]);
  }
  if (path === 'wishlist' && method === 'GET') return cart.wishlistList(req, res);
  if (path === 'wishlist' && method === 'POST') return cart.wishlistAdd(req, res);
  m = match(path, /^wishlist\/(\d+)$/);
  if (m && method === 'DELETE') return cart.wishlistDelete(req, res, m[0]);

  if (path === 'orders' && method === 'POST') return orders.orderCreate(req, res);
  if (path === 'orders/mine' && method === 'GET') return orders.myOrders(req, res);
  m = match(path, /^orders\/(\d+)\/whatsapp$/);
  if (m && method === 'POST') return orders.orderSendWhatsapp(req, res, m[0]);
  m = match(path, /^orders\/(\d+)\/pay$/);
  if (m && method === 'POST') return orders.orderPayOnline(req, res, m[0]);
  m = match(path, /^orders\/(\d+)$/);
  if (m && method === 'GET') return orders.orderGet(req, res, m[0]);

  if (path === 'admin/questions' && method === 'GET') return catalog.adminQuestions(req, res);
  m = match(path, /^admin\/questions\/(\d+)$/);
  if (m && ['POST', 'PUT', 'PATCH'].includes(method)) return catalog.adminQuestionAnswer(req, res, m[0]);
  if (path === 'admin/orders' && method === 'GET') return orders.ordersList(req, res);
  m = match(path, /^admin\/orders\/(\d+)\/whatsapp$/);
  if (m && method === 'POST') {
    await currentUser(req, 'admin');
    return orders.orderSendWhatsapp(req, res, m[0]);
  }
  m = match(path, /^admin\/orders\/(\d+)$/);
  if (m && method === 'GET') {
    await currentUser(req, 'admin');
    return orders.orderGet(req, res, m[0]);
  }
  if (m && ['POST', 'PUT', 'PATCH'].includes(method)) return orders.orderUpdateStatus(req, res, m[0]);

  if (path === 'admin/dashboard' && method === 'GET') return orders.dashboardStats(req, res);
  if (path === 'admin/reports/stock' && method === 'GET') return orders.reportStock(req, res);
  if (path === 'admin/reports/payments' && method === 'GET') return orders.reportPayments(req, res);
  if (path === 'admin/reports/orders' && method === 'GET') return orders.reportOrders(req, res);

  throw new HttpError('Not found', 404);
}
