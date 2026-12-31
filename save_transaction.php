<?php
/**
 * save_transaction.php
 * Handles saving transactions for retail and wholesale.
 * Supports sales by piece or by carton, tracks buy_price,
 * calculates gross profit per item and per transaction,
 * and decreases stock accurately in base units (pieces).
 */
session_start();
require_once 'config.php';

set_time_limit(120);
ini_set('max_execution_time', 120);
mysqli_set_charset($conn, "utf8mb4");
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$user_id      = $_SESSION['user_id'] ?? 0;
$user_role    = $_SESSION['role'] ?? 'seller';
$seller_name  = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Seller';

if ($user_id == 0) {
    echo json_encode(['success' => false, 'error' => 'User not logged in']);
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit();
}

$paid           = floatval($_POST['paid'] ?? 0);
$payment_method = trim($_POST['payment_method'] ?? 'cash');
$items_json     = $_POST['items'] ?? '[]';
$items          = json_decode($items_json, true);
$branch_id      = resolveWriteBranchId($conn, intval($_POST['branch_id'] ?? 0));
$sale_uuid      = trim($_POST['sale_uuid'] ?? '');

if (!validateCsrfToken($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Session verification failed. Refresh the page and try again.']);
    exit();
}

if (empty($items) || !is_array($items) || $branch_id <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid transaction data']);
    exit();
}

if ($sale_uuid !== '') {
    $existing_stmt = mysqli_prepare($conn,
        "SELECT id, transaction_date FROM transactions WHERE sale_uuid = ? LIMIT 1");
    mysqli_stmt_bind_param($existing_stmt, 's', $sale_uuid);
    mysqli_stmt_execute($existing_stmt);
    $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($existing_stmt));
    mysqli_stmt_close($existing_stmt);
    if ($existing) {
        echo json_encode([
            'success' => true,
            'transaction_id' => (int)$existing['id'],
            'message' => 'Transaction already saved',
            'ethiopian_date' => $existing['transaction_date'],
            'already_processed' => true
        ]);
        exit();
    }
}

mysqli_begin_transaction($conn);

