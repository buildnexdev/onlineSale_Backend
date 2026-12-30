<?php

function products_query(bool $admin = false): array
{
    $where = [];
    $params = [];

    if (!$admin) {
        $where[] = 'p.is_active = 1';
        $where[] = 'c.is_active = 1';
    }

    $category = input('category_id', input('category'));
    if ($category) {
        if (ctype_digit((string) $category)) {
            $where[] = 'p.category_id = ?';
            $params[] = (int) $category;
        } else {
            $where[] = 'c.slug = ?';
            $params[] = $category;
        }
    }

    $q = trim((string) input('q', ''));
    if ($q !== '') {
        $where[] = '(p.name LIKE ? OR p.description LIKE ? OR p.sku LIKE ? OR p.brand LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like);
    }

    $gender = input('gender');
    if ($gender) {
        $where[] = 'p.gender = ?';
        $params[] = $gender;
    }

    $size = input('size');
    if ($size) {
        $where[] = 'FIND_IN_SET(?, REPLACE(p.sizes, " ", ""))';
        $params[] = $size;
    }

    $color = input('color');
    if ($color) {
        $where[] = 'p.colors LIKE ?';
        $params[] = '%' . $color . '%';
    }

    $sql = 'SELECT p.*, c.name AS category_name
            FROM products p
            JOIN categories c ON c.id = p.category_id';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sort = (string) input('sort', 'newest');
    switch ($sort) {
        case 'price_asc':
            $sql .= ' ORDER BY p.price ASC';
            break;
        case 'price_desc':
            $sql .= ' ORDER BY p.price DESC';
            break;
        case 'name':
            $sql .= ' ORDER BY p.name ASC';
            break;
        default:
            $sql .= ' ORDER BY p.id DESC';
    }

    $rows = db_query($sql, $params)->fetchAll();
    $offers = active_offers_map();
    $out = [];
    $min = input('min_price');
    $max = input('max_price');
    $hasOffer = input('has_offer');

    foreach ($rows as $row) {
        $item = shape_product($row, $offers[(int) $row['id']] ?? null);
        if ($min !== null && $min !== '' && $item['selling_price'] < (float) $min) {
            continue;
        }
        if ($max !== null && $max !== '' && $item['selling_price'] > (float) $max) {
            continue;
        }
        if ($hasOffer && !$item['offer']) {
            continue;
        }
        $out[] = $item;
    }

    if ($sort === 'discount') {
        usort($out, static fn($a, $b) => $b['discount_pct'] <=> $a['discount_pct']);
    }

    return $out;
}

function products_list(bool $admin = false): void
{
    json_ok(products_query($admin));
}

function product_get(int $id): void
{
    $row = db_query(
        'SELECT p.*, c.name AS category_name FROM products p JOIN categories c ON c.id = p.category_id WHERE p.id = ?',
        [$id]
    )->fetch();
    if (!$row) {
        json_error('Product not found', 404);
    }
    $offers = active_offers_map();
    json_ok(shape_product($row, $offers[$id] ?? null));
}

function product_save(?int $id = null): void
{
    current_user('admin');
    $name = trim((string) input('name', ''));
    $categoryId = (int) input('category_id', 0);
    $price = money(input('price', 0));

    if ($name === '' || !$categoryId || $price <= 0) {
        json_error('Name, category and price are required');
    }

    $cat = db_query('SELECT id FROM categories WHERE id = ?', [$categoryId])->fetch();
    if (!$cat) {
        json_error('Category not found');
    }

    $sku = trim((string) input('sku', ''));
    if ($sku === '') {
        $sku = 'BNX-' . strtoupper(substr(slugify($name), 0, 8)) . '-' . random_int(100, 999);
    }
    $existsSku = db_query(
        'SELECT id FROM products WHERE sku = ?' . ($id ? ' AND id <> ?' : ''),
        $id ? [$sku, $id] : [$sku]
    )->fetch();
    if ($existsSku) {
        json_error('SKU already exists');
    }

    $slug = unique_slug(db(), 'products', (string) input('slug', $name), $id);
    $sizes = parse_sizes(input('sizes', ''));
    $colors = parse_colors(input('colors', ''));
    $data = [
        $categoryId,
        $name,
        $slug,
        $sku,
        trim((string) input('description', '')),
        $price,
        money(input('mrp', $price)),
        (int) input('stock', 0),
        (int) input('min_stock', 5),
        implode(',', $sizes),
        json_encode($colors, JSON_UNESCAPED_UNICODE),
        trim((string) input('brand', "Viji's Shop")) ?: "Viji's Shop",
        trim((string) input('material', '')) ?: null,
        input('gender', 'unisex') ?: 'unisex',
        (int) (input('is_active', 1) ? 1 : 0),
    ];

    if ($id) {
        $data[] = $id;
        db_query(
            'UPDATE products SET category_id=?, name=?, slug=?, sku=?, description=?, price=?, mrp=?, stock=?, min_stock=?, sizes=?, colors=?, brand=?, material=?, gender=?, is_active=? WHERE id=?',
            $data
        );
    } else {
        db_query(
            'INSERT INTO products (category_id, name, slug, sku, description, price, mrp, stock, min_stock, sizes, colors, brand, material, gender, is_active)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            $data
        );
        $id = (int) db()->lastInsertId();
    }

    $files = [];
    if (!empty($_FILES['images'])) {
        $list = $_FILES['images'];
        if (is_array($list['name'])) {
            foreach ($list['name'] as $i => $n) {
                $files[] = [
                    'name' => $n,
                    'type' => $list['type'][$i],
                    'tmp_name' => $list['tmp_name'][$i],
                    'error' => $list['error'][$i],
                    'size' => $list['size'][$i],
                ];
            }
        } else {
            $files[] = $list;
        }
    }
    if (!empty($_FILES['image'])) {
        $files[] = $_FILES['image'];
    }

    $existingCount = (int) db_query('SELECT COUNT(*) FROM product_images WHERE product_id = ?', [$id])->fetchColumn();
    foreach ($files as $i => $file) {
        $path = save_uploaded_file($file, 'products');
        if ($path) {
            $primary = $existingCount === 0 && $i === 0 ? 1 : 0;
            db_query(
                'INSERT INTO product_images (product_id, image_path, is_primary, sort_order) VALUES (?, ?, ?, ?)',
                [$id, $path, $primary, $existingCount + $i]
            );
        }
    }

    $imageUrl = trim((string) input('image_url', ''));
    if ($imageUrl !== '') {
        $primary = $existingCount === 0 ? 1 : 0;
        db_query(
            'INSERT INTO product_images (product_id, image_path, is_primary, sort_order) VALUES (?, ?, ?, 0)',
            [$id, $imageUrl, $primary]
        );
    }

    product_get($id);
}

function product_delete(int $id): void
{
    current_user('admin');
    db_query('DELETE FROM products WHERE id = ?', [$id]);
    json_ok(['deleted' => true]);
}

function product_image_delete(int $productId, int $imageId): void
{
    current_user('admin');
    $row = db_query(
        'SELECT image_path FROM product_images WHERE id = ? AND product_id = ?',
        [$imageId, $productId]
    )->fetch();
    if ($row) {
        delete_uploaded_file($row['image_path'] ?? null);
    }
    db_query('DELETE FROM product_images WHERE id = ? AND product_id = ?', [$imageId, $productId]);
    json_ok(['deleted' => true]);
}
