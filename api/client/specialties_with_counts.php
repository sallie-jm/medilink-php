<?php
error_reporting(0);
ini_set('display_errors', 0);

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET");

require_once "../../config/database.php";

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode(["success" => false, "message" => "Database connection failed"]);
    exit;
}

try {
    $stmt = $db->query(
        "SELECT
            s.id,
            s.name,
            s.description,
            COUNT(mp.id) AS practitioner_count
         FROM specialties s
         LEFT JOIN medical_practitioners mp
            ON mp.specialty_id = s.id
           AND mp.verification_status = 'verified'
           AND mp.is_active = 1
         GROUP BY s.id, s.name, s.description
         ORDER BY s.name"
    );

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        "success" => true,
        "specialties" => $rows,
    ]);
} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to load specialties"
    ]);
}