<?php
/**
 * TEKLU RETAIL — Server Batch Synchronization & Idempotency Engine (Hardened)
 * Processes offline event batches with auth, rate limiting, and audit logging.
 */
session_start();
require_once '../../config.php';
require_once '../middleware/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
set_time_limit(120);
mysqli_report(MYSQLI_REPORT_OFF);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'code' => 'METHOD_NOT_ALLOWED', 'message' => 'POST is required for synchronization.']);
    exit();
}

// Authenticate request
api_require_auth();

// SERVER-TRUSTED IDENTITY (audit BLOCKER 1): never trust seller_id /
// branch_id / seller_name from the client event. The token (or the server
// session) decides who is syncing; the single branch comes from the server.
$token_user_id = (int)($GLOBALS['api_user']['user_id'] ?? 0);
$token_branch_id = (int)getCurrentBranchId($conn, $token_user_id, $GLOBALS['api_user']['role'] ?? 'seller');
$token_seller_name = 'Seller';
if ($token_user_id > 0) {
    $nm_stmt = mysqli_prepare($conn, "SELECT full_name, username FROM users WHERE id = ? LIMIT 1");
    if ($nm_stmt) {
        mysqli_stmt_bind_param($nm_stmt, 'i', $token_user_id);
        mysqli_stmt_execute($nm_stmt);
        $nm_res = mysqli_stmt_get_result($nm_stmt);
        if ($nm_row = mysqli_fetch_assoc($nm_res)) {
            $token_seller_name = trim($nm_row['full_name'] ?? '') !== '' ? trim($nm_row['full_name']) : trim($nm_row['username'] ?? 'Seller');
        }
        mysqli_stmt_close($nm_stmt);
    }
}

// Rate limit: max 120 batch requests per minute per device
$rl_identifier = $GLOBALS['api_user']['device_uuid'] ?? ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
api_rate_limit($rl_identifier, 'sync/batch', 120, 60);

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);

if (!$data || !isset($data['events']) || !is_array($data['events'])) {
    echo json_encode([
        'success' => false,
        'code' => 'INVALID_PAYLOAD',
        'message' => 'Expected JSON object with events array'
    ]);
    exit();
}

$device_uuid = trim($data['device_id'] ?? ($GLOBALS['api_user']['device_uuid'] ?? 'unknown-device'));
$events      = $data['events'];
$results     = [];

// Verify device status (REVOKED check)
$device_stmt = mysqli_prepare($conn, "SELECT id, status FROM devices WHERE device_uuid = ?");
if ($device_stmt) {
    mysqli_stmt_bind_param($device_stmt, 's', $device_uuid);
    mysqli_stmt_execute($device_stmt);
    $device_res = mysqli_stmt_get_result($device_stmt);
    if ($dev_row = mysqli_fetch_assoc($device_res)) {
        if ($dev_row['status'] === 'REVOKED') {
            api_audit('SYNC_REJECTED_REVOKED', ['device_uuid' => $device_uuid]);
            echo json_encode([
                'success' => false,
                'code'    => 'DEVICE_REVOKED',
                'message' => 'Device status is REVOKED. Sync rejected.'
            ]);
            exit();
        }
        // Update last_sync_at
        mysqli_query($conn, "UPDATE devices SET last_sync_at = NOW() WHERE device_uuid = '" . mysqli_real_escape_string($conn, $device_uuid) . "'");
    }
    mysqli_stmt_close($device_stmt);
}

