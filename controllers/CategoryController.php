<?php

function categories_list(bool $admin = false): void
{
    $sql = 'SELECT c.*,
            (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id' . ($admin ? '' : ' AND p.is_active = 1') . ') AS product_count
            FROM categories c';
    $params = [];
    if (!$admin) {
        $sql .= ' WHERE c.is_active = 1';
    }
    $sql .= ' ORDER BY c.sort_order ASC, c.name ASC';
    $rows = db_query($sql, $params)->fetchAll();
    $data = array_map(static function ($row) {
        $row['id'] = (int) $row['id'];
        $row['product_count'] = (int) $row['product_count'];
        $row['is_active'] = (int) $row['is_active'] === 1;
        $row['image_url'] = image_url($row['image']);
        return $row;
    }, $rows);
    json_ok($data);
}

function category_save(?int $id = null): void
{
    current_user('admin');
    $name = trim((string) input('name', ''));
    if ($name === '') {
        json_error('Category name is required');
    }

    $description = trim((string) input('description', ''));
    $sort = (int) input('sort_order', 0);
    $active = (int) (input('is_active', 1) ? 1 : 0);
    $slug = unique_slug(db(), 'categories', (string) input('slug', $name), $id);

    $image = null;
    if (!empty($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        $image = save_uploaded_file($_FILES['image'], 'categories');
    } elseif (input('image_url')) {
        $image = (string) input('image_url');
    }

    if ($id) {
        $fields = ['name = ?', 'slug = ?', 'description = ?', 'sort_order = ?', 'is_active = ?'];
        $params = [$name, $slug, $description, $sort, $active];
        if ($image) {
            $fields[] = 'image = ?';
            $params[] = $image;
        }
        $params[] = $id;
        db_query('UPDATE categories SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);
    } else {
        db_query(
            'INSERT INTO categories (name, slug, description, image, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?)',
            [$name, $slug, $description, $image, $sort, $active]
        );
        $id = (int) db()->lastInsertId();
    }

    $row = db_query('SELECT * FROM categories WHERE id = ?', [$id])->fetch();
    $row['image_url'] = image_url($row['image']);
    json_ok($row, $id ? 200 : 201);
}

function category_delete(int $id): void
{
    current_user('admin');
    $count = (int) db_query('SELECT COUNT(*) FROM products WHERE category_id = ?', [$id])->fetchColumn();
    if ($count > 0) {
        json_error('Move or delete products in this category first');
    }
    db_query('DELETE FROM categories WHERE id = ?', [$id]);
    json_ok(['deleted' => true]);
}
