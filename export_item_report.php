<?php
// export_item_report.php - Native PhpSpreadsheet XLSX Exporter
session_start();
require_once 'config.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'admin' && $_SESSION['role'] !== 'super_admin')) {
    header("Location: index.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];

// Force branch validation (single-branch system: always the one branch)
$branch_id = getCurrentBranchId($conn, $user_id, $user_role);
$branch_name = getCurrentBranchName($conn, $branch_id);

// Filters
$item_name = isset($_GET['item']) ? trim($_GET['item']) : '';
$date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';

$where_clauses = ["t.branch_id = $branch_id"];
if (!empty($item_name)) {
    $safe_item = mysqli_real_escape_string($conn, $item_name);
    $where_clauses[] = "ti.product_name LIKE '%$safe_item%'";
}
if (!empty($date_from)) {
    $safe_from = mysqli_real_escape_string($conn, $date_from);
    $where_clauses[] = "DATE(t.transaction_date) >= '$safe_from'";
}
if (!empty($date_to)) {
    $safe_to = mysqli_real_escape_string($conn, $date_to);
    $where_clauses[] = "DATE(t.transaction_date) <= '$safe_to'";
}

$where_sql = implode(' AND ', $where_clauses);

// Query aggregated sales data
$query = "SELECT 
            COALESCE(NULLIF(NULLIF(ti.product_name, '0'), ''), p.name, ti.product_name) as product_name,
            SUM(CASE WHEN ti.sale_type = 'carton' THEN ti.quantity ELSE 0 END) as total_cartons,
            SUM(COALESCE(ti.pieces_count, ti.quantity)) as total_pieces,
            SUM(ti.subtotal) as total_amount,
            SUM(COALESCE(ti.buy_price * COALESCE(ti.pieces_count, ti.quantity), 0)) as total_cost,
            SUM(COALESCE(ti.item_profit, 0)) as total_profit,
            COUNT(DISTINCT ti.transaction_id) as transaction_count
          FROM transaction_items ti
          JOIN transactions t ON ti.transaction_id = t.id
          LEFT JOIN products p ON (ti.product_id = p.id AND p.id > 0)
          WHERE $where_sql
          GROUP BY COALESCE(NULLIF(NULLIF(ti.product_name, '0'), ''), p.name, ti.product_name)
          ORDER BY total_amount DESC";

$result = mysqli_query($conn, $query);

if (!class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

$spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('የምርቶች ሽያጭ');

$colCount = 8;
$widths = [8, 30, 16, 16, 14, 20, 20, 20];
foreach ($widths as $i => $w) {
    $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
    $sheet->getColumnDimension($colLetter)->setWidth($w);
}

// Date banner text
$date_info = "ሁሉም ቀናት";
if (!empty($date_from) && !empty($date_to)) {
    $date_info = "ከ $date_from እስከ $date_to";
} elseif (!empty($date_from)) {
    $date_info = "ከ $date_from ጀምሮ";
} elseif (!empty($date_to)) {
    $date_info = "እስከ $date_to ድረስ";
}
if (!empty($item_name)) {
    $date_info .= " | ቃል: '$item_name'";
}

$nextRow = renderExcelBannerReal($sheet, 'የምርቶች ሽያጭ እና ትርፍ ሪፖርት (Item Sales & Profit Report)', $branch_name, 'የቀን ክልል: ' . $date_info, 1, $colCount);

$headers = [
    '#', 
    'የምርት ስም (Product Name)', 
    'የተሸጠ ካርቶን (Cartons)', 
    'የተሸጠ ፍሬ (Pieces)', 
    'የግብይት ብዛት', 
    'ጠቅላላ ሽያጭ (ብር)', 
    'የመግዣ ወጪ (ብር)', 
    'የተጣራ ትርፍ (ብር)'
];
foreach ($headers as $i => $label) {
    $sheet->setCellValue([$i + 1, $nextRow], $label);
}
styleExcelHeaderRow($sheet, $nextRow, $colCount);
$r = $nextRow + 1;

$grand_cartons = 0;
$grand_pieces = 0;
$grand_amount = 0;
$grand_cost = 0;
$grand_profit = 0;
$grand_tx_count = 0;
$counter = 1;

if ($result && mysqli_num_rows($result) > 0) {
    while ($row = mysqli_fetch_assoc($result)) {
        $cartons = (float)($row['total_cartons'] ?? 0);
        $pieces = (float)($row['total_pieces'] ?? 0);
        $amt = (float)($row['total_amount'] ?? 0);
        $cost = (float)($row['total_cost'] ?? 0);
        $profit = (float)($row['total_profit'] ?? 0);
        $tx = (int)($row['transaction_count'] ?? 0);

        $grand_cartons += $cartons;
        $grand_pieces += $pieces;
        $grand_amount += $amt;
        $grand_cost += $cost;
        $grand_profit += $profit;
        $grand_tx_count += $tx;

        $sheet->setCellValue([1, $r], $counter++);
        $sheet->setCellValue([2, $r], $row['product_name']);
        $sheet->setCellValue([3, $r], $cartons);
        $sheet->setCellValue([4, $r], $pieces);
        $sheet->setCellValue([5, $r], $tx);
        $sheet->setCellValue([6, $r], $amt);
        $sheet->setCellValue([7, $r], $cost);
        $sheet->setCellValue([8, $r], $profit);

        $sheet->getStyle([3, $r])->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle([4, $r])->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle([6, $r])->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle([7, $r])->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle([8, $r])->getNumberFormat()->setFormatCode('#,##0.00');

        styleExcelDataRow($sheet, $r, $colCount, ($r % 2 === 0));
        $r++;
    }

    // Grand total row
    $sheet->setCellValue([1, $r], 'ጠቅላላ ድምር (TOTAL)');
    $sheet->setCellValue([3, $r], (float)$grand_cartons);
    $sheet->setCellValue([4, $r], (float)$grand_pieces);
    $sheet->setCellValue([5, $r], (int)$grand_tx_count);
    $sheet->setCellValue([6, $r], (float)$grand_amount);
    $sheet->setCellValue([7, $r], (float)$grand_cost);
    $sheet->setCellValue([8, $r], (float)$grand_profit);

    for ($c = 1; $c <= $colCount; $c++) {
        $cell = $sheet->getCell([$c, $r]);
        $cell->getStyle()->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('F59E0B');
        $cell->getStyle()->getFont()->setBold(true)->getColor()->setRGB('0F172A');
        if ($c == 3 || $c == 4 || $c == 6 || $c == 7 || $c == 8) {
            $cell->getStyle()->getNumberFormat()->setFormatCode('#,##0.00');
        }
    }
} else {
    $sheet->mergeCells([1, $r, $colCount, $r]);
    $sheet->setCellValue([1, $r], 'ምንም የምርት ሽያጭ መረጃ አልተገኘም');
    $sheet->getStyle([1, $r])->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
}

downloadExcelSpreadsheet($spreadsheet, 'item_sales_report_' . $branch_id . '_' . date('Y-m-d'));

