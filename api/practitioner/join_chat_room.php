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

$practitionerId = intval($input["practitioner_id"] ?? 0);
$roomId         = intval($input["room_id"] ?? 0);

if ($practitionerId <= 0 || $roomId <= 0) {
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
    // Verify practitioner exists
    $p = $db->prepare(
        "SELECT id FROM medical_practitioners WHERE id = :id LIMIT 1"
    );
    $p->execute([":id" => $practitionerId]);
    if (!$p->fetch()) {
        echo json_encode(["success" => false, "message" => "Practitioner not found"]);
        exit;
    }

    // Verify room exists
    $r = $db->prepare(
        "SELECT id, name, description FROM practitioner_chat_rooms WHERE id = :id LIMIT 1"
    );
    $r->execute([":id" => $roomId]);
    $room = $r->fetch(PDO::FETCH_ASSOC);

    if (!$room) {
        echo json_encode(["success" => false, "message" => "Room not found"]);
        exit;
    }

    // Add member if not already present
    $db->prepare(
        "INSERT IGNORE INTO practitioner_chat_members (room_id, practitioner_id)
         VALUES (:room_id, :practitioner_id)"
    )->execute([
        ":room_id" => $roomId,
        ":practitioner_id" => $practitionerId,
    ]);

    echo json_encode([
        "success" => true,
        "message" => "Joined room",
        "room" => [
            "id" => intval($room["id"]),
            "name" => $room["name"],
            "description" => $room["description"],
        ],
    ]);

} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to join room"
    ]);
}