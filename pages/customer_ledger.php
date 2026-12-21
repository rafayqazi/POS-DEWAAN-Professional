<?php
require_once '../includes/db.php';
require_once '../includes/functions.php';

requireLogin();

if (!isset($_GET['id'])) redirect('customers.php');
$cid = $_GET['id'];

// RBAC Check: Ensure Customer only views their own ledger
if (isRole('Customer') && $cid !== ($_SESSION['related_id'] ?? '')) {
    die("Unauthorized access to this ledger.");
}
$customer = findCSV('customers', $cid);
if (!$customer) die("Customer not found.");

// REPAIR: Automatically fix any corrupted/duplicate IDs if they exist (e.g. from an old database upload)
repairCSVIds('customer_transactions');

// Handle Date Filtering
$from_date = $_GET['from'] ?? '';
$to_date = $_GET['to'] ?? '';

// Handle Deletions
if (isset($_GET['delete_txn'])) {
    $del_id = str_replace(' ', '+', $_GET['delete_txn']);
    deleteCSV('customer_transactions', $del_id);
    redirect("customer_ledger.php?id=$cid&msg=Entry deleted successfully");
}

// Handle Transaction (Add/Edit)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['amount'])) {
    $amount = (float)$_POST['amount'];
    $date = $_POST['txn_date'];
    $notes = cleanInput($_POST['notes']);
    $type = $_POST['type'] ?? 'Payment';
    $payment_type = $_POST['payment_type'] ?? '';
    $payment_proof = $_POST['existing_proof'] ?? '';

    // Handle File Upload
    if (isset($_FILES['payment_proof']) && $_FILES['payment_proof']['error'] == 0) {
        $upload_dir = '../uploads/payments/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
        
        $ext = pathinfo($_FILES['payment_proof']['name'], PATHINFO_EXTENSION);
        $filename = 'cust_' . time() . '_' . uniqid() . '.' . $ext;
        if (move_uploaded_file($_FILES['payment_proof']['tmp_name'], $upload_dir . $filename)) { 
            $payment_proof = $filename;
        }
    }

    $clean_notes = trim($notes);
    if ($type == 'Payment') {
        $desc = (strpos($clean_notes, 'Payment Received:') === 0) ? $clean_notes : "Payment Received: " . $clean_notes;
    } else if ($type == 'Debt') {
        $desc = (strpos($clean_notes, 'Previous Debt:') === 0) ? $clean_notes : "Previous Debt: " . $clean_notes;
    } else {
        $desc = $clean_notes;
    }

    $data = [
        'customer_id' => $cid,
        'type' => $type,
        'debit' => ($type == 'Debt') ? $amount : 0,
        'credit' => ($type == 'Payment') ? $amount : 0,
        'discount' => isset($_POST['discount']) ? (float)$_POST['discount'] : 0,
        'description' => rtrim($desc, ': '),
        'date' => $date,
        'due_date' => $_POST['due_date'] ?? '',
        'payment_type' => $payment_type ?: 'Cash',
        'payment_proof' => $payment_proof
    ];

    if (isset($_POST['txn_id']) && !empty($_POST['txn_id'])) {
        updateCSV('customer_transactions', $_POST['txn_id'], $data);
    } else {
        $data['created_at'] = date('Y-m-d H:i:s');
        insertCSV('customer_transactions', $data);
    }
    redirect("customer_ledger.php?id=$cid" . ($from_date ? "&from=$from_date" : "") . ($to_date ? "&to=$to_date" : ""));
}

$pageTitle = "Ledger: " . $customer['name'];
include '../includes/header.php';

// Fetch all transactions for this customer
$all_txns = readCSV('customer_transactions');
$all_sales = readCSV('sales');
$all_sale_items = readCSV('sale_items');
$all_products = readCSV('products');
$all_return_items = readCSV('return_items');
$all_returns = readCSV('returns');

// Create maps for efficient lookups
$sales_map = [];
foreach($all_sales as $s) $sales_map[$s['id']] = $s;

$products_map = [];
foreach($all_products as $p) $products_map[$p['id']] = $p;

$units = readCSV('units');

$sale_items_grouped = [];
foreach($all_sale_items as $si) {
    $sale_items_grouped[$si['sale_id']][] = $si;
}

$return_items_grouped = [];
foreach($all_return_items as $ri) {
    $return_items_grouped[$ri['return_id']][] = $ri;
}

$returns_lookup = [];
foreach ($all_returns as $ret) {
    $key = $ret['sale_id'] . '_' . (float)$ret['total_refund'] . '_' . $ret['date'];
    $returns_lookup[$key] = $ret['id'];
}

$ledger = [];
$total_due = 0;

foreach($all_txns as $t) {
    if($t['customer_id'] == $cid) {
        if (!isset($t['discount'])) $t['discount'] = 0;
        
        // Virtual Return ID Link (Avoids DB migration)
        $is_return_entry = ($t['type'] == 'Return' || strpos($t['description'], 'Return from Sale #') !== false);
        if ($is_return_entry && (empty($t['return_id']) || $t['return_id'] == '')) {
            $t['type'] = 'Return'; // Ensure type is 'Return' for UI logic
            $sid = $t['sale_id'] ?? '';
            if (empty($sid) && preg_match('/Return from Sale #(\d+)/', $t['description'], $matches)) {
                $sid = $matches[1];
                $t['sale_id'] = $sid;
            }
            
            if (!empty($sid)) {
                $key = $sid . '_' . (float)$t['credit'] . '_' . $t['date'];
                if (isset($returns_lookup[$key])) {
                    $t['return_id'] = $returns_lookup[$key];
                } else {
                    // Fallback to first matching return for this sale on this day
                    foreach ($all_returns as $ret) {
                        if ($ret['sale_id'] == $sid && $ret['date'] == $t['date'] && abs((float)$ret['total_refund'] - (float)$t['credit']) < 0.1) {
                            $t['return_id'] = $ret['id'];
                            break;
                        }
                    }
                }
            }
        }

        $ledger[] = $t;
        $total_due += (float)$t['debit'] - (float)$t['credit'] - (float)$t['discount'];
    }
}

// Sorting
usort($ledger, function($a, $b) {
    return strtotime($b['date']) - strtotime($a['date']);
});

// Linked Dealer Logic
$linked_dealer = null;
$dealer_balance = 0;
$linked_dealer_id = $customer['linked_dealer_id'] ?? '';

if ($linked_dealer_id) {
    $all_dealers = readCSV('dealers');
    foreach ($all_dealers as $d) {
        if ($d['id'] == $linked_dealer_id) {
            $linked_dealer = $d;
            break;
        }
    }

    if ($linked_dealer) {
        $dealer_txns = readCSV('dealer_transactions');
        foreach ($dealer_txns as $dt) {
            if ($dt['dealer_id'] == $linked_dealer_id) {
                $dealer_balance += (float)($dt['debit'] ?? 0) - (float)($dt['credit'] ?? 0);
            }
        }
    }
}
?>