foreach ($events as $event) {
    $event_type = trim($event['event_type'] ?? 'SALE');
    $sale_uuid  = trim($event['sale_uuid'] ?? $event['event_uuid'] ?? '');
    $event_uuid = trim($event['event_uuid'] ?? $sale_uuid);
    
    if (empty($sale_uuid) && empty($event_uuid)) {
        $results[] = [
            'event_uuid' => $event_uuid,
            'sale_uuid'  => $sale_uuid,
            'status'     => 'FAILED',
            'code'       => 'MISSING_EVENT_UUID',
            'message'    => 'Event UUID is required for idempotency'
        ];
        continue;
    }

    // A cancellation is an audit report: the sale was cancelled on the client.
    // If the server previously received this sale, it rolls it back and restores inventory.
    if ($event_type === 'SALE_CANCELLED') {
        $payload_json = json_encode($event);
        $cancel_log = mysqli_prepare($conn, "INSERT INTO sync_events (event_uuid, sale_uuid, device_uuid, event_type, payload, status) VALUES (?, ?, ?, 'SALE_CANCELLED', ?, 'SYNCED') ON DUPLICATE KEY UPDATE payload=?, status='SYNCED'");
        mysqli_stmt_bind_param($cancel_log, 'sssss', $event_uuid, $sale_uuid, $device_uuid, $payload_json, $payload_json);
        if (mysqli_stmt_execute($cancel_log)) {
            mysqli_stmt_close($cancel_log);

            // If this sale had previously been inserted into transactions table, roll it back
            if (!empty($sale_uuid)) {
                $find_tx = mysqli_prepare($conn, "SELECT id, branch_id, total_amount, seller_name, seller_id FROM transactions WHERE sale_uuid = ? LIMIT 1");
                if ($find_tx) {
                    mysqli_stmt_bind_param($find_tx, 's', $sale_uuid);
                    mysqli_stmt_execute($find_tx);
                    $existing_tx_to_void = mysqli_fetch_assoc(mysqli_stmt_get_result($find_tx));
                    mysqli_stmt_close($find_tx);

                    if ($existing_tx_to_void && (int)$existing_tx_to_void['branch_id'] === $token_branch_id) {
                        mysqli_begin_transaction($conn);
                        try {
                            $tx_id = (int)$existing_tx_to_void['id'];
                            $tx_branch = (int)$existing_tx_to_void['branch_id'];
                            $cancel_reason = trim($event['cancel_reason'] ?? 'Offline Cancellation');
                            $c_seller = $token_seller_name;
                            $s_id = $token_user_id;

                            // 1. Fetch items from transaction_items table and restore stock
                            $t_items_stmt = mysqli_prepare($conn, "SELECT product_name, quantity, COALESCE(pieces_count, quantity) AS pieces_count FROM transaction_items WHERE transaction_id = ?");
                            if ($t_items_stmt) {
                                mysqli_stmt_bind_param($t_items_stmt, 'i', $tx_id);
                                mysqli_stmt_execute($t_items_stmt);
                                $t_items_res = mysqli_stmt_get_result($t_items_stmt);
                                while ($t_it = mysqli_fetch_assoc($t_items_res)) {
                                    $it_name = trim($t_it['product_name'] ?? '');
                                    $it_qty  = floatval($t_it['pieces_count'] ?? $t_it['quantity'] ?? 0);
                                    if (!empty($it_name) && $it_qty > 0) {
                                        // Restore exactly ONE stock row (the one the sale most
                                        // likely came from), never every matching row.
                                        $rst = mysqli_prepare($conn, "UPDATE seller_inventory SET current_stock = current_stock + ?, last_updated = NOW() WHERE item_name = ? AND branch_id = ? ORDER BY current_stock DESC LIMIT 1");
                                        if ($rst) {
                                            mysqli_stmt_bind_param($rst, 'dsi', $it_qty, $it_name, $tx_branch);
                                            mysqli_stmt_execute($rst);
                                            mysqli_stmt_close($rst);
                                        }

                                        // Log stock restoration
                                        $stk_log = mysqli_prepare($conn, "INSERT INTO stock_logs (seller_id, branch_id, seller_name, item_name, quantity, unit, source, added_by, date_added, notes) VALUES (?, ?, ?, ?, ?, 'pcs', 'SALE_CANCELLED_RESTORE', ?, NOW(), ?)");
                                        if ($stk_log) {
                                            $notes = "ኦፍላይን የተሰረዘ ሽያጭ: " . $cancel_reason;
                                            mysqli_stmt_bind_param($stk_log, 'iissdss', $s_id, $tx_branch, $c_seller, $it_name, $it_qty, $c_seller, $notes);
                                            mysqli_stmt_execute($stk_log);
                                            mysqli_stmt_close($stk_log);
                                        }
                                    }
                                }
                                mysqli_stmt_close($t_items_stmt);
                            }

                            // 2. Delete transaction items and the transaction record
                            $del_items = mysqli_prepare($conn, "DELETE FROM transaction_items WHERE transaction_id = ?");
                            if ($del_items) {
                                mysqli_stmt_bind_param($del_items, 'i', $tx_id);
                                mysqli_stmt_execute($del_items);
                                mysqli_stmt_close($del_items);
                            }

                            $del_tx = mysqli_prepare($conn, "DELETE FROM transactions WHERE id = ?");
                            if ($del_tx) {
                                mysqli_stmt_bind_param($del_tx, 'i', $tx_id);
                                mysqli_stmt_execute($del_tx);
                                mysqli_stmt_close($del_tx);
                            }

                            // 3. Log audit event
                            $audit = mysqli_prepare($conn, "INSERT INTO audit_logs (event_type, user_id, user_name, device_uuid, branch_id, entity, entity_uuid, action, old_value, new_value, reason, ip_address, created_at) VALUES ('SALE_CANCELLED', ?, ?, ?, ?, 'transactions', ?, 'DELETE_CANCELLED_SALE', ?, 'CANCELLED', ?, ?, NOW())");
                            if ($audit) {
                                $old_val = "Transaction #" . $tx_id . " Total: " . $existing_tx_to_void['total_amount'];
                                $audit_ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
                                mysqli_stmt_bind_param($audit, 'ississss', $s_id, $c_seller, $device_uuid, $tx_branch, $sale_uuid, $old_val, $cancel_reason, $audit_ip);
                                mysqli_stmt_execute($audit);
                                mysqli_stmt_close($audit);
                            }

                            mysqli_commit($conn);
                        } catch (Exception $e) {
                            mysqli_rollback($conn);
                        }
                    }
                }
            }

            if ($existing_tx_to_void && (int)$existing_tx_to_void['branch_id'] !== $token_branch_id) {
                // The sale belongs to a different branch — do not touch it.
                $results[] = ['event_uuid' => $event_uuid, 'sale_uuid' => $sale_uuid,
                    'event_type' => 'SALE_CANCELLED', 'status' => 'FAILED',
                    'code' => 'BRANCH_MISMATCH',
                    'message' => 'Sale belongs to a different branch and was not cancelled'];
            } else {
                $results[] = ['event_uuid' => $event_uuid, 'sale_uuid' => $sale_uuid,
                    'event_type' => 'SALE_CANCELLED', 'status' => 'SYNCED',
                    'message' => 'Cancellation report saved and verified'];
            }
        } else {
            mysqli_stmt_close($cancel_log);
            $results[] = ['event_uuid' => $event_uuid, 'event_type' => 'SALE_CANCELLED',
                'status' => 'FAILED', 'code' => 'SERVER_ERROR', 'message' => 'Could not save cancellation report'];
        }
        continue;
    }

    // Process Stock Adjustment Event
    if ($event_type === 'STOCK_ADJUST') {
        $chk_evt = mysqli_prepare($conn, "SELECT id FROM sync_events WHERE event_uuid = ? AND status = 'SYNCED'");
        mysqli_stmt_bind_param($chk_evt, 's', $event_uuid);
        mysqli_stmt_execute($chk_evt);
        $chk_res = mysqli_stmt_get_result($chk_evt);
        if ($existing_evt = mysqli_fetch_assoc($chk_res)) {
            mysqli_stmt_close($chk_evt);
            $results[] = [
                'event_uuid' => $event_uuid,
                'status'     => 'ALREADY_PROCESSED',
                'message'    => 'Stock adjustment already processed'
            ];
            continue;
        }
        mysqli_stmt_close($chk_evt);

        $inv_id    = intval($event['inventory_id'] ?? 0);
        $new_qty   = floatval($event['new_quantity'] ?? 0);
        $reason    = trim($event['reason'] ?? 'Offline Stock Adjustment');
        // Server-trusted identity: the token decides seller + branch.
        $b_id      = $token_branch_id;
        $s_name    = $token_seller_name;
        $s_id      = $token_user_id;

        mysqli_begin_transaction($conn);
        try {
            // Read the current level first (locked): the log must record the
            // CHANGE (delta), not the absolute level, and the unit must be the
            // item's real unit, not a hardcoded 'pcs'.
            $cur_stmt = mysqli_prepare($conn, "SELECT current_stock, unit FROM seller_inventory WHERE id = ? AND branch_id = ? FOR UPDATE");
            mysqli_stmt_bind_param($cur_stmt, 'ii', $inv_id, $b_id);
            mysqli_stmt_execute($cur_stmt);
            $cur_res = mysqli_stmt_get_result($cur_stmt);
            $cur_row = mysqli_fetch_assoc($cur_res);
            mysqli_stmt_close($cur_stmt);
            if (!$cur_row) {
                throw new Exception('Inventory row not found for stock adjustment.');
            }
            $old_qty = floatval($cur_row['current_stock']);
            $delta_qty = round($new_qty - $old_qty, 2);
            $item_unit = trim($cur_row['unit'] ?? '') !== '' ? $cur_row['unit'] : 'pcs';

            $upd_stk = mysqli_prepare($conn, "UPDATE seller_inventory SET current_stock = ?, last_updated = NOW() WHERE id = ? AND branch_id = ?");
            mysqli_stmt_bind_param($upd_stk, 'dii', $new_qty, $inv_id, $b_id);
            if (!mysqli_stmt_execute($upd_stk) || mysqli_stmt_affected_rows($upd_stk) < 1) {
                mysqli_stmt_close($upd_stk);
                throw new Exception('Failed to apply the stock adjustment.');
            }
            mysqli_stmt_close($upd_stk);

            $ins_log = mysqli_prepare($conn, "INSERT INTO stock_logs (seller_id, branch_id, seller_name, item_name, quantity, unit, source, added_by, date_added, notes) VALUES (?, ?, ?, ?, ?, ?, 'STOCK_ADJUST_OFFLINE_SYNC', ?, NOW(), ?)");
            $item_name_str = trim($event['item_name'] ?? 'Item');
            mysqli_stmt_bind_param($ins_log, 'iissdsss', $s_id, $b_id, $s_name, $item_name_str, $delta_qty, $item_unit, $s_name, $reason);
            if (!mysqli_stmt_execute($ins_log)) {
                mysqli_stmt_close($ins_log);
                throw new Exception('Failed to log the stock adjustment.');
            }
            mysqli_stmt_close($ins_log);

            $sync_log = mysqli_prepare($conn, "INSERT INTO sync_events (event_uuid, sale_uuid, device_uuid, event_type, payload, status) VALUES (?, ?, ?, 'STOCK_ADJUST', ?, 'SYNCED') ON DUPLICATE KEY UPDATE status='SYNCED'");
            $payload_json = json_encode($event);
            mysqli_stmt_bind_param($sync_log, 'ssss', $event_uuid, $event_uuid, $device_uuid, $payload_json);
            if (!mysqli_stmt_execute($sync_log)) {
                mysqli_stmt_close($sync_log);
                throw new Exception('Failed to record the stock adjustment sync event.');
            }
            mysqli_stmt_close($sync_log);

            mysqli_commit($conn);

            $results[] = [
                'event_uuid' => $event_uuid,
                'status'     => 'SYNCED',
                'message'    => 'Stock adjustment synchronized successfully'
            ];
        } catch (Exception $e) {
            mysqli_rollback($conn);
            $results[] = [
                'event_uuid' => $event_uuid,
                'status'     => 'FAILED',
                'code'       => 'SERVER_ERROR',
                'message'    => $e->getMessage()
            ];
        }
        continue;
    }

    // CHECK IF THIS SALE WAS CANCELLED LOCALLY
    if (!empty($sale_uuid)) {
        $chk_canc = mysqli_prepare($conn, "SELECT id FROM sync_events WHERE sale_uuid = ? AND event_type = 'SALE_CANCELLED' LIMIT 1");
        mysqli_stmt_bind_param($chk_canc, 's', $sale_uuid);
        mysqli_stmt_execute($chk_canc);
        $was_cancelled = mysqli_fetch_assoc(mysqli_stmt_get_result($chk_canc));
        mysqli_stmt_close($chk_canc);
        if ($was_cancelled) {
            $results[] = [
                'event_uuid' => $event_uuid,
                'sale_uuid'  => $sale_uuid,
                'status'     => 'ALREADY_PROCESSED',
                'code'       => 'SALE_CANCELLED_LOCALLY',
                'message'    => 'Sale was cancelled locally and was not processed.'
            ];
            continue;
        }
    }

    // REQUIREMENT #9: IDEMPOTENCY CHECK
    // Check if sale_uuid has already been saved on server
    $check_stmt = mysqli_prepare($conn, "SELECT id, transaction_date FROM transactions WHERE sale_uuid = ?");
    mysqli_stmt_bind_param($check_stmt, 's', $sale_uuid);
    mysqli_stmt_execute($check_stmt);
    $check_res = mysqli_stmt_get_result($check_stmt);
    if ($existing_tx = mysqli_fetch_assoc($check_res)) {
        mysqli_stmt_close($check_stmt);
        $results[] = [
            'event_uuid'     => $event_uuid,
            'sale_uuid'      => $sale_uuid,
            'transaction_id' => $existing_tx['id'],
            'status'         => 'ALREADY_PROCESSED',
            'message'        => 'Sale already processed on server'
        ];
        continue;
    }
    mysqli_stmt_close($check_stmt);

    // Process Sale Event — server-trusted identity: the token decides
    // seller + branch, never the client event.
    $seller_id      = $token_user_id;
    $seller_name    = $token_seller_name;
    $branch_id      = $token_branch_id;
    $paid_amount    = floatval($event['paid_amount'] ?? 0);
    $payment_method = trim($event['payment_method'] ?? 'cash');
    $created_local  = !empty($event['created_locally_at']) ? date('Y-m-d H:i:s', strtotime($event['created_locally_at'])) : date('Y-m-d H:i:s');
    $items          = $event['items'] ?? [];

    if (empty($items) || !is_array($items) || $branch_id <= 0) {
        $results[] = [
            'event_uuid' => $event_uuid,
            'sale_uuid'  => $sale_uuid,
            'status'     => 'FAILED',
            'code'       => 'INVALID_EVENT_DATA',
            'message'    => 'Empty items list or invalid branch ID'
        ];
        continue;
    }

    // Start DB Transaction for this single sale
    mysqli_begin_transaction($conn);

    try {
        $validated_items = [];
        $server_total = 0.0;
        $server_total_cost = 0.0;
        $conflict_detected = false;
        $conflict_item = null;
        // Running remainder per stock row: the same product twice in one
        // sale must not oversell (each line was checked against the same
        // untouched DB value before).
        $remaining_stock = [];

        // PASS 1: Validate prices & lock inventory with FOR UPDATE
        foreach ($items as $item) {
            $product_id = intval($item['id'] ?? 0);
            $quantity   = floatval($item['quantity'] ?? 0);
            $item_name  = trim($item['name'] ?? '');

            if ($quantity <= 0) continue;

            // Get authoritative product price & wholesale info from server DB
            $p_stmt = mysqli_prepare($conn, "SELECT id, name, unit_price, buy_price, wholesale_price, pieces_per_carton FROM products WHERE (id = ? OR name = ?) AND branch_id = ? AND (is_active IS NULL OR is_active = 1) LIMIT 1");
            mysqli_stmt_bind_param($p_stmt, 'isi', $product_id, $item_name, $branch_id);
            mysqli_stmt_execute($p_stmt);
            $prod_res = mysqli_stmt_get_result($p_stmt);
            $product  = mysqli_fetch_assoc($prod_res);
            mysqli_stmt_close($p_stmt);

            $item_id = $product ? intval($product['id']) : $product_id;
            $name_to_use = ($product && !empty($product['name'])) ? $product['name'] : (!empty($item_name) ? $item_name : 'Item');

            $sale_type = trim($item['sale_type'] ?? 'piece');
            $is_carton = ($sale_type === 'carton');
            $pieces_per_carton = max(1.0, floatval($product['pieces_per_carton'] ?? $item['pieces_per_carton'] ?? 1.0));
            $unit_buy_price = floatval($product['buy_price'] ?? $item['buy_price'] ?? 0.0);

            if ($is_carton) {
                $carton_quantity = $quantity;
                $pieces_count = round($quantity * $pieces_per_carton, 4);
                $price = ($product && floatval($product['wholesale_price']) > 0)
                    ? floatval($product['wholesale_price'])
                    : (floatval($item['price'] ?? ($product ? floatval($product['unit_price']) * $pieces_per_carton : 0)));
            } else {
                $carton_quantity = 0;
                $pieces_count = $quantity;
                $price = ($product && floatval($product['unit_price']) > 0)
                    ? floatval($product['unit_price'])
                    : floatval($item['price'] ?? 0);
            }

            // Lock inventory row FOR UPDATE
            $inv_stmt = mysqli_prepare($conn, "SELECT id, current_stock, buy_money, pieces_per_carton FROM seller_inventory WHERE (item_name = ? OR item_name = ?) AND branch_id = ? ORDER BY current_stock DESC LIMIT 1 FOR UPDATE");
            mysqli_stmt_bind_param($inv_stmt, 'ssi', $name_to_use, $item_name, $branch_id);
            mysqli_stmt_execute($inv_stmt);
            $inv_res = mysqli_stmt_get_result($inv_stmt);
            $inv_row = mysqli_fetch_assoc($inv_res);
            mysqli_stmt_close($inv_stmt);

            $stock_row_id = (int)($inv_row['id'] ?? 0);
            $avail_stock = ($stock_row_id > 0 && isset($remaining_stock[$stock_row_id]))
                ? $remaining_stock[$stock_row_id]
                : ($inv_row ? floatval($inv_row['current_stock']) : 0.0);
            if ($unit_buy_price <= 0 && $inv_row && floatval($inv_row['buy_money']) > 0) {
                $unit_buy_price = floatval($inv_row['buy_money']);
            }

            // Check if stock is sufficient in total pieces
            if ($avail_stock < $pieces_count) {
                $conflict_detected = true;
                $conflict_item = [
                    'product_id'    => $item_id,
                    'product_name'  => $name_to_use,
                    'requested_qty' => $pieces_count,
                    'available_qty' => $avail_stock
                ];
                break;
            }
            if ($stock_row_id > 0) {
                $remaining_stock[$stock_row_id] = $avail_stock - $pieces_count;
            }

            $subtotal = round($price * $quantity, 2);
            $item_cost = round($unit_buy_price * $pieces_count, 2);
            $item_profit = round($subtotal - $item_cost, 2);

            $server_total += $subtotal;
            $server_total_cost += $item_cost;

            $validated_items[] = [
                'id'              => $item_id,
                'name'            => $name_to_use,
                'quantity'        => $quantity,
                'price'           => $price,
                'subtotal'        => $subtotal,
                'sale_type'       => $sale_type,
                'carton_quantity' => $carton_quantity,
                'pieces_count'    => $pieces_count,
                'buy_price'       => $unit_buy_price,
                'item_cost'       => $item_cost,
                'item_profit'     => $item_profit,
                'stock_row_id'    => $inv_row['id'] ?? 0
            ];
        }

        // An offline sale whose every line has quantity <= 0 must not become
        // a 0 ETB transaction with no items.
        if (empty($validated_items)) {
            mysqli_rollback($conn);
            $results[] = [
                'event_uuid' => $event_uuid,
                'sale_uuid'  => $sale_uuid,
                'status'     => 'FAILED',
                'code'       => 'EMPTY_SALE',
                'message'    => 'Sale has no items with quantity greater than 0'
            ];
            continue;
        }

        // Handle Conflict case
        if ($conflict_detected) {
            mysqli_rollback($conn);

            // Log into sync_conflicts table for Admin review (Requirement #28)
            $conflict_uuid = 'CONF-' . bin2hex(random_bytes(16));
            $conf_stmt = mysqli_prepare($conn, "INSERT INTO sync_conflicts (conflict_uuid, sale_uuid, device_uuid, seller_id, branch_id, product_id, product_name, requested_qty, available_qty, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'REQUIRES_REVIEW')");
            mysqli_stmt_bind_param($conf_stmt, 'sssiiisdd', 
                $conflict_uuid, $sale_uuid, $device_uuid, $seller_id, $branch_id, 
                $conflict_item['product_id'], $conflict_item['product_name'], 
                $conflict_item['requested_qty'], $conflict_item['available_qty']
            );
            mysqli_stmt_execute($conf_stmt);
            mysqli_stmt_close($conf_stmt);

            // Log event status as CONFLICT
            $log_stmt = mysqli_prepare($conn, "INSERT INTO sync_events (event_uuid, sale_uuid, device_uuid, payload, status, error_code, error_message) VALUES (?, ?, ?, ?, 'CONFLICT', 'INSUFFICIENT_STOCK', 'Stock depleted during offline period') ON DUPLICATE KEY UPDATE status='CONFLICT'");
            $payload_json = json_encode($event);
            mysqli_stmt_bind_param($log_stmt, 'ssss', $event_uuid, $sale_uuid, $device_uuid, $payload_json);
            mysqli_stmt_execute($log_stmt);
            mysqli_stmt_close($log_stmt);

            $results[] = [
                'event_uuid'    => $event_uuid,
                'sale_uuid'     => $sale_uuid,
                'status'        => 'CONFLICT',
                'conflict_uuid' => $conflict_uuid,
                'message'       => "Stock conflict for '{$conflict_item['product_name']}'. Sent to Conflict Center."
            ];
            continue;
        }

        // Complete Sale Insertion
        $total = round($server_total, 2);
        $total_cost = round($server_total_cost, 2);
        $total_profit = round($total - $total_cost, 2);

        // Customers pay physically — if paid_amount was not recorded, treat as exact payment
        if ($paid_amount <= 0) {
            $paid_amount = $total;
        }
        $change = max(0, round($paid_amount - $total, 2));
        $now_server = date('Y-m-d H:i:s');

        $ins_tx = mysqli_prepare($conn, "INSERT INTO transactions (sale_uuid, device_uuid, total_amount, paid_amount, change_amount, total_cost, total_profit, payment_method, seller_id, seller_name, branch_id, transaction_date, created_locally_at, synced_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        mysqli_stmt_bind_param($ins_tx, 'ssdddddsisisss', 
            $sale_uuid, $device_uuid, $total, $paid_amount, $change, $total_cost, $total_profit,
            $payment_method, $seller_id, $seller_name, $branch_id, 
            $now_server, $created_local, $now_server
        );
        if (!mysqli_stmt_execute($ins_tx)) {
            mysqli_stmt_close($ins_tx);
            throw new Exception('Failed to record the sale transaction.');
        }
        $transaction_id = mysqli_insert_id($conn);
        mysqli_stmt_close($ins_tx);
        if ($transaction_id <= 0) {
            throw new Exception('Failed to record the sale transaction.');
        }

        foreach ($validated_items as $vItem) {
            // Insert item with wholesale & profit details
            $ins_item = mysqli_prepare($conn, "INSERT INTO transaction_items (transaction_id, event_uuid, product_id, product_name, quantity, unit_price, subtotal, branch_id, buy_price, sale_type, carton_quantity, pieces_count, item_profit) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param($ins_item, 'isisdddidsddd', 
                $transaction_id, $event_uuid, $vItem['id'], $vItem['name'], 
                $vItem['quantity'], $vItem['price'], $vItem['subtotal'], $branch_id,
                $vItem['buy_price'], $vItem['sale_type'], $vItem['carton_quantity'], $vItem['pieces_count'], $vItem['item_profit']
            );
            if (!mysqli_stmt_execute($ins_item)) {
                mysqli_stmt_close($ins_item);
                throw new Exception('Failed to record a sale item.');
            }
            mysqli_stmt_close($ins_item);

            // Deduct stock in seller_inventory by pieces_count
            if ($vItem['stock_row_id'] > 0) {
                $upd_stock = mysqli_prepare($conn, "UPDATE seller_inventory SET current_stock = current_stock - ?, last_updated = NOW() WHERE id = ?");
                mysqli_stmt_bind_param($upd_stock, 'di', $vItem['pieces_count'], $vItem['stock_row_id']);
                if (!mysqli_stmt_execute($upd_stock) || mysqli_stmt_affected_rows($upd_stock) < 1) {
                    mysqli_stmt_close($upd_stock);
                    throw new Exception('Failed to deduct stock for a sale item.');
                }
                mysqli_stmt_close($upd_stock);
            }

            // Log stock movement (Requirement #16)
            $notes = "Offline Sync Sale UUID: " . $sale_uuid . " (" . $vItem['sale_type'] . ")";
            $ins_log = mysqli_prepare($conn, "INSERT INTO stock_logs (seller_id, branch_id, seller_name, item_name, quantity, unit, source, added_by, date_added, notes, carton_qty, pieces_per_carton, total_cost) VALUES (?, ?, ?, ?, ?, 'pcs', 'SALE_OFFLINE_SYNC', ?, NOW(), ?, ?, ?, ?)");
            $neg_qty = -1 * $vItem['pieces_count'];
            $carton_q = $vItem['carton_quantity'];
            $ppc = ($vItem['sale_type'] === 'carton' && $carton_q > 0) ? ($vItem['pieces_count'] / $carton_q) : 1.0;
            mysqli_stmt_bind_param($ins_log, 'iissdssddd', $seller_id, $branch_id, $seller_name, $vItem['name'], $neg_qty, $seller_name, $notes, $carton_q, $ppc, $vItem['item_cost']);
            if (!mysqli_stmt_execute($ins_log)) {
                mysqli_stmt_close($ins_log);
                throw new Exception('Failed to log the stock movement for a sale item.');
            }
            mysqli_stmt_close($ins_log);
        }

        // Record sync_events
        $sync_log = mysqli_prepare($conn, "INSERT INTO sync_events (event_uuid, sale_uuid, device_uuid, event_type, payload, status) VALUES (?, ?, ?, 'SALE', ?, 'SYNCED') ON DUPLICATE KEY UPDATE status='SYNCED'");
        $payload_json = json_encode($event);
        mysqli_stmt_bind_param($sync_log, 'ssss', $event_uuid, $sale_uuid, $device_uuid, $payload_json);
        if (!mysqli_stmt_execute($sync_log)) {
            mysqli_stmt_close($sync_log);
            throw new Exception('Failed to record the sale sync event.');
        }
        mysqli_stmt_close($sync_log);

        // Audit log for SALE_SYNCED
        $audit_details = json_encode([
            'sale_uuid'      => $sale_uuid,
            'transaction_id' => $transaction_id,
            'device_uuid'    => $device_uuid,
            'total'          => $event['total'] ?? 0,
        ]);
        $audit_uid = $GLOBALS['api_user']['user_id'] ?? null;
        $audit_stmt = mysqli_prepare($conn,
            "INSERT INTO audit_logs (user_id, device_uuid, event_type, action, entity, entity_uuid, new_value, ip_address, created_at)
             VALUES (?, ?, 'SYNC', 'SALE_SYNCED', 'transaction', ?, ?, ?, NOW())"
        );
        $audit_ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        mysqli_stmt_bind_param($audit_stmt, 'issss', $audit_uid, $device_uuid, $sale_uuid, $audit_details, $audit_ip);
        mysqli_stmt_execute($audit_stmt);
        mysqli_stmt_close($audit_stmt);

        mysqli_commit($conn);

        $results[] = [
            'event_uuid'     => $event_uuid,
            'sale_uuid'      => $sale_uuid,
            'transaction_id' => $transaction_id,
            'status'         => 'SYNCED',
            'message'        => 'Sale synchronized successfully'
        ];

    } catch (Exception $e) {
        mysqli_rollback($conn);
        $results[] = [
            'event_uuid' => $event_uuid,
            'sale_uuid'  => $sale_uuid,
            'status'     => 'FAILED',
            'code'       => 'SERVER_ERROR',
            'message'    => $e->getMessage()
        ];
    }
}

// Summary stats
$synced_count   = count(array_filter($results, fn($r) => $r['status'] === 'SYNCED'));
$failed_count   = count(array_filter($results, fn($r) => $r['status'] === 'FAILED'));
$conflict_count = count(array_filter($results, fn($r) => $r['status'] === 'CONFLICT'));
$dupes_count    = count(array_filter($results, fn($r) => ($r['code'] ?? '') === 'ALREADY_PROCESSED'));

echo json_encode([
    'success'  => true,
    'results'  => $results,
    'summary'  => [
        'total'     => count($results),
        'synced'    => $synced_count,
        'failed'    => $failed_count,
        'conflicts' => $conflict_count,
        'duplicates'=> $dupes_count,
    ],
    'server_time' => date('c'),
]);

mysqli_close($conn);
