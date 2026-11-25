<?php

error_reporting(0);
ini_set('display_errors', 0);

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

// Handle CORS preflight
if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(204);
    exit;
}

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

$lat           = floatval($input["latitude"] ?? 0);
$lng           = floatval($input["longitude"] ?? 0);
$radius        = floatval($input["radius_km"] ?? 50);
$onlyAvailable = !empty($input["only_available"]);

if ($lat === 0.0 && $lng === 0.0) {
    echo json_encode([
        "success" => false,
        "message" => "Location is required"
    ]);
    exit;
}

if ($radius <= 0 || $radius > 300) {
    $radius = 50;
}

// Correct path from api/public/ to config/
require_once dirname(__DIR__, 2) . "/config/database.php";

try {
    $database = new Database();
    $db = $database->connect();

    if (!$db) {
        echo json_encode([
            "success" => false,
            "message" => "Database connection failed"
        ]);
        exit;
    }

    $sql =
        "SELECT
            id, provider_name, phone, plate_number,
            latitude, longitude, availability_status,
            (6371 * ACOS(
                COS(RADIANS(:lat1)) * COS(RADIANS(latitude)) *
                COS(RADIANS(longitude) - RADIANS(:lng1)) +
                SIN(RADIANS(:lat2)) * SIN(RADIANS(latitude))
            )) AS distance_km
         FROM ambulances
         WHERE is_active = 1
           AND latitude IS NOT NULL
           AND longitude IS NOT NULL";

    if ($onlyAvailable) {
        $sql .= " AND availability_status = 'available'";
    }

    $sql .= " HAVING distance_km <= :radius
              ORDER BY distance_km ASC
              LIMIT 50";

    $stmt = $db->prepare($sql);
    $stmt->bindValue(":lat1", $lat);
    $stmt->bindValue(":lat2", $lat);
    $stmt->bindValue(":lng1", $lng);
    $stmt->bindValue(":radius", $radius);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $ambulances = array_map(function ($r) {
        return [
            "id"                  => intval($r["id"]),
            "provider_name"       => $r["provider_name"],
            "phone"               => $r["phone"],
            "plate_number"        => $r["plate_number"],
            "latitude"            => floatval($r["latitude"]),
            "longitude"           => floatval($r["longitude"]),
            "availability_status" => $r["availability_status"],
            "distance_km"         => round(floatval($r["distance_km"]), 2),
        ];
    }, $rows);

    // Emergency numbers — always included, in case the client wants to
    // override its hard-coded list.
    $emergency = [
        ["label" => "National Emergency (Police/Fire)", "number" => "112"],
        ["label" => "Ambulance Service", "number" => "115"],
    ];

    echo json_encode([
        "success"    => true,
        "emergency"  => $emergency,
        "ambulances" => $ambulances,
    ]);

} catch (Throwable $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to load nearby ambulances"
    ]);
}