<?php

function active_offers_map(): array
{
    $rows = db_query(
        "SELECT * FROM offers
         WHERE is_active = 1
           AND (start_date IS NULL OR start_date <= CURDATE())
           AND (end_date IS NULL OR end_date >= CURDATE())"
    )->fetchAll();

    $map = [];
    foreach ($rows as $row) {
        $map[(int) $row['product_id']] = $row;
    }
    return $map;
}

function apply_offer(array $product, ?array $offer): array
{
    $price = money($product['price']);
    $mrp = money($product['mrp'] ?? $price) ?: $price;
    $discount = 0.0;
    $label = null;

    if ($offer) {
        if ($offer['offer_type'] === 'percent') {
            $discount = money($price * ((float) $offer['offer_value'] / 100));
            $label = rtrim(rtrim(number_format((float) $offer['offer_value'], 2, '.', ''), '0'), '.') . '% OFF';
        } else {
            $discount = money($offer['offer_value']);
            $label = '₹' . number_format($discount, 0) . ' OFF';
        }
    }

    $selling = max(0, money($price - $discount));
    $pct = $mrp > 0 ? (int) round((($mrp - $selling) / $mrp) * 100) : 0;

    return [
        'mrp' => $mrp,
        'base_price' => $price,
        'selling_price' => $selling,
        'offer_discount' => $discount,
        'offer_label' => $label,
        'discount_pct' => max(0, $pct),
        'offer' => $offer ? [
            'id' => (int) $offer['id'],
            'title' => $offer['title'],
            'type' => $offer['offer_type'],
            'value' => money($offer['offer_value']),
        ] : null,
    ];
}

function product_images(int $productId): array
{
    $rows = db_query(
        'SELECT id, image_path, is_primary, sort_order FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order ASC, id ASC',
        [$productId]
    )->fetchAll();

    return array_map(static function ($row) {
        return [
            'id' => (int) $row['id'],
            'url' => image_url($row['image_path']),
            'path' => $row['image_path'],
            'is_primary' => (int) $row['is_primary'] === 1,
        ];
    }, $rows);
}

function shape_product(array $row, ?array $offer = null): array
{
    $pricing = apply_offer($row, $offer);
    $images = product_images((int) $row['id']);
    $primary = $images[0]['url'] ?? null;

    return [
        'id' => (int) $row['id'],
        'category_id' => (int) $row['category_id'],
        'category_name' => $row['category_name'] ?? null,
        'name' => $row['name'],
        'slug' => $row['slug'],
        'sku' => $row['sku'],
        'description' => $row['description'],
        'price' => $pricing['base_price'],
        'mrp' => $pricing['mrp'],
        'selling_price' => $pricing['selling_price'],
        'offer_discount' => $pricing['offer_discount'],
        'offer_label' => $pricing['offer_label'],
        'discount_pct' => $pricing['discount_pct'],
        'offer' => $pricing['offer'],
        'stock' => (int) $row['stock'],
        'min_stock' => (int) $row['min_stock'],
        'sizes' => parse_sizes($row['sizes'] ?? ''),
        'colors' => parse_colors($row['colors'] ?? ''),
        'brand' => $row['brand'],
        'material' => $row['material'],
        'gender' => $row['gender'],
        'is_active' => (int) $row['is_active'] === 1,
        'image' => $primary,
        'images' => $images,
        'created_at' => $row['created_at'] ?? null,
    ];
}

function calc_coupon(array $discount, float $subtotal, ?int $categoryId = null, ?array $user = null): array
{
    if ((int) $discount['is_active'] !== 1) {
        throw new RuntimeException('This coupon is not active');
    }
    $today = date('Y-m-d');
    if ($discount['start_date'] && $discount['start_date'] > $today) {
        throw new RuntimeException('This coupon is not valid yet');
    }
    if ($discount['end_date'] && $discount['end_date'] < $today) {
        throw new RuntimeException('This coupon has expired');
    }
    if ($discount['usage_limit'] !== null && (int) $discount['used_count'] >= (int) $discount['usage_limit']) {
        throw new RuntimeException('This coupon has been fully used');
    }
    if ($discount['category_id'] && $categoryId && (int) $discount['category_id'] !== $categoryId) {
        throw new RuntimeException('Coupon is not valid for this category');
    }
    if ($subtotal < money($discount['min_order'])) {
        throw new RuntimeException('Add items worth ₹' . number_format((float) $discount['min_order'], 0) . ' to use this coupon');
    }
    if ($user && (int) ($discount['first_order_only'] ?? 0) === 1 && customer_order_count((int) $user['id']) > 0) {
        throw new RuntimeException('This coupon is only for your first order');
    }
    if ($user && !empty($discount['per_user_limit'])) {
        $used = (int) db_query(
            'SELECT COUNT(*) FROM coupon_redemptions WHERE user_id = ? AND discount_id = ?',
            [$user['id'], $discount['id']]
        )->fetchColumn();
        if ($used >= (int) $discount['per_user_limit']) {
            throw new RuntimeException('You have already used this coupon');
        }
    }

    if ($discount['discount_type'] === 'percent') {
        $off = money($subtotal * ((float) $discount['discount_value'] / 100));
        if ($discount['max_discount'] !== null) {
            $off = min($off, money($discount['max_discount']));
        }
    } else {
        $off = money($discount['discount_value']);
    }

    $off = min($off, $subtotal);
    return [
        'code' => $discount['code'],
        'title' => $discount['title'],
        'type' => $discount['discount_type'],
        'value' => money($discount['discount_value']),
        'amount' => $off,
    ];
}
