<?php

function shop_user(): array
{
    $user = current_user();
    if ($user['role'] === 'admin') {
        json_error('Use a customer account on the shop', 403);
    }
    return $user;
}

function cart_rows(int $userId): array
{
    $rows = db_query(
        'SELECT p.*, c.name AS category_name,
                ci.id AS cart_item_id, ci.product_id, ci.size, ci.color, ci.qty
         FROM cart_items ci
         JOIN products p ON p.id = ci.product_id
         JOIN categories c ON c.id = p.category_id
         WHERE ci.user_id = ?
         ORDER BY ci.id DESC',
        [$userId]
    )->fetchAll();
    $offers = active_offers_map();
    $out = [];
    foreach ($rows as $row) {
        $product = shape_product($row, $offers[(int) $row['product_id']] ?? null);
        $qty = (int) $row['qty'];
        $out[] = [
            'id' => (int) $row['cart_item_id'],
            'product_id' => (int) $row['product_id'],
            'name' => $product['name'],
            'image' => $product['image'],
            'size' => $row['size'],
            'color' => $row['color'],
            'qty' => $qty,
            'price' => $product['selling_price'],
            'mrp' => $product['mrp'],
            'line_total' => money($product['selling_price'] * $qty),
            'stock' => $product['stock'],
        ];
    }
    return $out;
}

function cart_list(): void
{
    $user = shop_user();
    json_ok(cart_rows((int) $user['id']));
}

function cart_add(): void
{
    $user = shop_user();
    $productId = (int) input('product_id', 0);
    $qty = max(1, (int) input('qty', 1));
    $size = trim((string) input('size', ''));
    $color = trim((string) input('color', ''));

    $product = db_query('SELECT id, stock, is_active FROM products WHERE id = ?', [$productId])->fetch();
    if (!$product || !(int) $product['is_active']) {
        json_error('Product not found', 404);
    }
    if ((int) $product['stock'] < 1) {
        json_error('This product is out of stock');
    }

    $existing = db_query(
        'SELECT id, qty FROM cart_items WHERE user_id = ? AND product_id = ? AND size = ? AND color = ? LIMIT 1',
        [$user['id'], $productId, $size, $color]
    )->fetch();

    if ($existing) {
        $next = (int) $existing['qty'] + $qty;
        if ($next > (int) $product['stock']) {
            json_error('Not enough stock for this quantity');
        }
        db_query('UPDATE cart_items SET qty = ? WHERE id = ?', [$next, $existing['id']]);
    } else {
        if ($qty > (int) $product['stock']) {
            json_error('Not enough stock for this quantity');
        }
        db_query(
            'INSERT INTO cart_items (user_id, product_id, size, color, qty) VALUES (?, ?, ?, ?, ?)',
            [$user['id'], $productId, $size, $color, $qty]
        );
    }

    json_ok(cart_rows((int) $user['id']));
}

function cart_update(int $id): void
{
    $user = shop_user();
    $item = db_query('SELECT * FROM cart_items WHERE id = ? AND user_id = ?', [$id, $user['id']])->fetch();
    if (!$item) {
        json_error('Cart item not found', 404);
    }
    $qty = (int) input('qty', 0);
    if ($qty < 1) {
        db_query('DELETE FROM cart_items WHERE id = ?', [$id]);
    } else {
        db_query('UPDATE cart_items SET qty = ? WHERE id = ?', [$qty, $id]);
    }
    json_ok(cart_rows((int) $user['id']));
}

function cart_delete(int $id): void
{
    $user = shop_user();
    db_query('DELETE FROM cart_items WHERE id = ? AND user_id = ?', [$id, $user['id']]);
    json_ok(cart_rows((int) $user['id']));
}

function wishlist_ids(int $userId): array
{
    $rows = db_query('SELECT product_id FROM wishlist_items WHERE user_id = ?', [$userId])->fetchAll();
    return array_map(static fn($row) => (int) $row['product_id'], $rows);
}

function wishlist_list(): void
{
    $user = shop_user();
    $ids = wishlist_ids((int) $user['id']);
    if (!$ids) {
        json_ok(['ids' => [], 'products' => []]);
    }
    $rows = db_query(
        'SELECT p.*, c.name AS category_name
         FROM wishlist_items w
         JOIN products p ON p.id = w.product_id
         JOIN categories c ON c.id = p.category_id
         WHERE w.user_id = ?
         ORDER BY w.id DESC',
        [(int) $user['id']]
    )->fetchAll();
    $offers = active_offers_map();
    $products = array_map(static fn($row) => shape_product($row, $offers[(int) $row['id']] ?? null), $rows);
    json_ok(['ids' => $ids, 'products' => $products]);
}

function wishlist_add(): void
{
    $user = shop_user();
    $productId = (int) input('product_id', 0);
    $product = db_query('SELECT id FROM products WHERE id = ? AND is_active = 1', [$productId])->fetch();
    if (!$product) {
        json_error('Product not found', 404);
    }
    db_query(
        'INSERT IGNORE INTO wishlist_items (user_id, product_id) VALUES (?, ?)',
        [$user['id'], $productId]
    );
    json_ok(['ids' => wishlist_ids((int) $user['id'])]);
}

function wishlist_delete(int $productId): void
{
    $user = shop_user();
    db_query('DELETE FROM wishlist_items WHERE user_id = ? AND product_id = ?', [$user['id'], $productId]);
    json_ok(['ids' => wishlist_ids((int) $user['id'])]);
}
