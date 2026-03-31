<?php
// ==============================
// 0. CONFIG
// ==============================
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// JSON header
header('Content-Type: application/json');

// session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// database
require_once '../../database.php';

if (!$conn) {
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);
    exit;
}

// ==============================
// 2. AUTH CHECK
// ==============================
if (!isset($_SESSION["staff_id"]) || !isset($_SESSION["branch_id"])) {
    echo json_encode(["success" => false, "message" => "Unauthorized"]);
    exit;
}

$branchId = $conn->real_escape_string($_SESSION["branch_id"]);

// ==============================
// 3. GET FILTERS
// ==============================
$range       = $_GET['range'] ?? 'all';
$userType    = $_GET['user_type'] ?? '';    
$facultyId   = $_GET['faculty_id'] ?? '';
$year        = $_GET['year'] ?? '';
$bookingType = $_GET['booking_type'] ?? ''; 
$startDate   = $_GET['start_date'] ?? '';
$endDate     = $_GET['end_date'] ?? '';

// ==============================
// 4. BUILD WHERE CLAUSES
// ==============================
$whereClauses = ["b.branch_id = '$branchId'", "b.booking_status_id != 6"];

if ($range === '7days') $whereClauses[] = "b.pickup_time >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
elseif ($range === '30days') $whereClauses[] = "b.pickup_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
elseif ($range === 'custom' && $startDate && $endDate) {
    $s = $conn->real_escape_string($startDate);
    $e = $conn->real_escape_string($endDate);
    $whereClauses[] = "DATE(b.pickup_time) BETWEEN '$s' AND '$e'";
}

if ($bookingType === 'online') $whereClauses[] = "b.booking_type_id = 1";
elseif ($bookingType === 'walkin') $whereClauses[] = "b.booking_type_id = 2";

if ($userType !== '') {
    if ($userType === 'student') { $whereClauses[] = "c.customer_type = 'student'"; $whereClauses[] = "c.branch_id = b.branch_id"; }
    elseif ($userType === 'general') { $whereClauses[] = "c.customer_type = 'general'"; $whereClauses[] = "c.branch_id = b.branch_id"; }
    elseif ($userType === 'external') { $whereClauses[] = "(c.branch_id != b.branch_id OR c.branch_id IS NULL)"; }
}

if ($facultyId !== '') { 
    $whereClauses[] = "c.faculty_id = " . intval($facultyId);
    $whereClauses[] = "c.customer_type = 'student'";
    $whereClauses[] = "c.branch_id = '$branchId'";
}

if ($year !== '') {
    $whereClauses[] = "c.study_year = " . intval($year);
    $whereClauses[] = "c.customer_type = 'student'";
    $whereClauses[] = "c.branch_id = '$branchId'";
}

$whereSql = "WHERE " . implode(" AND ", $whereClauses);

// ==============================
// 5. HELPER FUNCTION QUERY
// ==============================
function fetch_assoc_safe($conn, $sql) {
    $res = $conn->query($sql);
    if (!$res) throw new Exception("Database query error: " . $conn->error);
    return $res->fetch_assoc();
}

// ==============================
// 6. KPI
// ==============================
try {
    $kpiRes = fetch_assoc_safe($conn, "
        SELECT 
            COUNT(DISTINCT b.customer_id) as total_users,
            COUNT(DISTINCT b.booking_id) as total_bookings,
            SUM(bd.price_at_booking * bd.quantity) as total_revenue 
        FROM bookings b
        LEFT JOIN booking_details bd ON b.booking_id = bd.booking_id
        LEFT JOIN customers c ON b.customer_id = c.customer_id
        $whereSql
    ");

    // Utilization
    $totalAssets = fetch_assoc_safe($conn, "
        SELECT 
            (SELECT COUNT(*) FROM equipment_instances WHERE branch_id='$branchId') + 
            (SELECT COUNT(*) FROM venues WHERE branch_id='$branchId') as total
    ")['total'];

    $usedAssets = fetch_assoc_safe($conn, "
        SELECT COUNT(DISTINCT COALESCE(bd.equipment_id, bd.venue_id)) as used 
        FROM booking_details bd 
        JOIN bookings b ON bd.booking_id = b.booking_id 
        LEFT JOIN customers c ON b.customer_id = c.customer_id
        $whereSql
    ")['used'];

    $utilRate = ($totalAssets > 0) ? ($usedAssets / $totalAssets) * 100 : 0;

    // Booking trend
$trendLabels = [];
$trendValues = [];

// แก้ไข query ให้ถูกต้องกับ ONLY_FULL_GROUP_BY
$trendRes = $conn->query("
    SELECT 
        DATE_FORMAT(b.pickup_time, '%b') as month_name, 
        COUNT(DISTINCT b.booking_id) as count 
    FROM bookings b 
    LEFT JOIN customers c ON b.customer_id = c.customer_id
    $whereSql 
    AND b.pickup_time >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
    GROUP BY YEAR(b.pickup_time), MONTH(b.pickup_time)
    ORDER BY YEAR(b.pickup_time), MONTH(b.pickup_time) ASC
");

while ($r = $trendRes->fetch_assoc()) {
    $trendLabels[] = $r['month_name'];
    $trendValues[] = (int)$r['count'];
}

    // Booking source
    $sourceRes = fetch_assoc_safe($conn, "
        SELECT 
            COUNT(DISTINCT CASE WHEN b.booking_type_id = 1 THEN b.booking_id END) as online,
            COUNT(DISTINCT CASE WHEN b.booking_type_id = 2 THEN b.booking_id END) as walkin
        FROM bookings b 
        LEFT JOIN customers c ON b.customer_id = c.customer_id
        $whereSql
    ");

    // Heatmap
    $heatmap = array_fill(1, 7, array_fill(8, 14, 0));
    $heatRes = $conn->query("
        SELECT DAYOFWEEK(b.pickup_time) as day, HOUR(b.pickup_time) as hour, COUNT(*) as count
        FROM bookings b
        LEFT JOIN customers c ON b.customer_id = c.customer_id
        $whereSql 
        AND HOUR(b.pickup_time) BETWEEN 8 AND 21
        GROUP BY day, hour
    ");
    while ($r = $heatRes->fetch_assoc()) {
        $heatmap[$r['day']][$r['hour']] = (int)$r['count'];
    }

    // ==============================
    // 7. RESPONSE JSON
    // ==============================
    echo json_encode([
        "success" => true,
        "branch_name" => $_SESSION["branch_name"] ?? 'Unknown',
        "kpi" => [
            "revenue" => number_format((float)($kpiRes['total_revenue'] ?? 0), 2),
            "users" => (int)$kpiRes['total_users'],
            "bookings" => (int)$kpiRes['total_bookings'],
            "util" => round($utilRate, 1)
        ],
        "charts" => [
            "trend" => ["labels"=>$trendLabels, "data"=>$trendValues],
            "source" => ["online"=>(int)$sourceRes['online'], "walkin"=>(int)$sourceRes['walkin']],
            "heatmap" => $heatmap
        ]
    ]);

} catch (Exception $e) {
    echo json_encode(["success"=>false, "message"=>$e->getMessage()]);
    exit;
}