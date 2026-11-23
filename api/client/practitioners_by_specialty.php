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

$specialtyId = intval($input["specialty_id"] ?? 0);

if ($specialtyId <= 0) {
    echo json_encode(["success" => false, "message" => "Specialty ID is required"]);
    exit;
}

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode(["success" => false, "message" => "Database connection failed"]);
    exit;
}

try {
    // Confirm specialty exists
    $sp = $db->prepare("SELECT id, name FROM specialties WHERE id = :id LIMIT 1");
    $sp->execute([":id" => $specialtyId]);
    $specialty = $sp->fetch(PDO::FETCH_ASSOC);

    if (!$specialty) {
        echo json_encode(["success" => false, "message" => "Specialty not found"]);
        exit;
    }

    $stmt = $db->prepare(
        "SELECT
            id,
            full_name,
            passport_photo,
            qualification,
            license_number,
            current_work_station,
            college_name,
            graduation_year,
            sex
         FROM medical_practitioners
         WHERE specialty_id = :sid
           AND verification_status = 'verified'
           AND is_active = 1
         ORDER BY full_name"
    );
    $stmt->execute([":sid" => $specialtyId]);

    $practitioners = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        "success" => true,
        "specialty" => $specialty,
        "default_fee" => 5000.00,
        "practitioners" => $practitioners,
    ]);
} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to load practitioners"
    ]);
}