<?php
declare(strict_types=1);

$rest = rtrim($GLOBALS['__route']['rest'] ?? '', '/');
$method = http_method();

/* Check whether the current user is an admin. */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$userId = (int)($_SESSION['user_id'] ?? 0);

if ($userId <= 0) {
    send_error(403, 'FORBIDDEN');
}

$pdo = db();

$stmt = $pdo->prepare(
    'SELECT id, is_admin FROM users WHERE id = ?'
);
$stmt->execute([$userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user || (int)$user['is_admin'] !== 1) {
    send_error(403, 'FORBIDDEN');
}

/* Record admin activity. */
function admin_log(PDO $pdo, int $adminId, string $action): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO admin_log (admin_id, action, created_at)
         VALUES (?, ?, ?)'
    );

    $stmt->execute([$adminId, $action, date('c')]);
}

/* Validate product input. */
function admin_validate_product(array $body): array
{
    $fields = [];

    $categoryId = $body['category_id'] ?? null;
    $name = $body['name'] ?? null;
    $price = $body['price'] ?? null;
    $stock = $body['stock'] ?? null;

    if (!is_numeric($categoryId) || (int)$categoryId <= 0) {
        $fields['category_id'] = 'required';
    }

    if (!is_string($name) || trim($name) === '') {
        $fields['name'] = 'required';
    }

    if (!is_numeric($price) || (float)$price < 0) {
        $fields['price'] = 'required';
    }

    if (!is_numeric($stock) || (int)$stock < 0) {
        $fields['stock'] = 'required';
    }

    if ($fields) {
        send_error(422, 'VALIDATION', ['fields' => $fields]);
    }

    return [
        'category_id' => (int)$categoryId,
        'name' => trim($name),
        'price' => (float)$price,
        'stock' => (int)$stock
    ];
}

/* POST /api/admin/products - Create product. */
if ($rest === '/products' && $method === 'POST') {
    $body = json_body();
    $product = admin_validate_product($body);

    $stmt = $pdo->prepare(
        'SELECT id FROM categories WHERE id = ?'
    );
    $stmt->execute([$product['category_id']]);

    if (!$stmt->fetch()) {
        send_error(422, 'VALIDATION', [
            'fields' => ['category_id' => 'invalid']
        ]);
    }

    $id = db_insert_and_get_id($pdo, 'products', $product);

    admin_log($pdo, $userId, 'create_product');

    send_json(201, array_merge(['id' => $id], $product));
}

/* PUT /api/admin/products/{id} - Update product. */
if (preg_match('#^/products/([1-9][0-9]*)$#', $rest, $matches)
    && $method === 'PUT') {

    $id = (int)$matches[1];
    $body = json_body();
    $product = admin_validate_product($body);

    $stmt = $pdo->prepare(
        'SELECT id FROM products WHERE id = ?'
    );
    $stmt->execute([$id]);

    if (!$stmt->fetch()) {
        send_error(404, 'NOT_FOUND');
    }

    $stmt = $pdo->prepare(
        'SELECT id FROM categories WHERE id = ?'
    );
    $stmt->execute([$product['category_id']]);

    if (!$stmt->fetch()) {
        send_error(422, 'VALIDATION', [
            'fields' => ['category_id' => 'invalid']
        ]);
    }

    $stmt = $pdo->prepare(
        'UPDATE products
         SET category_id = ?, name = ?, price = ?, stock = ?
         WHERE id = ?'
    );

    $stmt->execute([
        $product['category_id'],
        $product['name'],
        $product['price'],
        $product['stock'],
        $id
    ]);

    admin_log($pdo, $userId, 'update_product');

    send_json(200, array_merge(['id' => $id], $product));
}

/* DELETE /api/admin/products/{id} - Delete product. */
if (preg_match('#^/products/([1-9][0-9]*)$#', $rest, $matches)
    && $method === 'DELETE') {

    $id = (int)$matches[1];

    $stmt = $pdo->prepare(
        'DELETE FROM products WHERE id = ?'
    );
    $stmt->execute([$id]);

    if ($stmt->rowCount() === 0) {
        send_error(404, 'NOT_FOUND');
    }

    admin_log($pdo, $userId, 'delete_product');

    send_json(200, ['deleted' => true]);
}

/* GET /api/admin/reports/sales - Sales report. */
if ($rest === '/reports/sales' && $method === 'GET') {
    $stmt = $pdo->query(
        'SELECT order_id, user_id, total, created_at
         FROM v_sales
         ORDER BY created_at DESC'
    );

    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query(
        'SELECT COALESCE(SUM(total), 0)
         FROM v_sales'
    );

    $revenue = (float)$stmt->fetchColumn();

    send_json(200, [
        'data' => $data,
        'revenue' => $revenue
    ]);
}

/* Unknown endpoint. */
send_error(404, 'NOT_FOUND');