<?php
// Suppress warnings so only clean JSON is returned
error_reporting(0);
ini_set('display_errors', 0);

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET");

require_once "../../config/database.php";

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
    $services = $db->query(
        "SELECT id, name, default_fee
         FROM services
         WHERE is_active = 1
           AND service_type = 'home_care'
         ORDER BY name"
    )->fetchAll(PDO::FETCH_ASSOC);

    $conditions = $db->query(
        "SELECT id, name FROM medical_conditions ORDER BY name"
    )->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        "success" => true,
        "services" => $services,
        "conditions" => $conditions,
    ]);
} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to load booking options: " . $e->getMessage()
    ]);
}