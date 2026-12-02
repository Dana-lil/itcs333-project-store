<?php
declare(strict_types=1);

/**
 * ITCS333 Project starter — m2_catalog handler (module under construction).
 * Implement the endpoints in contracts/ for your module.
 * The routing context is in $GLOBALS['__route'] ('area', 'rest', 'uri').
 * Use db() from src/db.php and the helpers in src/http.php.
 */

$rest = $GLOBALS['__route']['rest'] ?? '';

$method = http_method();
$pdo    = db();

// Product shape from the contract: { id, category_id, name, price, stock }
function catalog_product(array $row): array
{
    return [
        'id'          => (int) $row['id'],
        'category_id' => (int) $row['category_id'],
        'name'        => $row['name'],
        'price'       => (float) $row['price'],
        'stock'       => (int) $row['stock'],
    ];
}

// GET /products  (optional ?category_id=N and ?q=text)
if ($method === 'GET' && $rest === '/products') {
    $sql  = 'SELECT id, category_id, name, price, stock FROM products WHERE 1=1';
    $args = [];

    $categoryId = param_id($_GET['category_id'] ?? null);
    if ($categoryId !== null) {
        $sql   .= ' AND category_id = ?';
        $args[] = $categoryId;
    }

    $q = trim($_GET['q'] ?? '');
    if ($q !== '') {
        $sql   .= ' AND LOWER(name) LIKE ?';
        $args[] = '%' . strtolower($q) . '%';
    }

    $sql .= ' ORDER BY id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);

    send_json(200, ['data' => array_map('catalog_product', $stmt->fetchAll())]);
}

// GET /products/{id}
if ($method === 'GET' && preg_match('#^/products/(\d+)$#', $rest, $m)) {
    $stmt = $pdo->prepare('SELECT id, category_id, name, price, stock FROM products WHERE id = ?');
    $stmt->execute([(int) $m[1]]);
    $row = $stmt->fetch();

    if (!$row) {
        send_error(404, 'NOT_FOUND');
    }
    send_json(200, catalog_product($row));
}

// GET /categories
if ($method === 'GET' && $rest === '/categories') {
    $stmt = $pdo->query('SELECT id, name FROM categories ORDER BY id');
    $rows = array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name']], $stmt->fetchAll());

    send_json(200, ['data' => $rows]);
}

// Anything else under /api/catalog/
send_error(404, 'NOT_FOUND');