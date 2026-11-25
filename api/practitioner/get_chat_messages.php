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
$afterId        = intval($input["after_id"] ?? 0); // for incremental polling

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
    // Ensure the practitioner is a member of this room
    $m = $db->prepare(
        "SELECT id FROM practitioner_chat_members
         WHERE room_id = :rid AND practitioner_id = :pid
         LIMIT 1"
    );
    $m->execute([":rid" => $roomId, ":pid" => $practitionerId]);
    if (!$m->fetch()) {
        echo json_encode([
            "success" => false,
            "message" => "You must join the room first"
        ]);
        exit;
    }

    if ($afterId > 0) {
        // Only new messages
        $stmt = $db->prepare(
            "SELECT
                m.id,
                m.room_id,
                m.practitioner_id,
                m.message,
                m.attachment_path,
                m.created_at,
                p.full_name AS sender_name,
                p.passport_photo AS sender_photo
             FROM practitioner_chat_messages m
             INNER JOIN medical_practitioners p
                 ON p.id = m.practitioner_id
             WHERE m.room_id = :rid
               AND m.id > :after
             ORDER BY m.id ASC
             LIMIT 200"
        );
        $stmt->execute([
            ":rid" => $roomId,
            ":after" => $afterId,
        ]);
    } else {
        // Initial load — last 100 messages, reversed to oldest-first
        $stmt = $db->prepare(
            "SELECT * FROM (
                SELECT
                    m.id,
                    m.room_id,
                    m.practitioner_id,
                    m.message,
                    m.attachment_path,
                    m.created_at,
                    p.full_name AS sender_name,
                    p.passport_photo AS sender_photo
                FROM practitioner_chat_messages m
                INNER JOIN medical_practitioners p
                    ON p.id = m.practitioner_id
                WHERE m.room_id = :rid
                ORDER BY m.id DESC
                LIMIT 100
             ) AS recent
             ORDER BY id ASC"
        );
        $stmt->execute([":rid" => $roomId]);
    }

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $messages = [];
    foreach ($rows as $row) {
        $messages[] = [
            "id" => intval($row["id"]),
            "room_id" => intval($row["room_id"]),
            "practitioner_id" => intval($row["practitioner_id"]),
            "sender_name" => $row["sender_name"],
            "sender_photo" => $row["sender_photo"],
            "message" => $row["message"],
            "attachment_path" => $row["attachment_path"],
            "created_at" => $row["created_at"],
        ];
    }

    echo json_encode([
        "success" => true,
        "messages" => $messages,
    ]);

} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to load messages"
    ]);
}