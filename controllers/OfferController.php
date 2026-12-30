<?php

function offers_list(bool $admin = false): void
{
    $sql = 'SELECT o.*, p.name AS product_name, p.price, p.mrp, p.category_id, c.name AS category_name
            FROM offers o
            JOIN products p ON p.id = o.product_id
            JOIN categories c ON c.id = p.category_id';
    $params = [];
    if (!$admin) {
        $sql .= ' WHERE o.is_active = 1
                    AND (o.start_date IS NULL OR o.start_date <= CURDATE())
                    AND (o.end_date IS NULL OR o.end_date >= CURDATE())
                    AND p.is_active = 1';
    }
    $category = input('category_id');
    if ($category) {
        $sql .= ($admin ? ' WHERE' : ' AND') . ' p.category_id = ?';
        $params[] = (int) $category;
    }
    $sql .= ' ORDER BY o.id DESC';
    $rows = db_query($sql, $params)->fetchAll();

    $data = [];
    foreach ($rows as $row) {
        $pricing = apply_offer($row, $row);
        $images = product_images((int) $row['product_id']);
        $data[] = [
            'id' => (int) $row['id'],
            'product_id' => (int) $row['product_id'],
            'category_id' => (int) $row['category_id'],
            'category_name' => $row['category_name'],
            'product_name' => $row['product_name'],
            'title' => $row['title'],
            'offer_type' => $row['offer_type'],
            'offer_value' => money($row['offer_value']),
            'start_date' => $row['start_date'],
            'end_date' => $row['end_date'],
            'is_active' => (int) $row['is_active'] === 1,
            'price' => money($row['price']),
            'selling_price' => $pricing['selling_price'],
            'offer_label' => $pricing['offer_label'],
            'image' => $images[0]['url'] ?? null,
        ];
    }
    json_ok($data);
}

function offer_save(?int $id = null): void
{
    current_user('admin');
    $productId = (int) input('product_id', 0);
    $type = input('offer_type', 'percent');
    $value = money(input('offer_value', 0));

    if (!$productId || $value <= 0) {
        json_error('Product and offer value are required');
    }
    if (!in_array($type, ['percent', 'amount'], true)) {
        json_error('Offer type must be percent or amount');
    }
    if ($type === 'percent' && $value > 90) {
        json_error('Percent offer cannot exceed 90%');
    }

    $product = db_query('SELECT id, category_id FROM products WHERE id = ?', [$productId])->fetch();
    if (!$product) {
        json_error('Product not found');
    }

    $payload = [
        $productId,
        (int) $product['category_id'],
        trim((string) input('title', '')) ?: null,
        $type,
        $value,
        input('start_date') ?: null,
        input('end_date') ?: null,
        (int) (input('is_active', 1) ? 1 : 0),
    ];

    $existing = db_query('SELECT id FROM offers WHERE product_id = ?', [$productId])->fetch();
    if ($existing && (!$id || (int) $existing['id'] !== $id)) {
        $id = (int) $existing['id'];
    }

    if ($id) {
        $payload[] = $id;
        db_query(
            'UPDATE offers SET product_id=?, category_id=?, title=?, offer_type=?, offer_value=?, start_date=?, end_date=?, is_active=? WHERE id=?',
            $payload
        );
    } else {
        db_query(
            'INSERT INTO offers (product_id, category_id, title, offer_type, offer_value, start_date, end_date, is_active)
             VALUES (?,?,?,?,?,?,?,?)',
            $payload
        );
        $id = (int) db()->lastInsertId();
    }

    json_ok(db_query('SELECT * FROM offers WHERE id = ?', [$id])->fetch());
}

function offer_delete(int $id): void
{
    current_user('admin');
    db_query('DELETE FROM offers WHERE id = ?', [$id]);
    json_ok(['deleted' => true]);
}
