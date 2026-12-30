<?php

function dashboard_stats(): void
{
    current_user('admin');
    $products = (int) db_query('SELECT COUNT(*) FROM products')->fetchColumn();
    $categories = (int) db_query('SELECT COUNT(*) FROM categories')->fetchColumn();
    $orders = (int) db_query('SELECT COUNT(*) FROM orders')->fetchColumn();
    $revenue = money(db_query("SELECT COALESCE(SUM(total),0) FROM orders WHERE order_status <> 'cancelled' AND payment_status = 'paid'")->fetchColumn());
    $pendingPay = money(db_query("SELECT COALESCE(SUM(total),0) FROM orders WHERE payment_status = 'pending' AND order_status <> 'cancelled'")->fetchColumn());
    $lowStock = (int) db_query('SELECT COUNT(*) FROM products WHERE stock <= min_stock')->fetchColumn();
    $today = (int) db_query('SELECT COUNT(*) FROM orders WHERE DATE(created_at) = CURDATE()')->fetchColumn();

    json_ok([
        'products' => $products,
        'categories' => $categories,
        'orders' => $orders,
        'today_orders' => $today,
        'revenue' => $revenue,
        'pending_payments' => $pendingPay,
        'low_stock' => $lowStock,
    ]);
}

function report_stock(): void
{
    current_user('admin');
    $rows = db_query(
        'SELECT p.id, p.name, p.sku, p.stock, p.min_stock, p.price, c.name AS category_name,
                CASE
                  WHEN p.stock <= 0 THEN "out"
                  WHEN p.stock <= p.min_stock THEN "low"
                  ELSE "ok"
                END AS stock_status
         FROM products p
         JOIN categories c ON c.id = p.category_id
         ORDER BY p.stock ASC, p.name ASC'
    )->fetchAll();
    json_ok($rows);
}

function report_payments(): void
{
    current_user('admin');
    $from = input('from') ?: date('Y-m-01');
    $to = input('to') ?: date('Y-m-d');

    $rows = db_query(
        'SELECT p.id, p.method, p.amount, p.status, p.txn_id, p.paid_at, p.created_at,
                o.order_no, o.customer_name, o.payment_method
         FROM payments p
         JOIN orders o ON o.id = p.order_id
         WHERE DATE(p.created_at) BETWEEN ? AND ?
         ORDER BY p.id DESC',
        [$from, $to]
    )->fetchAll();

    $summary = db_query(
        'SELECT method, status, COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total
         FROM payments
         WHERE DATE(created_at) BETWEEN ? AND ?
         GROUP BY method, status',
        [$from, $to]
    )->fetchAll();

    json_ok(['from' => $from, 'to' => $to, 'summary' => $summary, 'rows' => $rows]);
}

function report_orders(): void
{
    current_user('admin');
    $from = input('from') ?: date('Y-m-01');
    $to = input('to') ?: date('Y-m-d');

    $rows = db_query(
        'SELECT id, order_no, customer_name, customer_phone, total, payment_method, payment_status, order_status, created_at
         FROM orders
         WHERE DATE(created_at) BETWEEN ? AND ?
         ORDER BY id DESC',
        [$from, $to]
    )->fetchAll();

    $summary = db_query(
        'SELECT order_status, COUNT(*) AS cnt, COALESCE(SUM(total),0) AS total
         FROM orders
         WHERE DATE(created_at) BETWEEN ? AND ?
         GROUP BY order_status',
        [$from, $to]
    )->fetchAll();

    json_ok(['from' => $from, 'to' => $to, 'summary' => $summary, 'rows' => $rows]);
}
