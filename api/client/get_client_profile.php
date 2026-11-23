<?php

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

require_once "../../config/database.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    echo json_encode([
        "success" => false,
        "message" => "Invalid request method"
    ]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);

if (!$input) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid request data"
    ]);
    exit;
}

$clientId = intval($input["client_id"] ?? 0);

if ($clientId <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "Client ID is required"
    ]);
    exit;
}

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);
    exit;
}

try {

    $stmt = $db->prepare(
        "SELECT
            id,
            first_name,
            second_name,
            surname,
            phone,
            email,
            created_at
         FROM clients
         WHERE id = :id
         LIMIT 1"
    );

    $stmt->execute([":id" => $clientId]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        echo json_encode([
            "success" => false,
            "message" => "Client not found"
        ]);
        exit;
    }

    echo json_encode([
        "success" => true,
        "client" => $row
    ]);

} catch (PDOException $e) {

    echo json_encode([
        "success" => false,
        "message" => "Unable to fetch profile"
    ]);
}