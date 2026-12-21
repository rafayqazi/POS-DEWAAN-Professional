<?php
require_once '../includes/db.php';
require_once '../includes/functions.php';

requireLogin();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['process_return'])) {
    $sale_id = $_POST['sale_id'];
    $return_qtys = $_POST['return_qty']; // Array: sale_item_id => quantity to return
    $remarks = cleanInput($_POST['remarks'] ?? '');
    $total_refund = (float)$_POST['total_refund'];

    // Return date: default to today, allow backdating via the form
    $return_date = cleanInput($_POST['return_date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $return_date) || $return_date > date('Y-m-d')) {
        $return_date = date('Y-m-d');
    }

    if (isset($_POST['edit_existing']) && $_POST['edit_existing'] == '1') {
        $sale = findCSV('sales', $sale_id);
        if (!$sale) {
            redirect("../pages/return_product.php?error=" . urlencode("Sale not found."));
        }

        $all_sale_items = readCSV('sale_items');
        $sale_items = array_values(array_filter($all_sale_items, function($si) use ($sale_id) {
            return $si['sale_id'] == $sale_id;
        }));

        $validated_final_qtys = [];
        $gross_sale_total = 0;
        foreach ($sale_items as $si) {
            $item_id = $si['id'];
            $final_qty = isset($return_qtys[$item_id]) ? (float)$return_qtys[$item_id] : 0;
            $sold_qty = (float)$si['quantity'];
            if ($final_qty < 0) $final_qty = 0;
            if ($final_qty > $sold_qty) $final_qty = $sold_qty;
            $validated_final_qtys[$item_id] = $final_qty;
            $gross_sale_total += (float)$si['total_price'];
        }

        $final_refund = 0;
        foreach ($sale_items as $si) {
            $final_refund += $validated_final_qtys[$si['id']] * (float)$si['price_per_unit'];
        }
        $final_refund = round($final_refund, 2);

        $transaction_success = processCSVTransaction('products', function($all_products) use ($sale_items, $validated_final_qtys, &$items_to_update) {
            $p_map = [];
            foreach ($all_products as $idx => $p) $p_map[$p['id']] = $idx;

            foreach ($sale_items as $si) {
                $delta_qty = $validated_final_qtys[$si['id']] - (float)($si['returned_qty'] ?? 0);
                $pid = $si['product_id'];
                if (isset($p_map[$pid]) && $delta_qty != 0) {
                    $idx = $p_map[$pid];
                    $multiplier = getBaseMultiplier($si['unit'] ?? $all_products[$idx]['unit'], $all_products[$idx]);
                    $all_products[$idx]['stock_quantity'] = (float)$all_products[$idx]['stock_quantity'] + ($delta_qty * $multiplier);
                }
                $si['returned_qty'] = $validated_final_qtys[$si['id']];
                $items_to_update[] = $si;
            }
            return $all_products;
        });

        if (!$transaction_success) {
            redirect("../pages/return_product.php?sale_id=$sale_id&error=" . urlencode("Failed to update stock."));
        }

        foreach ($items_to_update as $updated_si) {
            updateCSV('sale_items', $updated_si['id'], $updated_si);
        }

        $old_returns = array_values(array_filter(readCSV('returns'), function($r) use ($sale_id) {
            return ($r['sale_id'] ?? '') == $sale_id;
        }));
        usort($old_returns, function($a, $b) {
            return (int)$a['id'] - (int)$b['id'];
        });
        $old_return_ids = array_map(function($r) { return $r['id']; }, $old_returns);

        $old_return_items = readCSV('return_items');
        foreach ($old_return_items as $ri) {
            if (in_array($ri['return_id'] ?? '', $old_return_ids, true)) {
                deleteCSV('return_items', $ri['id']);
            }
        }

        $anchor_return = !empty($old_returns) ? $old_returns[count($old_returns) - 1] : null;
        $anchor_return_id = null;
        if ($final_refund > 0) {
            $return_data = [
                'sale_id' => $sale_id,
                'customer_id' => $sale['customer_id'] ?? '',
                'total_refund' => $final_refund,
                'remarks' => $remarks,
                'date' => $return_date,
                'created_at' => date('Y-m-d H:i:s')
            ];
            if ($anchor_return) {
                updateCSV('returns', $anchor_return['id'], $return_data);
                $anchor_return_id = $anchor_return['id'];
            } else {
                $anchor_return_id = insertCSV('returns', $return_data);
            }

            foreach ($sale_items as $si) {
                $final_qty = $validated_final_qtys[$si['id']];
                if ($final_qty > 0) {
                    insertCSV('return_items', [
                        'return_id' => $anchor_return_id,
                        'product_id' => $si['product_id'],
                        'quantity' => $final_qty,
                        'price_per_unit' => $si['price_per_unit'],
                        'total_price' => $final_qty * (float)$si['price_per_unit']
                    ]);
                }
            }
        }

        foreach ($old_returns as $old_return) {
            if ($anchor_return_id === null || $old_return['id'] != $anchor_return_id) {
                deleteCSV('returns', $old_return['id']);
            }
        }

        $sale['total_amount'] = $gross_sale_total - $final_refund;
        updateCSV('sales', $sale_id, $sale);

        $customer_id = $sale['customer_id'] ?? '';
        if (!empty($customer_id)) {
            $all_customer_transactions = readCSV('customer_transactions');
            $linked_transactions = array_values(array_filter($all_customer_transactions, function($tx) use ($sale_id, $old_return_ids) {
                return ($tx['sale_id'] ?? '') == $sale_id
                    && ($tx['type'] ?? '') == 'Return'
                    && in_array($tx['return_id'] ?? '', $old_return_ids, true);
            }));
            usort($linked_transactions, function($a, $b) {
                return (int)$a['id'] - (int)$b['id'];
            });

            $anchor_transaction = !empty($linked_transactions) ? $linked_transactions[count($linked_transactions) - 1] : null;
            foreach ($linked_transactions as $tx) {
                if (!$anchor_transaction || $tx['id'] != $anchor_transaction['id']) {
                    deleteCSV('customer_transactions', $tx['id']);
                }
            }

            if ($final_refund > 0) {
                $ledger_data = [
                    'customer_id' => $customer_id,
                    'type' => 'Return',
                    'debit' => 0,
                    'credit' => $final_refund,
                    'description' => "Return from Sale #$sale_id - $remarks",
                    'date' => $return_date,
                    'created_at' => date('Y-m-d H:i:s'),
                    'sale_id' => $sale_id,
                    'return_id' => $anchor_return_id
                ];
                if ($anchor_transaction) {
                    updateCSV('customer_transactions', $anchor_transaction['id'], $ledger_data);
                } else {
                    insertCSV('customer_transactions', $ledger_data);
                }
            } else {
                foreach ($linked_transactions as $tx) {
                    deleteCSV('customer_transactions', $tx['id']);
                }
            }
        }

        redirect("../pages/return_product.php?sale_id=$sale_id&return_id=$anchor_return_id&msg=" . urlencode("Returned quantities updated successfully. Stock, sale total and customer ledger adjusted."));
    }

    if ($total_refund <= 0) {
        redirect("../pages/return_product.php?sale_id=$sale_id&error=" . urlencode("No items selected for return."));
    }

    // 1. Fetch Sale Data
    $sale = findCSV('sales', $sale_id);
    if (!$sale) {
        redirect("../pages/return_product.php?error=" . urlencode("Sale not found."));
    }

    $customer_id = $sale['customer_id'];

    // 2. Process Stock Recovery & Update Sale Items
    $all_sale_items = readCSV('sale_items');
    $items_to_update = [];
    
    // Use transaction for products to ensure stock consistency
    $transaction_success = processCSVTransaction('products', function($all_products) use ($return_qtys, $all_sale_items, &$items_to_update) {
        $p_map = [];
        foreach($all_products as $idx => $p) $p_map[$p['id']] = $idx;

        foreach ($return_qtys as $item_id => $qty) {
            $qty = (float)$qty;
            if ($qty <= 0) continue;

            // Find the sale item record
            foreach ($all_sale_items as &$si) {
                if ($si['id'] == $item_id) {
                    $pid = $si['product_id'];
                    
                    // Increment Product Stock
                    if (isset($p_map[$pid])) {
                        $idx = $p_map[$pid];
                        $multiplier = getBaseMultiplier($si['unit'] ?? $all_products[$idx]['unit'], $all_products[$idx]);
                        $all_products[$idx]['stock_quantity'] = (float)$all_products[$idx]['stock_quantity'] + ($qty * $multiplier);
                    }
                    
                    // Prepare updated sale item (we'll save this after transaction)
                    $si['returned_qty'] = (float)($si['returned_qty'] ?? 0) + $qty;
                    // Adjust total price for this item row (optional, but keep it consistent)
                    // We don't change original total_price here to keep historical records, 
                    // but we will adjust the SALE total.
                    $items_to_update[] = $si;
                    break;
                }
            }
        }
        return $all_products;
    });

    if ($transaction_success) {
        // 3. Record Return Event
        $return_id = insertCSV('returns', [
            'sale_id' => $sale_id,
            'customer_id' => $customer_id,
            'total_refund' => $total_refund,
            'remarks' => $remarks,
            'date' => $return_date,
            'created_at' => date('Y-m-d H:i:s')
        ]);

        // 4. Update Sale Items in CSV & Record Return Items
        foreach ($items_to_update as $updated_si) {
            updateCSV('sale_items', $updated_si['id'], $updated_si);
            
            // Record this item in return_items (only if it was part of THIS return)
            // The $return_qtys array has item_id => qty
            $this_return_qty = (float)($return_qtys[$updated_si['id']] ?? 0);
            if ($this_return_qty > 0) {
                insertCSV('return_items', [
                    'return_id' => $return_id,
                    'product_id' => $updated_si['product_id'],
                    'quantity' => $this_return_qty,
                    'price_per_unit' => $updated_si['price_per_unit'],
                    'total_price' => $this_return_qty * (float)$updated_si['price_per_unit']
                ]);
            }
        }

        // 5. Update Original Sale Total
        $sale['total_amount'] = (float)$sale['total_amount'] - $total_refund;
        updateCSV('sales', $sale_id, $sale);

        // 6. Update Customer Ledger
        if (!empty($customer_id)) {
            insertCSV('customer_transactions', [
                'customer_id' => $customer_id,
                'type' => 'Return',
                'debit' => 0,
                'credit' => $total_refund,
                'description' => "Return from Sale #$sale_id - $remarks",
                'date' => $return_date,
                'created_at' => date('Y-m-d H:i:s'),
                'sale_id' => $sale_id,
                'return_id' => $return_id
            ]);
        }

        redirect("../pages/return_product.php?sale_id=$sale_id&return_id=$return_id&msg=" . urlencode("Return processed successfully. Stock updated and ledger adjusted."));
    } else {
        redirect("../pages/return_product.php?sale_id=$sale_id&error=" . urlencode("Failed to process transaction."));
    }
} else {
    redirect("../pages/return_product.php");
}
