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

$requestId      = intval($input["request_id"] ?? 0);
$practitionerId = intval($input["practitioner_id"] ?? 0);

if ($requestId <= 0 || $practitionerId <= 0) {
    echo json_encode(["success" => false, "message" => "Missing required fields"]);
    exit;
}

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode(["success" => false, "message" => "Database connection failed"]);
    exit;
}

try {
    // Mark this practitioner's broadcast as ignored
    $stmt = $db->prepare(
        "UPDATE request_broadcasts
         SET status = 'ignored', responded_at = NOW()
         WHERE request_id = :rid
           AND practitioner_id = :pid
           AND status IN ('sent','viewed')"
    );
    $stmt->execute([":rid" => $requestId, ":pid" => $practitionerId]);

    if ($stmt->rowCount() === 0) {
        echo json_encode([
            "success" => false,
            "message" => "Request not available or already handled"
        ]);
        exit;
    }

    echo json_encode([
        "success" => true,
        "message" => "Request declined",
    ]);

} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to decline request"
    ]);
}