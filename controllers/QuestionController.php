<?php

function shape_question(array $row, ?int $viewerId = null): array
{
    return [
        'id' => (int) $row['id'],
        'product_id' => (int) $row['product_id'],
        'question' => $row['question'],
        'answer' => $row['answer'],
        'asked_by' => $row['asked_by'] ?? $row['name'] ?? 'Customer',
        'created_at' => $row['created_at'],
        'answered_at' => $row['answered_at'],
        'mine' => $viewerId && (int) $row['user_id'] === $viewerId,
    ];
}

function questions_list(int $productId): void
{
    $viewer = optional_user();
    $viewerId = $viewer ? (int) $viewer['id'] : null;
    $sql = 'SELECT q.*, u.name AS asked_by
            FROM product_questions q
            JOIN users u ON u.id = q.user_id
            WHERE q.product_id = ?';
    $params = [$productId];
    if ($viewerId) {
        $sql .= ' AND (q.answer IS NOT NULL OR q.user_id = ?)';
        $params[] = $viewerId;
    } else {
        $sql .= ' AND q.answer IS NOT NULL';
    }
    $sql .= ' ORDER BY q.id DESC';
    $rows = db_query($sql, $params)->fetchAll();
    json_ok(array_map(static fn($row) => shape_question($row, $viewerId), $rows));
}

function question_ask(int $productId): void
{
    $user = shop_user();
    $q = trim((string) input('question', ''));
    if (strlen($q) < 8) {
        json_error('Please write a bit more in your question');
    }
    $product = db_query('SELECT id FROM products WHERE id = ? AND is_active = 1', [$productId])->fetch();
    if (!$product) {
        json_error('Product not found', 404);
    }
    db_query(
        'INSERT INTO product_questions (product_id, user_id, question) VALUES (?,?,?)',
        [$productId, $user['id'], $q]
    );
    questions_list($productId);
}

function admin_questions(): void
{
    current_user('admin');
    $open = input('open');
    $sql = 'SELECT q.*, u.name AS asked_by, p.name AS product_name
            FROM product_questions q
            JOIN users u ON u.id = q.user_id
            JOIN products p ON p.id = q.product_id';
    $params = [];
    if ($open) {
        $sql .= ' WHERE q.answer IS NULL';
    }
    $sql .= ' ORDER BY q.id DESC';
    $rows = db_query($sql, $params)->fetchAll();
    json_ok(array_map(static function ($row) {
        $item = shape_question($row);
        $item['product_name'] = $row['product_name'];
        return $item;
    }, $rows));
}

function admin_question_answer(int $id): void
{
    $admin = current_user('admin');
    $answer = trim((string) input('answer', ''));
    if ($answer === '') {
        json_error('Answer is required');
    }
    $row = db_query('SELECT id FROM product_questions WHERE id = ?', [$id])->fetch();
    if (!$row) {
        json_error('Question not found', 404);
    }
    db_query(
        'UPDATE product_questions SET answer = ?, answered_by = ?, answered_at = NOW() WHERE id = ?',
        [$answer, $admin['id'], $id]
    );
    json_ok(['answered' => true]);
}
