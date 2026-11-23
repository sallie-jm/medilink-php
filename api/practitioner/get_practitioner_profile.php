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

$input = json_decode(
    file_get_contents("php://input"),
    true
);

if (!$input) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid request data"
    ]);
    exit;
}

$practitionerId = intval($input["practitioner_id"] ?? 0);

if ($practitionerId <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "Practitioner ID is required"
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
            p.id,
            p.full_name,
            p.passport_photo,
            p.qualification,
            s.name AS specialty,
            p.license_number,
            p.date_of_birth,
            p.sex,
            p.current_work_station,
            p.college_name,
            p.graduation_year,
            p.phone,
            p.email,
            p.verification_status,
            p.is_active,
            p.created_at
         FROM medical_practitioners p
         LEFT JOIN specialties s
            ON s.id = p.specialty_id
         WHERE p.id = :id
         LIMIT 1"
    );

    $stmt->execute([":id" => $practitionerId]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        echo json_encode([
            "success" => false,
            "message" => "Practitioner not found"
        ]);
        exit;
    }

    echo json_encode([
        "success" => true,
        "practitioner" => $row
    ]);

} catch (PDOException $e) {

    echo json_encode([
        "success" => false,
        "message" => "Unable to fetch profile"
    ]);
}