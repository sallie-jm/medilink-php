<?php

error_reporting(0);
ini_set('display_errors', 0);

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

require_once "../../config/database.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    echo json_encode(["success" => false, "message" => "Invalid request method"]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
if (!$input) {
    echo json_encode(["success" => false, "message" => "Invalid request data"]);
    exit;
}

$userId   = intval($input["user_id"] ?? 0);
$userType = strtolower(trim($input["user_type"] ?? "client"));

if ($userId <= 0) {
    echo json_encode(["success" => false, "message" => "User ID is required"]);
    exit;
}

if (!in_array($userType, ["client", "practitioner", "admin"])) {
    echo json_encode(["success" => false, "message" => "Invalid user type"]);
    exit;
}

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode(["success" => false, "message" => "Database connection failed"]);
    exit;
}

try {
    $stmt = $db->prepare(
        "SELECT id, title, message, notification_type, related_id, is_read, created_at
         FROM notifications
         WHERE user_type = :user_type
           AND user_id = :user_id
         ORDER BY is_read ASC, created_at DESC
         LIMIT 100"
    );
    $stmt->execute([
        ":user_type" => $userType,
        ":user_id" => $userId,
    ]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Count unread
    $unread = 0;
    foreach ($rows as $r) {
        if (intval($r["is_read"]) === 0) $unread++;
    }

    echo json_encode([
        "success" => true,
        "unread_count" => $unread,
        "notifications" => $rows,
    ]);

} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to load notifications"
    ]);
}