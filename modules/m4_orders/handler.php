<?php
declare(strict_types=1);

/**
 * ITCS333 Project starter — m4_orders handler (module under construction).
 * Implement the endpoints in contracts/ for your module.
 * The routing context is in $GLOBALS['__route'] ('area', 'rest', 'uri').
 * Use db() from src/db.php and the helpers in src/http.php.
 */

$rest = $GLOBALS['__route']['rest'] ?? '';

// TODO: implement your module's endpoints here (see contracts/).
$method=http_method();
$pdo= db();

//check user logged in
function require_user(): int {
    if (empty($_SESSION['user_id'])){
        send_error(401,'AUTH_REQUIRED');
    }

    return (int) $_SESSION['user_id'];
}

//GET METHOD
if ($method === 'GET' && $rest === ''){
    $uid=require_user();
    $stmt= $pdo->prepare(
        'SELECT id,total,created_at
        FROM orders
        WHERE user_id=?
        ORDER BY id'
    );
    $stmt->execute([$uid]);
    $rows=array_map(function($order){
        return[
            'id'=> (int) $order['id'],
            'total'=>(float) $order['total'],
            'created_at'=> $order['created_at']

        ];
    },$stmt->fetchAll());
    send_json(200, ['data' => $rows]);
}

//display one order by id
if($method === 'GET' && preg_match('#^/(\d+)$#', $rest,$matches)){
    $uid=require_user();
    $orderId=(int) $matches[1];
    $stmt= $pdo->prepare(
        'SELECT id, user_id, total, created_at
        FROM orders
        WHERE id=?'
    );
    $stmt->execute([$orderId]);
    $order=$stmt->fetch();
    if(!$order){
        send_error(404,'NOT_FOUND');
    }
    //check if user is admin
    $stmt=$pdo->prepare(
        'SELECT is_admin FROM users WHERE id=?'
    );
    $stmt->execute([$uid]);
    $user=$stmt->fetch();
    $isAdmin=(int) ($user['is_admin']?? 0)===1;
    if((int) $order['user_id']!==$uid && !$isAdmin){
        send_error(403, 'FORBIDDEN');
    }
    $stmt=$pdo->prepare(
        'SELECT product_id, qty, unit_price
        FROM order_items
        WHERE order_id=?
        ORDER BY id'
    );
    $stmt->execute([$orderId]);
    $items= array_map(function ($item){
        return[
            'product_id' => (int) $item['product_id'],
            'qty'=> (int) $item['qty'],
            'unit_price'=> (float) $item['unit_price']
        ];
    },$stmt->fetchAll());

    $order['id']= (int) $order['id'];
    $order['user_id']= (int) $order['user_id'];
    $order['total']= (float) $order['total'];
    $order['items']=$items;

    send_json(200, $order);
}

//POST METHOD
if($method === 'POST' && $rest === ''){
    $uid= require_user();

    try{
        $pdo->beginTransaction();

         $stmt = $pdo->prepare(
            'SELECT c.product_id, c.qty, p.price
             FROM cart_items c
             JOIN products p ON p.id = c.product_id
             WHERE c.user_id = ?
             ORDER BY c.id'
        );

        $stmt->execute([$uid]);
        $lines= $stmt->fetchAll();

        if(!$lines){
            $pdo->rollBack();
            send_error(400, 'CART_EMPTY');
        }

        //calculate total
        $total= 0.0;

        foreach ($lines as $line){
            $total+= (float) $line['price']* (int) $line['qty'];
        }

        $total = round($total, 2);
        $createdAt = gmdate('Y-m-d\TH:i:s\Z');

        //creat order
        $orderId=db_insert_and_get_id(
            $pdo,
            'orders',
            [
                'user_id' => $uid,
                'total'=>$total,
                'created_at'=>$createdAt
            ]
        );

        //insert order items
        $insertItem= $pdo->prepare(
            'INSERT INTO order_items
             (order_id, product_id, qty, unit_price)
             VALUES (?, ?, ?, ?)'
        );

        //update product stock
        $updateStock= $pdo->prepare(
             'UPDATE products
             SET stock = stock - ?
             WHERE id = ? AND stock >= ?'
        );

        foreach($lines as $line){
            $productId= (int) $line['product_id'];
            $qty= (int) $line['qty'];
            $price= (float) $line['price'];
            $updateStock->execute([
                $qty,$productId,$qty
            ]);
            if($updateStock->rowCount()!==1){
                $pdo->rollBack();
                send_error(409, 'INSUFFICIENT_STOCK', [
                    'product_id' => $productId
                ]);

            }
            $insertItem->execute([
                $orderId,
                $productId,
                $qty,
                $price
            ]);
        }

        //delete the items after checkout
        $stmt=$pdo->prepare(
            'DELETE FROM cart_items WHERE user_id=?'
        );
        $stmt->execute([$uid]);
        $pdo->commit();

        //return created order
        $stmt=$pdo->prepare(
            'SELECT id,user_id,total,created_at
            FROM orders WHERE id=?'
        );
        $stmt->execute([$orderId]);
        $order=$stmt->fetch();

        $stmt=$pdo->prepare(
             'SELECT product_id, qty, unit_price
             FROM order_items
             WHERE order_id = ?
             ORDER BY id'
        );
        $stmt->execute([$orderId]);

        $items=array_map(function($item){
            return[
                 'product_id' => (int) $item['product_id'],
                'qty' => (int) $item['qty'],
                'unit_price' => (float) $item['unit_price']
            ];
        },$stmt->fetchAll());

         $order['id'] = (int) $order['id'];
        $order['user_id'] = (int) $order['user_id'];
        $order['total'] = (float) $order['total'];
        $order['items'] = $items;

        send_json(201,$order);


    } catch (throwable $e){
        if($pdo->inTransaction()){
            $pdo->rollBack();
        }
        throw $e;
    }
}

send_error(404, 'NOT_FOUND');