try {
    date_default_timezone_set('Africa/Addis_Ababa');
    $transaction_date = date('Y-m-d H:i:s');

    // ---- PASS 1: lock and validate every item BEFORE saving anything
    $stock_rows = []; // item_name => ['id'=>, 'remaining'=>]
    $validated_items = [];
    $server_total = 0.0;
    $server_total_cost = 0.0;

    foreach ($items as $item) {
        $product_id = intval($item['id'] ?? 0);
        $quantity   = floatval($item['quantity'] ?? 0);
        $sale_type  = trim($item['sale_type'] ?? 'piece'); // 'piece' or 'carton'
        if ($sale_type !== 'carton') {
            $sale_type = 'piece';
        }

        if ($product_id <= 0 || $quantity <= 0) {
            throw new Exception('Invalid item in cart.');
        }

        // Fetch product info from DB
        $product_stmt = mysqli_prepare($conn,
            "SELECT id, name, unit_price, buy_price, wholesale_price, pieces_per_carton, unit 
             FROM products
             WHERE id = ? AND branch_id = ? AND (is_active IS NULL OR is_active = 1)");
        mysqli_stmt_bind_param($product_stmt, 'ii', $product_id, $branch_id);
        mysqli_stmt_execute($product_stmt);
        $product = mysqli_fetch_assoc(mysqli_stmt_get_result($product_stmt));
        mysqli_stmt_close($product_stmt);

        if (!$product || trim((string) $product['name']) === '') {
            throw new Exception('A selected product is unavailable in this branch. Please refresh the product list.');
        }

        $item_name          = $product['name'];
        $retail_price       = (float) $product['unit_price'];
        $buy_price          = (float) $product['buy_price'];
        $wholesale_price    = (float) $product['wholesale_price'];
        $pieces_per_carton  = max(1.0, (float) $product['pieces_per_carton']);

        // Lock inventory row
        $stmt = mysqli_prepare($conn,
            "SELECT id, current_stock, buy_money, wholesale_price, pieces_per_carton 
             FROM seller_inventory
             WHERE item_name = ? AND branch_id = ?
             ORDER BY current_stock DESC LIMIT 1 FOR UPDATE");
        mysqli_stmt_bind_param($stmt, "si", $item_name, $branch_id);
        mysqli_stmt_execute($stmt);
        $inv_row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$inv_row) {
            throw new Exception("'{$item_name}' was not found in this branch's inventory.");
        }

        // Use inventory-level buy price if available and positive
        if ($buy_price <= 0 && !empty($inv_row['buy_money']) && (float)$inv_row['buy_money'] > 0) {
            $buy_price = (float)$inv_row['buy_money'];
        }
        if ($wholesale_price <= 0 && !empty($inv_row['wholesale_price']) && (float)$inv_row['wholesale_price'] > 0) {
            $wholesale_price = (float)$inv_row['wholesale_price'];
        }
        if (!empty($inv_row['pieces_per_carton']) && (float)$inv_row['pieces_per_carton'] > 1) {
            $pieces_per_carton = (float)$inv_row['pieces_per_carton'];
        }

        // Calculate pricing & stock deduction based on sale_type
        if ($sale_type === 'carton') {
            // Price per carton: use wholesale_price if set, otherwise retail_price * pieces_per_carton
            $active_price = ($wholesale_price > 0) ? $wholesale_price : ($retail_price * $pieces_per_carton);
            if ($active_price <= 0) {
                throw new Exception("'{$item_name}' has no selling price yet. Set the price first, then sell.");
            }
            $carton_qty   = $quantity;
            $pieces_count = round($quantity * $pieces_per_carton, 2);
            $subtotal     = round($active_price * $quantity, 2);
            $item_cost    = round($buy_price * $pieces_count, 2);
        } else {
            $active_price = $retail_price;
            if ($active_price <= 0) {
                throw new Exception("'{$item_name}' has no selling price yet. Set the price first, then sell.");
            }
            $carton_qty   = 0.0;
            $pieces_count = $quantity;
            $subtotal     = round($active_price * $quantity, 2);
            $item_cost    = round($buy_price * $pieces_count, 2);
        }

        $item_profit = round($subtotal - $item_cost, 2);

        // Check stock availability (current_stock is tracked in pieces)
        $key = $item_name;
        if (!isset($stock_rows[$key])) {
            $stock_rows[$key] = ['id' => $inv_row['id'], 'remaining' => floatval($inv_row['current_stock'])];
        }
        $stock_rows[$key]['remaining'] -= $pieces_count;
        if ($stock_rows[$key]['remaining'] < 0) {
            $needed_text = ($sale_type === 'carton') ? "{$quantity} ካርቶን ({$pieces_count} ፍሬ)" : "{$quantity} ፍሬ";
            throw new Exception("Not enough stock for '{$item_name}'. Required: {$needed_text}, Available: " . floatval($inv_row['current_stock']));
        }

        $server_total      += $subtotal;
        $server_total_cost += $item_cost;

        $validated_items[] = [
            'id'           => (int) $product['id'],
            'name'         => $item_name,
            'quantity'     => $quantity,
            'price'        => $active_price,
            'subtotal'     => $subtotal,
            'buy_price'    => $buy_price,
            'sale_type'    => $sale_type,
            'carton_qty'   => $carton_qty,
            'pieces_count' => $pieces_count,
            'item_cost'    => $item_cost,
            'item_profit'  => $item_profit
        ];
    }

    $total        = round($server_total, 2);
    $total_cost   = round($server_total_cost, 2);
    $total_profit = round($total - $total_cost, 2);

    if ($total <= 0) {
        throw new Exception('The calculated sale total is invalid.');
    }

    if ($paid <= 0) {
        $paid = $total;
    }
    $change = max(0, round($paid - $total, 2));

    // ---- PASS 2: Save transaction
    $ins_tx = mysqli_prepare($conn,
        "INSERT INTO transactions
         (sale_uuid, seller_id, seller_name, total_amount, paid_amount, change_amount, payment_method, transaction_date, branch_id, total_cost, total_profit)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $sale_uuid_or_null = $sale_uuid !== '' ? $sale_uuid : null;
    mysqli_stmt_bind_param($ins_tx, "sisdddssidd",
        $sale_uuid_or_null, $user_id, $seller_name, $total, $paid, $change, $payment_method, $transaction_date, $branch_id, $total_cost, $total_profit);
    if (!mysqli_stmt_execute($ins_tx)) {
        mysqli_stmt_close($ins_tx);
        throw new Exception('Failed to save the sale. Please try again.');
    }
    mysqli_stmt_close($ins_tx);
    $transaction_id = mysqli_insert_id($conn);
    if ($transaction_id <= 0) {
        throw new Exception('Failed to save the sale. Please try again.');
    }

    // Save transaction items and deduct stock
    foreach ($validated_items as $item) {
        $item_id      = $item['id'];
        $item_name    = $item['name'];
        $quantity     = $item['quantity'];
        $price        = $item['price'];
        $subtotal     = $item['subtotal'];
        $buy_price    = $item['buy_price'];
        $sale_type    = $item['sale_type'];
        $carton_qty   = $item['carton_qty'];
        $pieces_count = $item['pieces_count'];
        $item_profit  = $item['item_profit'];

        $ins_item = mysqli_prepare($conn,
            "INSERT INTO transaction_items
             (transaction_id, product_id, product_name, quantity, unit_price, subtotal, branch_id, buy_price, sale_type, carton_quantity, pieces_count, item_profit)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        mysqli_stmt_bind_param($ins_item, "iisdddidssdd",
            $transaction_id, $item_id, $item_name, $quantity, $price, $subtotal, $branch_id, $buy_price, $sale_type, $carton_qty, $pieces_count, $item_profit);
        if (!mysqli_stmt_execute($ins_item)) {
            mysqli_stmt_close($ins_item);
            throw new Exception('Failed to save a sale item. Please try again.');
        }
        mysqli_stmt_close($ins_item);

        // Deduct pieces_count from inventory
        $stock_row_id = $stock_rows[$item_name]['id'];
        $upd = mysqli_prepare($conn,
            "UPDATE seller_inventory SET current_stock = current_stock - ?, last_updated = NOW() WHERE id = ?");
        mysqli_stmt_bind_param($upd, "di", $pieces_count, $stock_row_id);
        if (!mysqli_stmt_execute($upd) || mysqli_stmt_affected_rows($upd) < 1) {
            mysqli_stmt_close($upd);
            throw new Exception('Failed to deduct stock for a sale item.');
        }
        mysqli_stmt_close($upd);

        // Log the stock movement: stock_logs is the complete ledger (receive
        // +, sale -, return -, adjust +/-), so reports can rebuild opening /
        // closing stock from it. Web sales used to skip this row, which made
        // the advanced report double-count offline sales and miss web ones.
        $neg_pieces = -1 * $pieces_count;
        $log_notes = 'Sale #' . $transaction_id . ' (' . $sale_type . ')';
        $ins_log = mysqli_prepare($conn,
            "INSERT INTO stock_logs (seller_id, branch_id, seller_name, item_name, quantity, unit, source, added_by, date_added, notes, carton_qty, pieces_per_carton, total_cost)
             VALUES (?, ?, ?, ?, ?, 'pcs', 'sale', ?, NOW(), ?, ?, ?, ?)");
        $ppc = ($sale_type === 'carton' && $carton_qty > 0) ? ($pieces_count / $carton_qty) : 1.0;
        $item_cost = round($buy_price * $pieces_count, 2);
        mysqli_stmt_bind_param($ins_log, 'iissdssddd',
            $user_id, $branch_id, $seller_name, $item_name, $neg_pieces, $seller_name, $log_notes, $carton_qty, $ppc, $item_cost);
        if (!mysqli_stmt_execute($ins_log)) {
            mysqli_stmt_close($ins_log);
            throw new Exception('Failed to log the stock movement for a sale item.');
        }
        mysqli_stmt_close($ins_log);
    }

    mysqli_commit($conn);

    echo json_encode([
        'success'          => true,
        'transaction_id'   => $transaction_id,
        'message'          => 'Transaction saved successfully',
        'ethiopian_date'   => $transaction_date,
        'total_amount'     => $total,
        'total_cost'       => $total_cost,
        'total_profit'     => $total_profit
    ]);

} catch (Exception $e) {
    mysqli_rollback($conn);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

mysqli_close($conn);