<div class="max-w-7xl mx-auto">
<div class="grid grid-cols-1 md:grid-cols-<?= $linked_dealer ? '3' : '2' ?> gap-6 mb-6">
    <div class="bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 border-l-4 border-purple-500 glass">
         <h3 class="text-[10px] font-bold text-gray-400 uppercase tracking-widest mb-2 flex justify-between items-center">
            Customer Details
            <?php if (isRole('Admin')): ?>
            <button onclick="openLinkModal()" class="text-purple-500 hover:text-purple-700 transition" title="Link to Dealer">
                <i class="fas fa-link"></i>
            </button>
            <?php endif; ?>
         </h3>
         <div class="flex items-center gap-3 mb-2">
            <p class="font-black text-gray-800 text-2xl tracking-tight"><?= htmlspecialchars($customer['name']) ?></p>
            <span id="debtClearedBadge" class="hidden inline-flex items-center px-3 py-1 bg-yellow-100 text-yellow-700 border border-yellow-200 rounded-full text-[10px] font-black uppercase tracking-widest shadow-sm">
                <i class="fas fa-trophy mr-1.5 text-yellow-500"></i> Debt Cleared!
            </span>
         </div>
         <p class="text-xs font-bold text-gray-500"><?= htmlspecialchars($customer['phone']) ?></p>
         <div class="flex justify-between items-end">
            <p class="text-[10px] text-gray-400 font-bold mt-1"><?= htmlspecialchars($customer['address']) ?></p>
            <?php if ($linked_dealer): ?>
            <div class="bg-purple-50 px-2 py-1 rounded-lg border border-purple-100 flex items-center gap-1.5 mt-2">
                <i class="fas fa-handshake text-purple-500 text-[10px]"></i>
                <span class="text-[9px] font-black text-purple-600 uppercase">Linked: <?= htmlspecialchars($linked_dealer['name']) ?></span>
            </div>
            <?php endif; ?>
         </div>
    </div>
    <div class="bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 border-l-4 border-red-500 glass flex flex-col justify-center">
         <h3 class="text-[10px] font-bold text-gray-400 uppercase tracking-widest mb-1">
            Outstanding Balance (Debt)
         </h3>
         <p id="statTotalDue" class="text-4xl font-black text-red-600 tracking-tighter"><?= formatCurrency($total_due) ?></p>
    </div>
    <?php if ($linked_dealer): 
        $net_balance = $dealer_balance - $total_due;
    ?>
    <div class="bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 border-l-4 border-orange-500 glass flex flex-col justify-center">
         <h3 class="text-[10px] font-bold text-gray-400 uppercase tracking-widest mb-1">Outstanding Balance (Dealer)</h3>
         <p class="text-4xl font-black text-orange-600 tracking-tighter"><?= formatCurrency($dealer_balance) ?></p>
    </div>
    <div class="bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 border-l-4 border-blue-500 glass flex flex-col justify-center">
         <h3 class="text-[10px] font-bold text-gray-400 uppercase tracking-widest mb-1">Net Outstanding Balance</h3>
         <?php if ($net_balance >= 0): ?>
            <p class="text-4xl font-black text-blue-600 tracking-tighter"><?= formatCurrency($net_balance) ?></p>
            <span class="text-[10px] font-bold text-blue-500 uppercase mt-1">Payable to Dealer</span>
         <?php else: ?>
            <p class="text-4xl font-black text-blue-600 tracking-tighter"><?= formatCurrency(abs($net_balance)) ?></p>
            <span class="text-[10px] font-bold text-blue-500 uppercase mt-1">Receivable from Customer</span>
         <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<!-- Filters and Actions Container with high Z-Index -->
<div class="mb-6 bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 glass relative z-50">
    <!-- Row 1: Filters -->
    <div class="flex flex-wrap items-end gap-4 pb-6 border-b border-gray-100 w-full">
        <input type="hidden" name="id" value="<?= $cid ?>">
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Quick Range</label>
            <select onchange="applyQuickDate(this.value)" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-purple-500 outline-none w-40 shadow-sm h-[42px]">
                <option value="">Custom</option>
                <option value="all_time">All Time</option>
                <option value="today">Today</option>
                <option value="this_month">This Month</option>
                <option value="last_month">Last Month</option>
                <option value="last_90">Last 90 Days</option>
                <option value="last_year">Last 1 Year</option>
            </select>
        </div>
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">From Date</label>
            <input type="date" id="dateFrom" onchange="applyLedgerDateFilter()" value="" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-purple-500 outline-none shadow-sm h-[42px]">
        </div>
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">To Date</label>
            <input type="date" id="dateTo" onchange="applyLedgerDateFilter()" value="" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-purple-500 outline-none shadow-sm h-[42px]">
        </div>
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1 opacity-0">Action</label>
            <button onclick="clearFilters()" class="px-6 bg-gray-100 text-gray-500 rounded-xl text-xs font-bold hover:bg-gray-200 transition shadow-sm h-[42px] flex items-center justify-center">CLEAR</button>
        </div>
    </div>
    
    <!-- Row 2: Actions -->
    <div class="flex flex-wrap gap-3 mt-6 justify-end relative">
        <div class="relative inline-block text-left" id="downloadDropdown">
            <button type="button" onclick="toggleDownloadDropdown()" class="bg-blue-500 text-white px-5 py-3 rounded-xl hover:bg-blue-600 shadow-lg shadow-blue-900/10 font-bold text-xs h-[46px] flex items-center transition active:scale-95">
                <i class="fas fa-file-export mr-2"></i> Download Ledger <i class="fas fa-chevron-down ml-2 text-[10px]"></i>
            </button>
            <div id="downloadMenu" class="hidden absolute right-0 mt-2 w-48 bg-white border border-gray-100 rounded-2xl shadow-2xl z-[100] glass overflow-hidden transform transition-all scale-95 opacity-0 origin-top-right">
                <div class="p-2 space-y-1">
                    <button onclick="printReport(); toggleDownloadDropdown()" class="w-full text-left px-4 py-3 text-xs font-bold text-gray-700 hover:bg-blue-50 hover:text-blue-600 rounded-xl transition flex items-center">
                        <i class="fas fa-file-pdf mr-3 text-red-500"></i> Download as PDF
                    </button>
                    <button onclick="exportToExcel(); toggleDownloadDropdown()" class="w-full text-left px-4 py-3 text-xs font-bold text-gray-700 hover:bg-green-50 hover:text-green-600 rounded-xl transition flex items-center">
                        <i class="fas fa-file-excel mr-3 text-green-600"></i> Download as Excel
                    </button>
                </div>
            </div>
        </div>

        <?php if (isRole('Admin')): ?>
        <button onclick="openTxnModal('Advance')" class="bg-orange-500 text-white px-6 py-3 rounded-xl shadow-lg shadow-orange-900/10 font-bold text-xs h-[46px] hover:bg-orange-600 transition active:scale-95">
            <i class="fas fa-plus-circle mr-2"></i> ADD ADVANCE PAYMENT
        </button>
        <button onclick="openTxnModal('Payment')" class="bg-primary text-white px-6 py-3 rounded-xl shadow-lg shadow-teal-900/10 font-bold text-xs h-[46px] hover:bg-secondary transition active:scale-95">
            <i class="fas fa-hand-holding-usd mr-2"></i> RECEIVE PAYMENT
        </button>
        <button onclick="openTxnModal('Debt')" class="bg-red-500 text-white px-6 py-3 rounded-xl shadow-lg shadow-red-900/10 font-bold text-xs h-[46px] hover:bg-red-600 transition active:scale-95">
            <i class="fas fa-file-invoice-dollar mr-2"></i> OUTSTANDING DEBT
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- Table Container with lower Z-Index -->
<div class="bg-white rounded-[2rem] shadow-sm border border-gray-100 overflow-hidden glass mb-6 relative z-10">
    <div class="p-6 border-b border-gray-50 bg-gray-50/50">
        <h4 class="font-bold text-gray-800 flex items-center">
            <i class="fas fa-scroll text-purple-500 mr-2"></i> Transaction History
        </h4>
    </div>
    <div class="overflow-x-hidden">
        <table class="w-full text-left table-fixed">
            <colgroup>
                <col style="width:44px">
                <col style="width:72px">
                <col style="width:23%">
                <col style="width:82px">
                <col style="width:82px">
                <col style="width:70px">
                <col>
                <col style="width:70px">
                <col style="width:105px">
                <col style="width:72px">
            </colgroup>
            <thead class="bg-gray-50 text-[10px] font-bold text-gray-400 uppercase tracking-[0.2em] border-b border-gray-100">
                <tr>
                    <th class="px-2 py-4 text-center">Sno#</th>
                    <th class="px-2 py-4">Date</th>
                    <th class="px-2 py-4">Products &amp; QTY</th>
                    <th class="px-2 py-4 text-right">Debit (Sale)</th>
                    <th class="px-2 py-4 text-right">Credit (Paid)</th>
                    <th class="px-2 py-4 text-right">Discount</th>
                    <th class="px-2 py-4">Remarks</th>
                    <th class="px-2 py-4 text-center">Due Date</th>
                    <th class="px-2 py-4 text-right text-purple-600">Balance</th>
                    <th class="px-2 py-4 text-center sticky right-0 z-20 bg-gray-50 shadow-[-8px_0_12px_-10px_rgba(15,23,42,0.35)]">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-50" id="ledgerBody"></tbody>
        </table>
    </div>
    <div id="ledgerPagination" class="px-6 py-4 bg-gray-50 border-t border-gray-100"></div>
