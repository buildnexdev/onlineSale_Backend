<?php

function next_order_no(): string
{
    $n = (int) db_query('SELECT COUNT(*) FROM orders')->fetchColumn() + 1;
    return 'VJS' . date('ymd') . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
}

function orders_list(): void
{
    $admin = current_user('admin');
    $sql = 'SELECT * FROM orders WHERE 1=1';
    $params = [];
    $status = input('status');
    if ($status) {
        $sql .= ' AND order_status = ?';
        $params[] = $status;
    }
    $pay = input('payment_status');
    if ($pay) {
        $sql .= ' AND payment_status = ?';
        $params[] = $pay;
    }
    $q = trim((string) input('q', ''));
    if ($q !== '') {
        $sql .= ' AND (order_no LIKE ? OR customer_name LIKE ? OR customer_phone LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }
    $sql .= ' ORDER BY id DESC';
    $rows = db_query($sql, $params)->fetchAll();
    json_ok(array_map('shape_order_row', $rows));
}

function shape_order_row(array $row): array
{
    $row['id'] = (int) $row['id'];
    $row['subtotal'] = money($row['subtotal']);
    $row['discount_amount'] = money($row['discount_amount']);
    $row['shipping_fee'] = money($row['shipping_fee']);
    $row['total'] = money($row['total']);
    $row['wallet_used'] = money($row['wallet_used'] ?? 0);
    $row['coins_earned'] = (int) ($row['coins_earned'] ?? 0);
    $row['birthday_offer'] = (int) ($row['birthday_offer'] ?? 0) === 1;
    $row['tracking'] = order_tracking($row);
    $row['needs_payment'] = ($row['payment_method'] === 'online' && ($row['payment_status'] ?? '') === 'pending');
    return $row;
}

function order_tracking(array $order): array
{
    $flow = [
        'placed' => 'Placed',
        'confirmed' => 'Confirmed',
        'packed' => 'Packed',
        'shipped' => 'Shipped',
        'delivered' => 'Delivered',
    ];
    $current = (string) ($order['order_status'] ?? 'placed');
    $keys = array_keys($flow);
    $idx = array_search($current, $keys, true);
    $steps = [];
    foreach ($flow as $key => $label) {
        $pos = array_search($key, $keys, true);
        $steps[] = [
            'key' => $key,
            'label' => $label,
            'done' => $current !== 'cancelled' && $idx !== false && $pos <= $idx,
            'current' => $current === $key,
        ];
    }
    return [
        'status' => $current,
        'cancelled' => $current === 'cancelled',
        'tracking_id' => $order['tracking_id'] ?? null,
        'tracking_note' => $order['tracking_note'] ?? null,
        'steps' => $steps,
    ];
}

function order_get(int $id): void
{
    $user = current_user();
    $row = db_query('SELECT * FROM orders WHERE id = ?', [$id])->fetch();
    if (!$row) {
        json_error('Order not found', 404);
    }
    if ($user['role'] !== 'admin' && (int) $row['customer_id'] !== (int) $user['id']) {
        json_error('Not allowed', 403);
    }
    $items = db_query('SELECT * FROM order_items WHERE order_id = ?', [$id])->fetchAll();
    $payments = db_query('SELECT * FROM payments WHERE order_id = ? ORDER BY id DESC', [$id])->fetchAll();
    $row = shape_order_row($row);
    $row['items'] = $items;
    $row['payments'] = $payments;
    $send = (bool) input('send_whatsapp', false);
    json_ok(attach_whatsapp_bill($row, $items, $send));
}

function order_create(): void
{
    $user = shop_user();
    $items = input('items', []);
    if (is_string($items)) {
        $items = json_decode($items, true) ?: [];
    }
    if (!is_array($items) || !$items) {
        json_error('Cart is empty');
    }

    $name = trim((string) input('customer_name', $user['name'] ?? ''));
    $phone = trim((string) input('customer_phone', $user['phone'] ?? ''));
    $email = trim((string) input('customer_email', $user['email'] ?? ''));
    $address = trim((string) input('address', ''));
    $city = trim((string) input('city', ''));
    $state = trim((string) input('state', ''));
    $pincode = trim((string) input('pincode', ''));
    $method = input('payment_method', 'cod');

    if ($name === '' || $phone === '' || $address === '' || $city === '' || $pincode === '') {
        json_error('Name, phone, address, city and pincode are required');
    }
    if ($method === 'upi' || $method === 'card') {
        $method = 'online';
    }
    if (!in_array($method, ['cod', 'online'], true)) {
        json_error('Choose Cash on delivery or Online payment');
    }

    $offers = active_offers_map();
    $lineItems = [];
    $subtotal = 0.0;

    db()->beginTransaction();
    try {
        foreach ($items as $item) {
            $pid = (int) ($item['product_id'] ?? $item['id'] ?? 0);
            $qty = max(1, (int) ($item['qty'] ?? $item['quantity'] ?? 1));
            $product = db_query(
                'SELECT p.*, c.name AS category_name FROM products p JOIN categories c ON c.id = p.category_id WHERE p.id = ? FOR UPDATE',
                [$pid]
            )->fetch();
            if (!$product || !(int) $product['is_active']) {
                throw new RuntimeException('One of the products is unavailable');
            }
            if ((int) $product['stock'] < $qty) {
                throw new RuntimeException($product['name'] . ' is low on stock');
            }
            $priced = shape_product($product, $offers[$pid] ?? null);
            $line = money($priced['selling_price'] * $qty);
            $subtotal += $line;
            $lineItems[] = [
                'product' => $product,
                'name' => $product['name'],
                'size' => $item['size'] ?? null,
                'color' => $item['color'] ?? null,
                'qty' => $qty,
                'price' => $priced['selling_price'],
                'line_total' => $line,
            ];
            db_query('UPDATE products SET stock = stock - ? WHERE id = ?', [$qty, $pid]);
        }

        $couponAmount = 0.0;
        $couponRow = null;
        $couponCode = strtoupper(trim((string) input('coupon_code', '')));
        $bdayFlag = input('use_birthday_offer', false);
        $wantBirthday = $couponCode === 'BIRTHDAY' || $bdayFlag === true || $bdayFlag === 1 || $bdayFlag === '1' || $bdayFlag === 'true' || $bdayFlag === 'on';
        if ($couponCode === 'BIRTHDAY') {
            $couponCode = '';
        }
        if ($couponCode !== '') {
            $couponRow = db_query('SELECT * FROM discounts WHERE code = ? FOR UPDATE', [$couponCode])->fetch();
            if (!$couponRow) {
                throw new RuntimeException('Coupon not found');
            }
            $applied = calc_coupon($couponRow, $subtotal, null, $user);
            $couponAmount = $applied['amount'];
            db_query('UPDATE discounts SET used_count = used_count + 1 WHERE id = ?', [$couponRow['id']]);
        }

        $birthdayAmount = 0.0;
        if ($wantBirthday) {
            $bday = calc_birthday_off($user, $subtotal);
            $birthdayAmount = $bday['amount'];
        }

        $discountAmount = money($couponAmount + $birthdayAmount);
        if ($discountAmount > $subtotal) {
            $discountAmount = $subtotal;
        }

        $shipping = $subtotal >= 499 ? 0 : 49;
        $payable = max(0, money($subtotal - $discountAmount + $shipping));

        $walletUsed = money(input('wallet_amount', 0));
        $walletLedgerId = 0;
        if ($walletUsed > 0) {
            $walletUsed = min($walletUsed, $payable, money($user['wallet_balance'] ?? 0));
            wallet_debit((int) $user['id'], $walletUsed, 'order', 'Used on order', null);
            $walletLedgerId = (int) db()->lastInsertId();
            $payable = money($payable - $walletUsed);
        } else {
            $walletUsed = 0.0;
        }

        $total = $payable;
        $payStatus = ($method === 'online' && $total > 0) ? 'pending' : ($method === 'cod' ? 'pending' : 'paid');
        if ($total <= 0) {
            $payStatus = 'paid';
        }
        $orderNo = next_order_no();
        $codes = [];
        if ($couponCode !== '') {
            $codes[] = $couponCode;
        }
        if ($birthdayAmount > 0) {
            $codes[] = 'BIRTHDAY';
        }
        $codeLabel = $codes ? implode('+', $codes) : null;

        db_query(
            'INSERT INTO orders (order_no, customer_id, customer_name, customer_email, customer_phone, address, city, state, pincode, subtotal, discount_amount, coupon_code, shipping_fee, total, payment_method, payment_status, order_status, notes, wallet_used, coins_earned, birthday_offer)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $orderNo,
                $user['id'],
                $name,
                $email ?: null,
                $phone,
                $address,
                $city,
                $state,
                $pincode,
                $subtotal,
                $discountAmount,
                $codeLabel,
                $shipping,
                $total,
                $method,
                $payStatus,
                'placed',
                input('notes') ?: null,
                $walletUsed,
                0,
                $birthdayAmount > 0 ? 1 : 0,
            ]
        );
        $orderId = (int) db()->lastInsertId();

        foreach ($lineItems as $line) {
            db_query(
                'INSERT INTO order_items (order_id, product_id, product_name, size, color, qty, price, line_total) VALUES (?,?,?,?,?,?,?,?)',
                [$orderId, $line['product']['id'], $line['name'], $line['size'], $line['color'], $line['qty'], $line['price'], $line['line_total']]
            );
        }

        $txn = $method === 'cod' ? null : strtoupper($method) . '-' . strtoupper(bin2hex(random_bytes(4)));
        db_query(
            'INSERT INTO payments (order_id, method, amount, status, txn_id, paid_at) VALUES (?,?,?,?,?,?)',
            [
                $orderId,
                $method,
                $total,
                $payStatus,
                $txn,
                $method === 'cod' ? null : date('Y-m-d H:i:s'),
            ]
        );

        if ($couponRow) {
            db_query(
                'INSERT INTO coupon_redemptions (user_id, discount_id, order_id) VALUES (?,?,?)',
                [$user['id'], $couponRow['id'], $orderId]
            );
        }
        if ($birthdayAmount > 0) {
            db_query('UPDATE users SET birthday_offer_year = ? WHERE id = ?', [(int) date('Y'), $user['id']]);
        }
        if ($walletLedgerId) {
            db_query('UPDATE wallet_ledger SET ref_id = ? WHERE id = ?', ['order:' . $orderId, $walletLedgerId]);
        }

        $earnOn = money($subtotal - $discountAmount + $shipping);
        $coins = coins_for_order($earnOn);
        $coinResult = ['converted' => 0, 'wallet_added' => 0];
        if ($coins > 0) {
            $coinResult = add_coins((int) $user['id'], $coins, 'order', 'Earned on ' . $orderNo, 'order:' . $orderId);
            db_query('UPDATE orders SET coins_earned = ? WHERE id = ?', [$coins, $orderId]);
        }

        credit_referrer_on_first_order($user, $orderNo);
        db_query('DELETE FROM cart_items WHERE user_id = ?', [$user['id']]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        json_error($e->getMessage());
    }

    $row = db_query('SELECT * FROM orders WHERE id = ?', [$orderId])->fetch();
    $items = db_query('SELECT * FROM order_items WHERE order_id = ?', [$orderId])->fetchAll();
    $payments = db_query('SELECT * FROM payments WHERE order_id = ? ORDER BY id DESC', [$orderId])->fetchAll();
    $row = shape_order_row($row);
    $row['items'] = $items;
    $row['payments'] = $payments;
    $fresh = db_query('SELECT * FROM users WHERE id = ?', [$user['id']])->fetch();
    $out = attach_whatsapp_bill($row, $items, true);
    $out['user'] = public_user($fresh);
    $out['coins_earned'] = (int) ($row['coins_earned'] ?? 0);
    json_ok($out);
}

function order_send_whatsapp(int $id): void
{
    $user = current_user();
    $row = db_query('SELECT * FROM orders WHERE id = ?', [$id])->fetch();
    if (!$row) {
        json_error('Order not found', 404);
    }
    if ($user['role'] !== 'admin' && (int) $row['customer_id'] !== (int) $user['id']) {
        json_error('Not allowed', 403);
    }
    $items = db_query('SELECT * FROM order_items WHERE order_id = ?', [$id])->fetchAll();
    json_ok(attach_whatsapp_bill(shape_order_row($row), $items, true));
}

function order_update_status(int $id): void
{
    current_user('admin');
    $order = db_query('SELECT * FROM orders WHERE id = ?', [$id])->fetch();
    if (!$order) {
        json_error('Order not found', 404);
    }

    $status = input('order_status', $order['order_status']);
    $pay = input('payment_status', $order['payment_status']);
    $allowedStatus = ['placed', 'confirmed', 'packed', 'shipped', 'delivered', 'cancelled'];
    $allowedPay = ['pending', 'paid', 'failed', 'refunded'];
    if (!in_array($status, $allowedStatus, true) || !in_array($pay, $allowedPay, true)) {
        json_error('Invalid status');
    }

    if ($status === 'cancelled' && $order['order_status'] !== 'cancelled') {
        $items = db_query('SELECT product_id, qty FROM order_items WHERE order_id = ?', [$id])->fetchAll();
        foreach ($items as $item) {
            if ($item['product_id']) {
                db_query('UPDATE products SET stock = stock + ? WHERE id = ?', [$item['qty'], $item['product_id']]);
            }
        }
    }

    $trackingId = input('tracking_id', $order['tracking_id'] ?? '');
    $trackingNote = input('tracking_note', $order['tracking_note'] ?? '');
    db_query(
        'UPDATE orders SET order_status = ?, payment_status = ?, tracking_id = ?, tracking_note = ? WHERE id = ?',
        [$status, $pay, $trackingId !== '' ? $trackingId : null, $trackingNote !== '' ? $trackingNote : null, $id]
    );
    if (input('payment_status')) {
        db_query(
            'UPDATE payments SET status = ?, paid_at = CASE WHEN ? = "paid" THEN NOW() ELSE paid_at END WHERE order_id = ?',
            [$pay, $pay, $id]
        );
    }
    order_get($id);
}

function my_orders(): void
{
    $user = current_user();
    $rows = db_query(
        'SELECT * FROM orders WHERE customer_id = ? OR customer_email = ? ORDER BY id DESC',
        [$user['id'], $user['email']]
    )->fetchAll();
    json_ok(array_map('shape_order_row', $rows));
}

function order_pay_online(int $id): void
{
    $user = shop_user();
    $order = db_query('SELECT * FROM orders WHERE id = ?', [$id])->fetch();
    if (!$order) {
        json_error('Order not found', 404);
    }
    if ((int) $order['customer_id'] !== (int) $user['id']) {
        json_error('Not allowed', 403);
    }
    if ($order['payment_method'] === 'cod') {
        json_error('This order is cash on delivery');
    }
    if ($order['payment_status'] === 'paid') {
        order_get($id);
    }
    $txn = strtoupper(trim((string) input('txn_id', ''))) ?: ('ONLINE-' . strtoupper(bin2hex(random_bytes(4))));
    db_query("UPDATE orders SET payment_status = 'paid' WHERE id = ?", [$id]);
    db_query(
        "UPDATE payments SET status = 'paid', txn_id = ?, paid_at = NOW() WHERE order_id = ?",
        [$txn, $id]
    );
    order_get($id);
}
