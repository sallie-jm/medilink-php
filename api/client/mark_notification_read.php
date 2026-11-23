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

$userId       = intval($input["user_id"] ?? 0);
$userType     = strtolower(trim($input["user_type"] ?? "client"));
$notificationId = intval($input["notification_id"] ?? 0);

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
    if ($notificationId > 0) {
        // Mark one
        $stmt = $db->prepare(
            "UPDATE notifications
             SET is_read = 1
             WHERE id = :id
               AND user_type = :user_type
               AND user_id = :user_id"
        );
        $stmt->execute([
            ":id" => $notificationId,
            ":user_type" => $userType,
            ":user_id" => $userId,
        ]);
        echo json_encode([
            "success" => true,
            "message" => "Notification marked as read",
        ]);
    } else {
        // Mark all
        $stmt = $db->prepare(
            "UPDATE notifications
             SET is_read = 1
             WHERE user_type = :user_type
               AND user_id = :user_id
               AND is_read = 0"
        );
        $stmt->execute([
            ":user_type" => $userType,
            ":user_id" => $userId,
        ]);
        echo json_encode([
            "success" => true,
            "message" => "All notifications marked as read",
        ]);
    }

} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to update notifications"
    ]);
}