</div>

<style>
    .italic-normal { font-style: normal !important; }
    #ledgerBody td:last-child {
        position: sticky;
        right: 0;
        z-index: 10;
        background: white;
        box-shadow: -8px 0 12px -10px rgba(15, 23, 42, 0.35);
    }
    #ledgerBody tr:hover td:last-child {
        background: #fff;
    }
    #ledgerBody td:nth-child(3),
    #ledgerBody td:nth-child(7) {
        min-width: 0;
    }
    #ledgerBody td:nth-child(3) [style*="min-width:240px"] {
        min-width: 0 !important;
        max-width: 100%;
    }
    .custom-scrollbar::-webkit-scrollbar { width: 4px; }
    .custom-scrollbar::-webkit-scrollbar-track { background: #f1f1f1; }
    .custom-scrollbar::-webkit-scrollbar-thumb { background: #d1d1d1; border-radius: 10px; }
</style>

</div>

<!-- Modals -->
<?php if (isRole('Admin')): ?>
<div id="linkModal" class="hidden fixed inset-0 bg-black/50 z-[1000] flex items-center justify-center p-4">
    <div class="bg-white rounded-[2rem] shadow-2xl max-w-lg w-full p-8 glass border border-white/20">
        <div class="flex justify-between items-center mb-6">
            <h3 class="text-xl font-black text-gray-800 tracking-tight">Link Customer to Dealer</h3>
            <button onclick="closeLinkModal()" class="text-gray-400 hover:text-gray-600"><i class="fas fa-times text-xl"></i></button>
        </div>
        <div class="mb-6">
            <input type="text" id="dealerSearch" oninput="filterDealers(this.value)" placeholder="Search dealers..." class="w-full p-3 bg-gray-50 border border-gray-100 rounded-2xl text-sm outline-none">
        </div>
        <div class="max-h-[350px] overflow-y-auto custom-scrollbar space-y-3" id="dealerList">
            <?php 
            $all_dealers = readCSV('dealers');
            foreach ($all_dealers as $dealer): 
                $is_linked = ($dealer['id'] == $linked_dealer_id);
            ?>
            <div class="dealer-item flex items-center justify-between p-4 bg-gray-50 rounded-2xl border border-transparent hover:border-purple-200 transition" data-name="<?= strtolower($dealer['name']) ?>">
                <div><h4 class="font-bold text-gray-800 text-sm"><?= htmlspecialchars($dealer['name']) ?></h4></div>
                <button onclick="handleLink('<?= $dealer['id'] ?>', <?= $is_linked ? 'true' : 'false' ?>)" class="px-4 py-2 <?= $is_linked ? 'bg-red-50 text-red-600' : 'bg-purple-600 text-white' ?> rounded-xl text-[10px] font-black uppercase"><?= $is_linked ? 'Unlink' : 'Link' ?></button>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div id="txnModal" class="hidden fixed inset-0 bg-black/50 z-[1000] flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl max-w-md w-full p-6">
        <div class="flex justify-between items-center mb-4">
            <h3 id="txnModalTitle" class="text-lg font-bold text-gray-800">Record Transaction</h3>
            <button onclick="closeTxnModal()" class="text-gray-400 hover:text-gray-600 text-2xl leading-none">&times;</button>
        </div>
        <div id="modalDebtDisplay" class="mb-4 p-3 bg-red-50 border border-red-100 rounded-lg">
            <div class="flex justify-between items-center"><span class="text-xs font-bold text-red-600 uppercase">Outstanding Balance</span><span id="modalDebtAmount" class="text-xl font-black text-red-700">Rs. 0</span></div>
        </div>
        <form method="POST" class="space-y-4" onsubmit="return validateTransaction()" enctype="multipart/form-data">
            <input type="hidden" name="type" id="modalTxnType">
            <input type="hidden" name="txn_id" id="modalTxnId">
            <input type="hidden" id="modalIsAdvance" value="0">
            <input type="date" name="txn_date" id="modalTxnDate" required class="w-full p-2 border border-gray-300 rounded-lg text-sm outline-none">
            <div id="payInFullWrapper" class="flex items-center gap-2 mb-2">
                <input type="checkbox" id="payInFullCheckbox" onchange="handlePayInFull(this.checked)" class="w-4 h-4 text-teal-600">
                <label for="payInFullCheckbox" class="text-sm font-bold text-teal-600">Pay in Full</label>
            </div>
            <input type="number" name="amount" id="modalTxnAmount" oninput="syncAmountAndDiscount()" step="0.01" required class="w-full p-2 border border-gray-300 rounded-lg text-sm outline-none" placeholder="Amount">
            <input type="number" name="discount" id="modalTxnDiscount" oninput="syncAmountAndDiscount()" step="0.01" class="w-full p-2 border border-gray-300 rounded-lg text-sm outline-none" placeholder="Discount">
            <textarea name="notes" id="modalTxnNotes" rows="2" class="w-full p-2 border border-gray-300 rounded-lg text-sm outline-none resize-none" placeholder="Notes"></textarea>
            <input type="date" name="due_date" id="modalDueDate" class="w-full p-2 border border-gray-300 rounded-lg text-sm outline-none">
            <div class="grid grid-cols-2 gap-3">
                <select name="payment_type" id="modalPaymentType" class="w-full p-2 border border-gray-300 rounded-lg text-sm outline-none"><option value="Cash">Cash</option><option value="Online">Online</option><option value="Cheque">Cheque</option></select>
                <input type="file" name="payment_proof" class="w-full p-1 border border-gray-300 rounded-lg text-[10px]">
                <input type="hidden" name="existing_proof" id="modalExistingProof">
            </div>
            <div class="flex gap-3 pt-2">
                <button type="button" onclick="closeTxnModal()" class="flex-1 px-4 py-2 bg-gray-200 text-gray-700 rounded-lg font-bold text-sm">Cancel</button>
                <button type="submit" class="flex-1 px-4 py-2 bg-teal-600 text-white rounded-lg font-bold text-sm">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Printable Area -->
<div id="printableArea" class="hidden">
    <div style="padding: 20px; font-family: sans-serif; font-size: 11px;">
        <style>@page { margin: 10mm; } @media print { body { font-size: 10px; } }</style>
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #0d9488; padding-bottom: 12px; margin-bottom: 15px;">
            <div style="text-align: left;"><h1 style="color: #0d9488; margin: 0; font-size: 22px;"><?= getSetting('business_name', 'Fashion Shines') ?></h1><p style="color: #888; margin: 3px 0 0 0; font-size: 11px;">Management System</p></div>
            <div style="text-align: right;"><h2 style="margin: 0; color: #333; font-size: 18px;">Customer Ledger Report</h2><p style="color: #888; margin: 3px 0 0 0; font-size: 11px;">Generated on: <?= date('d M Y, h:i A') ?></p></div>
        </div>
        <div style="display: flex; gap: 20px; margin-bottom: 15px; align-items: stretch;">
            <div style="flex: 1; padding: 10px 12px; border-left: 4px solid #0f766e;">
                <p style="margin: 0 0 2px 0; color: #0d9488; font-size: 8px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px;">CUSTOMER DETAILS</p>
                <p style="margin: 0 0 2px 0; font-weight: bold; font-size: 14px;"><?= htmlspecialchars($customer['name']) ?></p>
                <p style="margin: 1px 0; color: #555; font-size: 11px;"><?= htmlspecialchars($customer['phone']) ?></p>
                <p style="margin: 1px 0; color: #777; font-size: 10px;"><?= htmlspecialchars($customer['address']) ?></p>
            </div>
            <div style="flex: 1; padding: 10px 12px; border-left: 4px solid #e11d48; text-align: right; display: flex; flex-direction: column; justify-content: center;">
                <p style="margin: 0 0 2px 0; color: #e11d48; font-size: 8px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px;">OUTSTANDING BALANCE</p>
                <p id="printTotalDue" style="margin: 0; font-weight: bold; font-size: 22px; color: #e11d48;"><?= formatCurrency($total_due) ?></p>
            </div>
        </div>
        <table style="width: 100%; border-collapse: collapse; font-size: 10px;">
            <thead><tr style="background: #f8f8f8; color: #555; font-size: 9px; text-transform: uppercase;">
                <th style="padding: 5px; border: 1px solid #ddd; width: 25px;">Sr #</th>
                <th style="padding: 5px; border: 1px solid #ddd; width: 60px;">Date</th>
                <th style="padding: 5px; border: 1px solid #ddd;">Description</th>
                <th style="padding: 5px; border: 1px solid #ddd; text-align: right; width: 65px;">Debit (Sale)</th>
                <th style="padding: 5px; border: 1px solid #ddd; text-align: right; width: 65px;">Credit (Paid)</th>
                <th style="padding: 5px; border: 1px solid #ddd; text-align: right; width: 50px;">Discount</th>
                <th style="padding: 5px; border: 1px solid #ddd;">Remarks</th>
                <th style="padding: 5px; border: 1px solid #ddd; width: 60px;">Due Date</th>
                <th style="padding: 5px; border: 1px solid #ddd; text-align: right; width: 70px; color: #7c3aed;">Balance</th>
            </tr></thead>
            <tbody id="printBody"></tbody>
        </table>

        <!-- Disclaimer Card -->
        <div style="margin-top: 25px; padding: 10px 15px; background: #fff5f5; border: 1px solid #fee2e2; border-radius: 8px; direction: rtl; text-align: right; line-height: 1.6;">
            <p style="margin: 0; font-size: 11px; color: #374151; font-weight: bold; font-family: system-ui, -apple-system, sans-serif;">
                <span style="color: #dc2626; font-weight: 900; font-size: 12px;">دکاندار حضرات متوجہ ہوں!</span> ہمارے کسی بھی نمائندے کو بغیر بل کے ادائیگیاں (ادھار کی ادائیگی) نہ کی جائیں، بصورتِ دیگر دکاندار خود ذمہ دار ہوگا۔ مال وصول کرتے وقت اچھی طرح چیک کر لیں، بعد میں اسٹاک میں کمی بیشی کا کوئی بھی کلیم (دعوٰی) قابلِ قبول نہیں ہوگا۔
            </p>
        </div>

        <!-- Developer Footer -->
        <div style="margin-top:25px; border-top:1px solid #eee; padding-top:12px; text-align:center; font-size:9px; color:#aaa;">
            <p style="margin:0; font-weight:bold; color:#888;">Software Developed by Abdul Rafay</p>
            <p style="margin:4px 0 0;">WhatsApp: 03000358189 / 03710273699</p>
        </div>
    </div>
</div>

<script>
    const allTxns = <?= json_encode($ledger) ?>;
    const salesMap = <?= json_encode($sales_map) ?>;
    const saleItemsMap = <?= json_encode($sale_items_grouped) ?>;
    const returnItemsMap = <?= json_encode($return_items_grouped) ?>;
    const productsMap = <?= json_encode($products_map) ?>;
    const initialBalance = <?= $total_due ?>;
    const canEdit = <?= json_encode(isRole('Admin')) ?>;
    const availableUnits = <?= json_encode($units) ?>;
    let currentPage_Ledger = 1;
    const pageSize_Ledger = 200;

    const formatCurrency = (amount) => 'Rs.' + new Intl.NumberFormat('en-US').format(amount);

    function renderTable() {
        const dateFromVal = document.getElementById('dateFrom').value;
        const dateToVal = document.getElementById('dateTo').value;
        let filteredInfo = filterTransactions(allTxns, dateFromVal, dateToVal);
        const { finalTxns, openingBalance, stats } = filteredInfo;
        const totalPages = Math.ceil(finalTxns.length / pageSize_Ledger);
        if (totalPages > 0 && currentPage_Ledger > totalPages) currentPage_Ledger = totalPages;
        if (currentPage_Ledger < 1) currentPage_Ledger = 1;

        document.getElementById('statTotalDue').innerText = formatCurrency(stats.balance);
        const startIndex = (currentPage_Ledger - 1) * pageSize_Ledger;
        const pageRows = finalTxns.slice(startIndex, startIndex + pageSize_Ledger);
        document.getElementById('ledgerBody').innerHTML = generateTableRows(pageRows, openingBalance, dateFromVal, false);
        renderLedgerPagination(finalTxns.length);
        document.getElementById('printBody').innerHTML = generateTableRows(finalTxns, openingBalance, dateFromVal, true, stats);
    }

    function changePageLedger(page) {
        const dateFromVal = document.getElementById('dateFrom').value;
        const dateToVal = document.getElementById('dateTo').value;
        const filteredInfo = filterTransactions(allTxns, dateFromVal, dateToVal);
        const totalPages = Math.max(1, Math.ceil(filteredInfo.finalTxns.length / pageSize_Ledger));
        const nextPage = Math.max(1, Math.min(parseInt(page, 10) || 1, totalPages));
        if (nextPage === currentPage_Ledger) return;
        currentPage_Ledger = nextPage;
        renderTable();
        document.getElementById('ledgerBody')?.closest('.overflow-x-hidden')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function renderLedgerPagination(totalItems) {
        const container = document.getElementById('ledgerPagination');
        if (!container) return;
        const totalPages = Math.ceil(totalItems / pageSize_Ledger);
        if (totalPages <= 1) {
            container.innerHTML = '';
            return;
        }

        let html = '<div class="flex items-center justify-between gap-4"><div class="text-xs font-bold text-gray-400 uppercase tracking-widest">';
        html += 'Showing ' + (((currentPage_Ledger - 1) * pageSize_Ledger) + 1) + ' to ' + Math.min(currentPage_Ledger * pageSize_Ledger, totalItems) + ' of ' + totalItems + ' entries';
        html += '</div><div class="flex items-center gap-1">';
        html += '<button type="button" onclick="changePageLedger(' + (currentPage_Ledger - 1) + ')" ' + (currentPage_Ledger === 1 ? 'disabled' : '') + ' class="w-10 h-10 flex items-center justify-center rounded-xl border border-gray-100 bg-white text-gray-500 hover:bg-gray-50 transition active:scale-95 disabled:opacity-30 disabled:pointer-events-none shadow-sm"><i class="fas fa-chevron-left text-xs"></i></button>';

        for (let i = 1; i <= totalPages; i++) {
            if (i === 1 || i === totalPages || (i >= currentPage_Ledger - 2 && i <= currentPage_Ledger + 2)) {
                html += '<button type="button" onclick="changePageLedger(' + i + ')" class="w-10 h-10 flex items-center justify-center rounded-xl border ' + (i === currentPage_Ledger ? 'bg-primary text-white border-primary shadow-lg shadow-teal-900/10' : 'bg-white text-gray-600 border-gray-100 hover:bg-gray-50') + ' font-bold text-xs transition active:scale-95 shadow-sm">' + i + '</button>';
            } else if (i === currentPage_Ledger - 3 || i === currentPage_Ledger + 3) {
                html += '<span class="px-2 text-gray-400">...</span>';
            }
        }

        html += '<button type="button" onclick="changePageLedger(' + (currentPage_Ledger + 1) + ')" ' + (currentPage_Ledger === totalPages ? 'disabled' : '') + ' class="w-10 h-10 flex items-center justify-center rounded-xl border border-gray-100 bg-white text-gray-500 hover:bg-gray-50 transition active:scale-95 disabled:opacity-30 disabled:pointer-events-none shadow-sm"><i class="fas fa-chevron-right text-xs"></i></button>';
        html += '</div></div>';
        container.innerHTML = html;
    }

    function filterTransactions(txns, fromDate, toDate) {
        let opening = 0, validTxns = [], rangeDebit = 0, rangeCredit = 0, rangeDiscount = 0;
        let sorted = [...txns].sort((a, b) => a.date < b.date ? -1 : (a.date > b.date ? 1 : 0));
        sorted.forEach(t => {
            const tDate = t.date.substring(0, 10);
            if (fromDate && tDate < fromDate) opening += parseFloat(t.debit || 0) - parseFloat(t.credit || 0) - parseFloat(t.discount || 0);
            else if (!toDate || tDate <= toDate) validTxns.push(t);
        });
        let running = opening;
        validTxns.forEach(t => {
            running += parseFloat(t.debit || 0) - parseFloat(t.credit || 0) - parseFloat(t.discount || 0);
            rangeDebit += parseFloat(t.debit || 0);
            rangeCredit += parseFloat(t.credit || 0);
            rangeDiscount += parseFloat(t.discount || 0);
            t.current_running_balance = running;
        });
        return { finalTxns: validTxns.reverse(), openingBalance: opening, stats: { totalDebit: rangeDebit, totalCredit: rangeCredit, totalDiscount: rangeDiscount, balance: running } };
    }

    function getProductsText(t) {
        if (t.type === 'Sale' && t.sale_id) {
            const items = saleItemsMap[t.sale_id] || [];
            if (items.length > 0) {
                const itemsText = items.map(item => {
                    const p = productsMap[item.product_id];
                    return `${p ? p.name : 'Product'} (x${item.quantity})`;
                }).join('; ');
                return `${t.description}: ${itemsText}`;
            }
        }
        if (t.type === 'Return' && t.return_id) {
            const items = returnItemsMap[t.return_id] || [];
            if (items.length > 0) {
                const itemsText = items.map(item => {
                    const p = productsMap[item.product_id];
                    return `${p ? p.name : 'Product'} (x${item.quantity})`;
                }).join('; ');
                return `${t.description}: ${itemsText}`;
            }
        }
        return t.description;
    }

    function getProductsHtml(t, isPrint) {
        if (t.type === 'Sale' && t.sale_id) {
            const items = saleItemsMap[t.sale_id] || [];
            if (isPrint && items.length > 0) {
                let html = `<table style="width:100%;border-collapse:collapse;font-size:8px;line-height:1.2;table-layout:fixed;">`;
                html += `<tr style="font-weight:bold;text-transform:uppercase;font-size:7px;"><td style="padding:1px 3px;width:140px;">NAME</td><td style="padding:1px 3px;width:50px;">QTY</td><td style="padding:1px 3px;color:#0d9488;width:50px;">PRICE</td><td style="padding:1px 3px;color:#0d9488;width:55px;">TOTAL</td></tr>`;
                items.forEach(item => {
                    const p = productsMap[item.product_id];
                    const pName = p ? p.name : 'Product';
                    const unit = p ? (p.unit || 'Peace') : 'Peace';
                    const price = parseFloat(item.total_price) / parseFloat(item.quantity || 1);
                    html += `<tr>
                                <td style="padding:1px 3px;font-weight:bold;color:#000;white-space:nowrap!important;overflow:hidden;text-overflow:ellipsis;">${pName}</td>
                                <td style="padding:1px 3px;white-space:nowrap!important;color:#b45309;font-weight:bold;">x ${item.quantity} ${unit}</td>
                                <td style="padding:1px 3px;color:#0d9488;font-weight:bold;">Rs.${Math.round(price).toLocaleString()}</td>
                                <td style="padding:1px 3px;color:#0d9488;font-weight:bold;">Rs.${Math.round(item.total_price).toLocaleString()}</td>
                             </tr>`;
                });
                html += `</table>`;
                return html;
            }
            let html = `<div class="flex flex-col w-full max-w-full bg-gray-50/50 rounded-xl border border-gray-200 p-2 shadow-inner">
                            <div class="flex justify-between text-[7px] font-black text-gray-700 uppercase tracking-[0.2em] border-b border-gray-200 pb-1.5 mb-2 px-1">
                                <span class="flex-1">Item Description</span>
                                <span class="w-10 text-center">QTY</span>
                                <span class="w-20 text-right">Amount</span>
                            </div>
                            <div class="custom-scrollbar" style="max-height:150px;overflow-y:auto;">`;
            
            html += items.map(item => {
                const p = productsMap[item.product_id];
                const pName = p ? p.name : 'Product';
                return `<div class="flex items-center text-[10px] border-b border-gray-200/50 py-1.5 last:border-0 gap-2 px-1 hover:bg-white/50 transition-colors rounded-md group/item" style="white-space:nowrap;">
                            <span class="font-bold text-gray-800 leading-tight group-hover/item:text-black transition-colors overflow-hidden text-ellipsis" style="white-space:nowrap;min-width:0;flex:1 1 0%;" title="${pName}">${pName}</span>
                            <span class="text-amber-700 font-black w-10 text-center bg-amber-100/50 rounded py-0.5 px-1.5 border border-amber-200 shadow-sm shadow-amber-900/5 flex-shrink-0">x${item.quantity}</span>
                            <span class="font-black text-blue-700 text-right flex-shrink-0 tabular-nums">${formatCurrency(item.total_price)}</span>
                        </div>`;
            }).join('');
            
            html += `</div></div>`;
            return html;
        }
        
        if (t.type === 'Return' && t.return_id) {
            const items = returnItemsMap[t.return_id] || [];
            if (isPrint && items.length > 0) {
                let html = `<table style="width:100%;border-collapse:collapse;font-size:8px;line-height:1.2;table-layout:fixed;border:1px solid #fecaca;background:#fff5f5;">`;
                html += `<tr style="font-weight:bold;text-transform:uppercase;font-size:7px;background:#fee2e2;"><td style="padding:1px 3px;width:140px;color:#991b1b;">RETURNED ITEM</td><td style="padding:1px 3px;width:50px;color:#991b1b;">QTY</td><td style="padding:1px 3px;color:#991b1b;width:50px;">PRICE</td><td style="padding:1px 3px;color:#991b1b;width:55px;">REFUND</td></tr>`;
                items.forEach(item => {
                    const p = productsMap[item.product_id];
                    const pName = p ? p.name : 'Product';
                    const unit = p ? (p.unit || 'Peace') : 'Peace';
                    const price = parseFloat(item.total_price) / parseFloat(item.quantity || 1);
                    html += `<tr>
                                <td style="padding:1px 3px;font-weight:bold;color:#111;white-space:nowrap!important;overflow:hidden;text-overflow:ellipsis;">${pName}</td>
                                <td style="padding:1px 3px;white-space:nowrap!important;color:#b45309;font-weight:bold;">x ${item.quantity} ${unit}</td>
                                <td style="padding:1px 3px;color:#444;font-weight:bold;">Rs.${Math.round(price).toLocaleString()}</td>
                                <td style="padding:1px 3px;color:#dc2626;font-weight:bold;">Rs.${Math.round(item.total_price).toLocaleString()}</td>
                             </tr>`;
                });
                html += `</table>`;
                return html;
            }
            let html = `<div class="flex flex-col w-full max-w-full bg-red-50/50 rounded-xl border border-red-100 p-2 shadow-inner">
                            <div class="flex justify-between text-[7px] font-black text-red-700 uppercase tracking-[0.2em] border-b border-red-100 pb-1.5 mb-2 px-1">
                                <span class="flex-1">Returned Items</span>
                                <span class="w-10 text-center">QTY</span>
                                <span class="w-20 text-right">Refund</span>
                            </div>
                            <div class="custom-scrollbar" style="max-height:150px;overflow-y:auto;">`;
            
            html += items.map(item => {
                const p = productsMap[item.product_id];
                const pName = p ? p.name : 'Product';
                return `<div class="flex items-center text-[10px] border-b border-red-100/50 py-1.5 last:border-0 gap-2 px-1 hover:bg-white/50 transition-colors rounded-md group/item" style="white-space:nowrap;">
                            <span class="font-bold text-gray-800 leading-tight group-hover/item:text-black transition-colors overflow-hidden text-ellipsis" style="white-space:nowrap;min-width:0;flex:1 1 0%;" title="${pName}">${pName}</span>
                            <span class="text-amber-700 font-black w-10 text-center bg-amber-100/50 rounded py-0.5 px-1.5 border border-amber-200 shadow-sm shadow-amber-900/5 flex-shrink-0">x${item.quantity}</span>
                            <span class="font-black text-red-600 text-right flex-shrink-0 tabular-nums">${formatCurrency(item.total_price)}</span>
                        </div>`;
            }).join('');
            
            html += `</div></div>`;
            return html;
        }
        return isPrint ? `<span style="font-weight:bold;">${t.description}</span>` : t.description;
    }

    function generateTableRows(list, opening, fromDate, isPrint, stats = null) {
        let html = '';
        if (opening !== 0) html += `<tr class="bg-gray-50/50"><td colspan="${isPrint ? 8 : 8}" class="p-4 text-xs font-bold text-gray-500 uppercase" ${isPrint ? 'style="padding:10px;border:1px solid #eee;font-weight:bold;color:#666;"' : ''}>Opening Balance</td><td class="p-4 text-right font-black text-red-600" ${isPrint ? 'style="padding:10px;border:1px solid #eee;text-align:right;font-weight:bold;color:#e11d48;"' : ''}>${formatCurrency(opening)}</td>${isPrint ? '' : '<td class="p-4"></td>'}</tr>`;
        list.forEach((t, i) => {
            const sn = (currentPage_Ledger - 1) * pageSize_Ledger + i + 1;
            if (isPrint) {
                const printDate = new Date(t.date.substring(0,10));
                const dateStr = printDate.toLocaleDateString('en-GB', {day:'2-digit', month:'short', year:'numeric'});
                const discountVal = parseFloat(t.discount || 0);
                const saleRemarksP = (t.type === 'Sale' && t.sale_id && salesMap[t.sale_id] && salesMap[t.sale_id].remarks) ? salesMap[t.sale_id].remarks : '';
                const baseRefText = t.description && t.description !== '-' ? t.description : (t.sale_id ? `Sale #${t.sale_id}` : (t.type === 'Payment' ? 'Payment Received' : '-'));
                const payTypeP = t.payment_type || (t.type === 'Payment' || parseFloat(t.credit || 0) > 0 ? 'Cash' : '');
                let refText = baseRefText;
                if (payTypeP && (t.type === 'Payment' || parseFloat(t.credit || 0) > 0)) {
                    refText += ` <span style="font-weight:bold;color:#0d9488;">(by ${payTypeP})</span>`;
                }
                if (saleRemarksP) {
                    refText += `<br><em style="color:#555;font-size:8px;">${saleRemarksP}</em>`;
                }
                const dueDateStr = t.due_date || '-';
                const runningBalStr = formatCurrency(t.current_running_balance);
                html += `<tr style="vertical-align:top;border-bottom:1px solid #eee;">`;
                html += `<td style="padding:5px;border:1px solid #eee;text-align:center;color:#999;font-size:9px;">${sn}</td>`;
                html += `<td style="padding:5px;border:1px solid #eee;font-size:9px;white-space:nowrap!important;">${dateStr}</td>`;
                html += `<td style="padding:5px;border:1px solid #eee;">${getProductsHtml(t, true)}</td>`;
                html += `<td style="padding:5px;border:1px solid #eee;text-align:right;color:#0d9488;font-weight:bold;font-size:9px;">${t.debit > 0 ? formatCurrency(t.debit) : '-'}</td>`;
                html += `<td style="padding:5px;border:1px solid #eee;text-align:right;color:#0d9488;font-weight:bold;font-size:9px;">${t.credit > 0 ? formatCurrency(t.credit) : '-'}</td>`;
                html += `<td style="padding:5px;border:1px solid #eee;text-align:right;color:#d97706;font-size:9px;">${discountVal > 0 ? formatCurrency(discountVal) : '-'}</td>`;
                html += `<td style="padding:5px;border:1px solid #eee;font-size:9px;">${refText}</td>`;
                html += `<td style="padding:5px;border:1px solid #eee;font-size:9px;text-align:center;white-space:nowrap!important;">${dueDateStr}</td>`;
                html += `<td style="padding:5px;border:1px solid #eee;text-align:right;color:#e11d48;font-weight:bold;font-size:9px;white-space:nowrap!important;">${runningBalStr}</td>`;
                html += `</tr>`;
            } else {
                const rowBorder = t.debit > 0 ? 'border-l-red-500' : 'border-l-emerald-500';
                const rowBg = t.debit > 0 ? 'hover:bg-red-50/20' : 'hover:bg-emerald-50/20';
                const typeIcon = t.debit > 0 ? '<i class="fas fa-shopping-cart text-red-300"></i>' : '<i class="fas fa-hand-holding-usd text-emerald-300"></i>';
                
                const payType = t.payment_type || (t.type === 'Payment' || parseFloat(t.credit || 0) > 0 ? 'Cash' : '');
                const payTypeIcon = payType === 'Cheque' ? 'fas fa-money-check-alt' : (payType === 'Online' ? 'fas fa-globe' : 'fas fa-money-bill-wave');
                const payTypeBadge = (payType && (t.type === 'Payment' || parseFloat(t.credit || 0) > 0)) 
                    ? `<span class="text-[10px] font-black text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-200 w-fit flex items-center gap-1 shadow-sm mt-0.5"><i class="${payTypeIcon} text-emerald-500"></i> By ${payType}</span>` 
                    : '';
                const proofBadge = t.payment_proof 
                    ? `<a href="../uploads/payments/${t.payment_proof}" target="_blank" class="text-[9px] font-bold text-blue-600 hover:text-blue-800 bg-blue-50 px-2 py-0.5 rounded border border-blue-100 w-fit flex items-center gap-1 mt-0.5"><i class="fas fa-paperclip text-blue-500"></i> View Proof</a>` 
                    : '';

                html += `<tr class="${rowBg} transition-all border-b border-gray-100 last:border-0 border-l-4 ${rowBorder} group">
                            <td class="p-3 text-center align-top">
                                <span class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-gray-200 text-gray-700 text-[10px] font-black group-hover:bg-gray-300 group-hover:text-black transition-colors shadow-inner">${sn}</span>
                            </td>
                            <td class="p-3 align-top">
                                <div class="flex flex-col">
                                    <span class="text-[10px] font-black text-gray-900 tracking-tighter">${new Date(t.date).toLocaleDateString('en-GB', {day:'2-digit', month:'short'})}</span>
                                    <span class="text-[9px] font-bold text-gray-600 mt-0.5">${new Date(t.date).getFullYear()}</span>
                                </div>
                            </td>
                            <td class="p-3 align-top overflow-hidden">
                                ${getProductsHtml(t, false)}
                            </td>
                            <td class="p-3 text-right align-top tabular-nums">
                                ${t.debit > 0 ? `<span class="font-black text-gray-900 text-sm tracking-tighter">${formatCurrency(t.debit)}</span>` : '<span class="text-gray-400 font-bold">-</span>'}
                            </td>
                            <td class="p-3 text-right align-top tabular-nums">
                                ${t.credit > 0 ? `<span class="font-black text-emerald-700 text-sm tracking-tighter">${formatCurrency(t.credit)}</span>` : '<span class="text-gray-400 font-bold">-</span>'}
                            </td>
                            <td class="p-3 text-right align-top tabular-nums">
                                ${t.discount > 0 ? `<span class="font-black text-amber-700 text-sm tracking-tighter">${formatCurrency(t.discount)}</span>` : '<span class="text-gray-400 font-bold">-</span>'}
                            </td>
                            <td class="p-3 align-top overflow-hidden">
                                <div class="flex flex-col gap-1">
                                    <div class="flex items-center gap-2">
                                        <span class="opacity-60 group-hover:opacity-100 transition-opacity">${typeIcon}</span>
                                        <span class="text-[10px] font-bold text-gray-500">${t.description}</span>
                                    </div>
                                    ${payTypeBadge}
                                    ${proofBadge}
                                    ${(t.type === 'Sale' && t.sale_id && salesMap[t.sale_id] && salesMap[t.sale_id].remarks) ? `<span class="text-[10px] font-bold text-gray-700 bg-gray-50 px-2 py-0.5 rounded border border-gray-100 max-w-[180px] truncate" title="${salesMap[t.sale_id].remarks}">${salesMap[t.sale_id].remarks}</span>` : ''}
                                </div>
                            </td>
                            <td class="p-3 text-center align-top whitespace-nowrap">
                                <span class="text-[10px] font-bold ${t.due_date ? 'text-red-500 bg-red-50 px-2 py-0.5 rounded-full border border-red-100' : 'text-gray-300'}">${t.due_date || '-'}</span>
                            </td>
                            <td class="p-3 text-right font-black text-red-600 bg-red-50/10 align-top tabular-nums group-hover:bg-red-50/20 transition-colors shadow-inner">
                                <span class="text-sm tracking-tighter">${formatCurrency(t.current_running_balance)}</span>
                            </td>
                            <td class="p-3 text-center align-top">
                                <div class="flex justify-center space-x-1">
                                    ${canEdit ? `
                                        <button onclick="prepareEdit('${t.id}')" class="w-8 h-8 flex items-center justify-center text-blue-400 hover:bg-blue-50 rounded-full transition active:scale-90" title="Edit">
                                            <i class="fas fa-edit text-xs"></i>
                                        </button>
                                        <button onclick="confirmDelete('customer_ledger.php?id=<?= $cid ?>&delete_txn=${encodeURIComponent(t.id)}')" class="w-8 h-8 rounded-full hover:bg-red-50 text-red-300 hover:text-red-500 transition-all active:scale-90" title="Delete Entry">
                                            <i class="fas fa-trash-alt text-xs"></i>
                                        </button>
                                    ` : '-'}
                                </div>
                            </td>
                        </tr>`;
            }
        });

        if (isPrint && stats) {
            html += `<tr style="border-top:2px solid #ddd; font-weight:bold; background:#fcfcfc;">`;
            html += `<td colspan="3" style="padding:8px; text-align:right; border:1px solid #ddd; text-transform:uppercase; font-size:10px; color:#666;">Total Debit / Credit / Discount:</td>`;
            html += `<td style="padding:8px; text-align:right; border:1px solid #ddd; color:#e11d48; font-size:11px;">${formatCurrency(stats.totalDebit)}</td>`;
            html += `<td style="padding:8px; text-align:right; border:1px solid #ddd; color:#0d9488; font-size:11px;">${formatCurrency(stats.totalCredit)}</td>`;
            html += `<td style="padding:8px; text-align:right; border:1px solid #ddd; color:#d97706; font-size:11px;">${formatCurrency(stats.totalDiscount)}</td>`;
            html += `<td style="padding:8px; border:1px solid #ddd; font-size:9px; color:#aaa;">Overall Summary</td>`;
            html += `<td style="padding:8px; border:1px solid #ddd; font-size:9px; text-align:center;">-</td>`;
            html += `<td style="padding:8px; text-align:right; border:1px solid #ddd; color:#e11d48; font-size:11px; font-weight:bold;">${formatCurrency(stats.balance)}</td>`;
            html += `</tr>`;
            html += `<tr><td colspan="9" style="padding:0; border:none;"><div style="display:flex; justify-content:flex-end; padding:20px 0;"><div style="border:1px solid #eee; display:flex; align-items:center;"><div style="background:#f8f8f8; padding:10px 20px; font-weight:bold; color:#e11d48; text-transform:uppercase; font-size:12px; border-right:1px solid #eee;">OUTSTANDING BALANCE:</div><div style="padding:10px 30px; font-size:20px; font-weight:bold; color:#e11d48;">${formatCurrency(stats.balance)}</div></div></div></td></tr>`;
        }

        return html || '<tr><td colspan="10" class="p-10 text-center text-gray-400">No transactions found.</td></tr>';
    }

    function toggleDownloadDropdown() {
        const menu = document.getElementById('downloadMenu');
        if (!menu) return;
        const isHidden = menu.classList.contains('hidden');
        if (isHidden) { menu.classList.remove('hidden'); setTimeout(() => { menu.classList.remove('scale-95', 'opacity-0'); menu.classList.add('scale-100', 'opacity-100'); }, 10); }
        else { menu.classList.remove('scale-100', 'opacity-100'); menu.classList.add('scale-95', 'opacity-0'); setTimeout(() => menu.classList.add('hidden'), 200); }
    }

    function exportToExcel() {
        const dateFromVal = document.getElementById('dateFrom').value;
        const dateToVal = document.getElementById('dateTo').value;
        let filteredInfo = filterTransactions(allTxns, dateFromVal, dateToVal);
        const { finalTxns, stats } = filteredInfo;
        
        let csv = "\ufeffSr#,Date,Description,Debit,Credit,Discount,Balance\n";
        const exportData = [...finalTxns].reverse(); 
        
        exportData.forEach((t, i) => {
            const desc = getProductsText(t).replace(/"/g, '""');
            csv += `${i+1},${t.date.substring(0,10)},"${desc}",${t.debit},${t.credit},${t.discount},${t.current_running_balance}\n`;
        });
        
        csv += `\n-,-,TOTALS,${stats.totalDebit},${stats.totalCredit},${stats.totalDiscount},${stats.balance}\n`;
        
        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement("a");
        link.href = URL.createObjectURL(blob);
        link.download = `Ledger_<?= $customer['name'] ?>_${new Date().toISOString().split('T')[0]}.csv`;
        link.click();
    }

    function printReport() {
        const win = window.open('', '_blank');
        const fileName = `Ledger_<?= str_replace([" ", "'", "\""], "_", $customer['name']) ?>_<?= date('d_M_Y') ?>`;
        win.document.write('<html><head><title>' + fileName + '</title><style>body{font-family:sans-serif;margin:0;padding:0;}</style></head><body>' + document.getElementById('printableArea').innerHTML + '</body></html>');
        win.document.close(); win.focus(); setTimeout(() => { win.print(); win.close(); }, 500);
    }

    function resetLedgerPage() {
        currentPage_Ledger = 1;
    }

    function applyLedgerDateFilter() {
        resetLedgerPage();
        renderTable();
    }

    function applyQuickDate(v) {
        const today = new Date(); let s, e = today;
        if (v === 'today') s = today;
        else if (v === 'this_month') s = new Date(today.getFullYear(), today.getMonth(), 1);
        else if (v === 'last_month') { s = new Date(today.getFullYear(), today.getMonth() - 1, 1); e = new Date(today.getFullYear(), today.getMonth(), 0); }
        else if (v === 'all_time') { s = ''; e = ''; }
        document.getElementById('dateFrom').value = s ? s.toISOString().split('T')[0] : '';
        document.getElementById('dateTo').value = e ? e.toISOString().split('T')[0] : '';
        resetLedgerPage();
        renderTable();
    }

    function clearFilters() { document.getElementById('dateFrom').value = ''; document.getElementById('dateTo').value = ''; resetLedgerPage(); renderTable(); }
    
    function openTxnModal(t) { 
        document.getElementById('modalTxnId').value = '';
        document.getElementById('modalTxnType').value = (t === 'Advance' ? 'Payment' : t); 
        document.getElementById('modalIsAdvance').value = (t === 'Advance' ? '1' : '0'); 
        document.getElementById('modalTxnDate').value = new Date().toISOString().split('T')[0];
        document.getElementById('modalTxnAmount').value = '';
        document.getElementById('modalTxnDiscount').value = '';
        document.getElementById('modalTxnNotes').value = '';
        document.getElementById('modalDueDate').value = '';
        document.getElementById('modalPaymentType').value = 'Cash';
        document.getElementById('modalExistingProof').value = '';
        
        document.getElementById('modalDebtAmount').innerText = formatCurrency(allTxns.reduce((acc, curr) => acc + parseFloat(curr.debit||0) - parseFloat(curr.credit||0) - parseFloat(curr.discount||0), 0)); 
        document.getElementById('txnModalTitle').innerText = (t === 'Advance' ? 'Add Advance Payment' : (t === 'Payment' ? 'Receive Payment' : 'Record Outstanding Debt'));
        document.getElementById('txnModal').classList.remove('hidden'); 
    }

    function prepareEdit(id) {
        const txn = allTxns.find(t => t.id == id);
        if (txn) editTxn(txn);
    }

    function editTxn(data) {
        document.getElementById('modalTxnId').value = data.id;
        document.getElementById('modalTxnType').value = data.type;
        document.getElementById('modalTxnDate').value = data.date.substring(0, 10);
        document.getElementById('modalTxnAmount').value = (parseFloat(data.debit) > 0) ? data.debit : data.credit;
        document.getElementById('modalTxnDiscount').value = data.discount || 0;
        document.getElementById('modalTxnNotes').value = data.description;
        document.getElementById('modalDueDate').value = data.due_date || '';
        document.getElementById('modalPaymentType').value = data.payment_type || 'Cash';
        document.getElementById('modalExistingProof').value = data.payment_proof || '';
        
        document.getElementById('txnModalTitle').innerText = "Edit " + data.type;
        document.getElementById('txnModal').classList.remove('hidden');
    }

    function closeTxnModal() { document.getElementById('txnModal').classList.add('hidden'); }
    
    window.handlePayInFull = function(checked) {
        const debtVal = allTxns.reduce((acc, curr) => acc + parseFloat(curr.debit||0) - parseFloat(curr.credit||0) - parseFloat(curr.discount||0), 0);
        const amountInput = document.getElementById('modalTxnAmount');
        const discountInput = document.getElementById('modalTxnDiscount');
        if (checked) {
            const currentDiscount = parseFloat(discountInput.value || 0);
            amountInput.value = Math.max(0, debtVal - currentDiscount).toFixed(2);
        } else {
            amountInput.value = '';
        }
    };

    window.syncAmountAndDiscount = function() {
        const checkbox = document.getElementById('payInFullCheckbox');
        const amountInput = document.getElementById('modalTxnAmount');
        const discountInput = document.getElementById('modalTxnDiscount');
        const amt = parseFloat(amountInput.value || 0);
        const disc = parseFloat(discountInput.value || 0);
        const debtVal = allTxns.reduce((acc, curr) => acc + parseFloat(curr.debit||0) - parseFloat(curr.credit||0) - parseFloat(curr.discount||0), 0);

        if (checkbox && checkbox.checked) {
            amountInput.value = Math.max(0, debtVal - disc).toFixed(2);
        }
    };

    function validateTransaction() {
        const type = document.getElementById('modalTxnType').value;
        const isAdvance = document.getElementById('modalIsAdvance').value === '1';
        const amountInput = document.getElementById('modalTxnAmount');
        const discountInput = document.getElementById('modalTxnDiscount');
        const amt = parseFloat(amountInput.value || 0);
        const disc = parseFloat(discountInput.value || 0);
        
        if (amt <= 0) {
            alert("Amount must be greater than zero.");
            return false;
        }
        
        if (disc < 0) {
            alert("Discount cannot be negative.");
            return false;
        }
        
        if (type === 'Payment' && !isAdvance) {
            const debtVal = allTxns.reduce((acc, curr) => acc + parseFloat(curr.debit||0) - parseFloat(curr.credit||0) - parseFloat(curr.discount||0), 0);
            if ((amt + disc) > debtVal + 0.1) {
                if (!confirm("Total (Amount + Discount) is greater than the outstanding debt. Are you sure you want to proceed?")) {
                    return false;
                }
            }
        }
        return true;
    }
    
    function openLinkModal() {
        document.getElementById('linkModal').classList.remove('hidden');
        document.getElementById('dealerSearch').value = '';
        filterDealers('');
    }

    function closeLinkModal() {
        document.getElementById('linkModal').classList.add('hidden');
    }

    function filterDealers(query) {
        const items = document.querySelectorAll('.dealer-item');
        items.forEach(item => {
            const name = item.getAttribute('data-name') || '';
            item.style.display = name.includes(query.toLowerCase()) ? '' : 'none';
        });
    }

    async function handleLink(dealerId, isLinked) {
        const action = isLinked ? 'Unlink' : 'Link';
        const payload = isLinked ? '' : dealerId; // empty string = unlink

        try {
            const formData = new FormData();
            formData.append('customer_id', '<?= $cid ?>');
            formData.append('dealer_id', payload);

            const res = await fetch('../actions/link_dealer.php', { method: 'POST', body: formData });
            const json = await res.json();

            if (json.success) {
                window.location.reload();
            } else {
                alert('Error: ' + json.message);
            }
        } catch (e) {
            alert('Request failed. Please try again.');
        }
    }

    // Close link modal when clicking outside
    document.getElementById('linkModal')?.addEventListener('click', function(e) {
        if (e.target === this) closeLinkModal();
    });

    function confirmDelete(url) { 
        showConfirm("Are you sure you want to delete this transaction?", function() {
            window.location.href = url;
        }, "Confirm Delete");
    }
    document.addEventListener('click', (e) => { const d = document.getElementById('downloadDropdown'); const m = document.getElementById('downloadMenu'); if (d && !d.contains(e.target) && m) { m.classList.add('hidden'); } });
    document.addEventListener('DOMContentLoaded', renderTable);
</script>

<?php include '../includes/footer.php'; ?>
