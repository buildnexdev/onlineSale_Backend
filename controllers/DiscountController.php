<?php

function discounts_list(): void
{
    current_user('admin');
    $rows = db_query(
        'SELECT d.*, c.name AS category_name
         FROM discounts d
         LEFT JOIN categories c ON c.id = d.category_id
         ORDER BY d.id DESC'
    )->fetchAll();
    json_ok(array_map(static function ($row) {
        $row['id'] = (int) $row['id'];
        $row['is_active'] = (int) $row['is_active'] === 1;
        $row['discount_value'] = money($row['discount_value']);
        $row['min_order'] = money($row['min_order']);
        return $row;
    }, $rows));
}

function discount_save(?int $id = null): void
{
    current_user('admin');
    $code = strtoupper(trim((string) input('code', '')));
    $type = input('discount_type', 'percent');
    $value = money(input('discount_value', 0));

    if ($code === '' || $value <= 0) {
        json_error('Coupon code and value are required');
    }
    if (!in_array($type, ['percent', 'amount'], true)) {
        json_error('Discount type must be percent or amount');
    }

    $exists = db_query(
        'SELECT id FROM discounts WHERE code = ?' . ($id ? ' AND id <> ?' : ''),
        $id ? [$code, $id] : [$code]
    )->fetch();
    if ($exists) {
        json_error('This coupon code already exists');
    }

    $payload = [
        $code,
        trim((string) input('title', '')) ?: $code,
        $type,
        $value,
        money(input('min_order', 0)),
        input('max_discount') !== null && input('max_discount') !== '' ? money(input('max_discount')) : null,
        input('category_id') ? (int) input('category_id') : null,
        input('usage_limit') !== null && input('usage_limit') !== '' ? (int) input('usage_limit') : null,
        input('start_date') ?: null,
        input('end_date') ?: null,
        (int) (input('is_active', 1) ? 1 : 0),
    ];

    if ($id) {
        $payload[] = $id;
        db_query(
            'UPDATE discounts SET code=?, title=?, discount_type=?, discount_value=?, min_order=?, max_discount=?, category_id=?, usage_limit=?, start_date=?, end_date=?, is_active=? WHERE id=?',
            $payload
        );
    } else {
        db_query(
            'INSERT INTO discounts (code, title, discount_type, discount_value, min_order, max_discount, category_id, usage_limit, start_date, end_date, is_active)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            $payload
        );
        $id = (int) db()->lastInsertId();
    }

    json_ok(db_query('SELECT * FROM discounts WHERE id = ?', [$id])->fetch());
}

function discount_delete(int $id): void
{
    current_user('admin');
    db_query('DELETE FROM discounts WHERE id = ?', [$id]);
    json_ok(['deleted' => true]);
}

function discount_validate(): void
{
    $code = strtoupper(trim((string) input('code', '')));
    $subtotal = money(input('subtotal', 0));
    $categoryId = input('category_id') ? (int) input('category_id') : null;
    if ($code === '') {
        json_error('Coupon code is required');
    }
    $row = db_query('SELECT * FROM discounts WHERE code = ?', [$code])->fetch();
    if (!$row) {
        json_error('Coupon not found');
    }
    try {
        json_ok(calc_coupon($row, $subtotal, $categoryId, optional_user()));
    } catch (RuntimeException $e) {
        json_error($e->getMessage());
    }
}
