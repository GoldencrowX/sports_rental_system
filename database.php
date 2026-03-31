<?php
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "sports_rental_system";
$port = 3306;

$conn = new mysqli($servername, $username, $password, $dbname, $port);
if ($conn->connect_error) {
    // แทนที่จะพ่น HTML ให้ส่ง JSON error
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed: " . $conn->connect_error
    ]);
    exit;
}
?>