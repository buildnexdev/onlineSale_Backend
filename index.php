<?php

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/controllers/AuthController.php';
require __DIR__ . '/controllers/CategoryController.php';
require __DIR__ . '/controllers/ProductController.php';
require __DIR__ . '/controllers/OfferController.php';
require __DIR__ . '/controllers/DiscountController.php';
require __DIR__ . '/controllers/OrderController.php';
require __DIR__ . '/controllers/ReportController.php';
require __DIR__ . '/controllers/CartController.php';
require __DIR__ . '/controllers/RewardsController.php';
require __DIR__ . '/controllers/QuestionController.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = request_path();

try {
    route_request($method, $path);
    json_error('Not found', 404);
} catch (Throwable $e) {
    json_error($e->getMessage(), 500);
}

function route_request(string $method, string $path): void
{
    if ($path === '' || $path === 'health') {
        json_ok(['name' => shop_name() . ' API', 'ok' => true, 'whatsapp' => enquiry_whatsapp_links()]);
    }

    if ($path === 'auth/login' && $method === 'POST') {
        auth_login();
    }
    if ($path === 'auth/register' && $method === 'POST') {
        auth_register();
    }
    if ($path === 'auth/me' && $method === 'GET') {
        auth_me();
    }
    if ($path === 'auth/logout' && $method === 'POST') {
        auth_logout();
    }
    if ($path === 'auth/captcha' && $method === 'GET') {
        auth_captcha();
    }
    if ($path === 'auth/forgot' && $method === 'POST') {
        auth_forgot();
    }
    if ($path === 'auth/reset' && $method === 'POST') {
        auth_reset();
    }
    if ($path === 'profile' && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        profile_update();
    }
    if ($path === 'profile/password' && $method === 'POST') {
        password_change();
    }
    if ($path === 'profile/settings' && $method === 'POST') {
        settings_update();
    }
    if ($path === 'wallet' && $method === 'GET') {
        rewards_me();
    }
    if ($path === 'refer' && $method === 'GET') {
        refer_info();
    }

    if ($path === 'shop/info' && $method === 'GET') {
        shop_public_info();
    }

    if ($path === 'categories' && $method === 'GET') {
        categories_list(false);
    }
    if ($path === 'admin/categories' && $method === 'GET') {
        current_user('admin');
        categories_list(true);
    }
    if ($path === 'admin/categories' && $method === 'POST') {
        category_save();
    }
    if (preg_match('#^admin/categories/(\d+)$#', $path, $m)) {
        $id = (int) $m[1];
        if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
            category_save($id);
        }
        if ($method === 'DELETE') {
            category_delete($id);
        }
    }

    if ($path === 'products' && $method === 'GET') {
        products_list(false);
    }
    if (preg_match('#^products/(\d+)$#', $path, $m) && $method === 'GET') {
        product_get((int) $m[1]);
    }
    if (preg_match('#^products/(\d+)/questions$#', $path, $m) && $method === 'GET') {
        questions_list((int) $m[1]);
    }
    if (preg_match('#^products/(\d+)/questions$#', $path, $m) && $method === 'POST') {
        question_ask((int) $m[1]);
    }
    if ($path === 'admin/products' && $method === 'GET') {
        current_user('admin');
        products_list(true);
    }
    if ($path === 'admin/products' && $method === 'POST') {
        product_save();
    }
    if (preg_match('#^admin/products/(\d+)/images/(\d+)$#', $path, $m) && $method === 'DELETE') {
        product_image_delete((int) $m[1], (int) $m[2]);
    }
    if (preg_match('#^admin/products/(\d+)$#', $path, $m)) {
        $id = (int) $m[1];
        if ($method === 'GET') {
            current_user('admin');
            product_get($id);
        }
        if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
            product_save($id);
        }
        if ($method === 'DELETE') {
            product_delete($id);
        }
    }

    if ($path === 'offers' && $method === 'GET') {
        offers_list(false);
    }
    if ($path === 'admin/offers' && $method === 'GET') {
        current_user('admin');
        offers_list(true);
    }
    if ($path === 'admin/offers' && $method === 'POST') {
        offer_save();
    }
    if (preg_match('#^admin/offers/(\d+)$#', $path, $m)) {
        $id = (int) $m[1];
        if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
            offer_save($id);
        }
        if ($method === 'DELETE') {
            offer_delete($id);
        }
    }

    if ($path === 'admin/discounts' && $method === 'GET') {
        discounts_list();
    }
    if ($path === 'admin/discounts' && $method === 'POST') {
        discount_save();
    }
    if (preg_match('#^admin/discounts/(\d+)$#', $path, $m)) {
        $id = (int) $m[1];
        if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
            discount_save($id);
        }
        if ($method === 'DELETE') {
            discount_delete($id);
        }
    }
    if ($path === 'discounts/validate' && $method === 'POST') {
        discount_validate();
    }

    if ($path === 'cart' && $method === 'GET') {
        cart_list();
    }
    if ($path === 'cart' && $method === 'POST') {
        cart_add();
    }
    if (preg_match('#^cart/(\d+)$#', $path, $m)) {
        $id = (int) $m[1];
        if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            cart_update($id);
        }
        if ($method === 'DELETE') {
            cart_delete($id);
        }
    }
    if ($path === 'wishlist' && $method === 'GET') {
        wishlist_list();
    }
    if ($path === 'wishlist' && $method === 'POST') {
        wishlist_add();
    }
    if (preg_match('#^wishlist/(\d+)$#', $path, $m) && $method === 'DELETE') {
        wishlist_delete((int) $m[1]);
    }

    if ($path === 'orders' && $method === 'POST') {
        order_create();
    }
    if ($path === 'orders/mine' && $method === 'GET') {
        my_orders();
    }
    if (preg_match('#^orders/(\d+)/whatsapp$#', $path, $m) && $method === 'POST') {
        order_send_whatsapp((int) $m[1]);
    }
    if (preg_match('#^orders/(\d+)/pay$#', $path, $m) && $method === 'POST') {
        order_pay_online((int) $m[1]);
    }
    if (preg_match('#^orders/(\d+)$#', $path, $m) && $method === 'GET') {
        order_get((int) $m[1]);
    }
    if ($path === 'admin/questions' && $method === 'GET') {
        admin_questions();
    }
    if (preg_match('#^admin/questions/(\d+)$#', $path, $m) && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        admin_question_answer((int) $m[1]);
    }
    if ($path === 'admin/orders' && $method === 'GET') {
        orders_list();
    }
    if (preg_match('#^admin/orders/(\d+)/whatsapp$#', $path, $m) && $method === 'POST') {
        current_user('admin');
        order_send_whatsapp((int) $m[1]);
    }
    if (preg_match('#^admin/orders/(\d+)$#', $path, $m) && $method === 'GET') {
        current_user('admin');
        order_get((int) $m[1]);
    }
    if (preg_match('#^admin/orders/(\d+)$#', $path, $m) && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        order_update_status((int) $m[1]);
    }

    if ($path === 'admin/dashboard' && $method === 'GET') {
        dashboard_stats();
    }
    if ($path === 'admin/reports/stock' && $method === 'GET') {
        report_stock();
    }
    if ($path === 'admin/reports/payments' && $method === 'GET') {
        report_payments();
    }
    if ($path === 'admin/reports/orders' && $method === 'GET') {
        report_orders();
    }
}
