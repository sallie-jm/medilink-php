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

$lat    = floatval($input["latitude"] ?? 0);
$lng    = floatval($input["longitude"] ?? 0);
$radius = floatval($input["radius_km"] ?? 30);

if ($lat === 0.0 && $lng === 0.0) {
    echo json_encode([
        "success" => false,
        "message" => "Location is required"
    ]);
    exit;
}

if ($radius <= 0 || $radius > 200) {
    $radius = 30;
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

    $stmt = $db->prepare(
        "SELECT
            id, name, phone, email, address, latitude, longitude,
            (6371 * ACOS(
                COS(RADIANS(:lat1)) * COS(RADIANS(latitude)) *
                COS(RADIANS(longitude) - RADIANS(:lng1)) +
                SIN(RADIANS(:lat2)) * SIN(RADIANS(latitude))
            )) AS distance_km
         FROM hospitals
         WHERE is_active = 1
           AND latitude IS NOT NULL
           AND longitude IS NOT NULL
         HAVING distance_km <= :radius
         ORDER BY distance_km ASC
         LIMIT 50"
    );

    $stmt->bindValue(":lat1", $lat);
    $stmt->bindValue(":lat2", $lat);
    $stmt->bindValue(":lng1", $lng);
    $stmt->bindValue(":radius", $radius);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $hospitals = array_map(function ($r) {
        return [
            "id"          => intval($r["id"]),
            "name"        => $r["name"],
            "phone"       => $r["phone"],
            "email"       => $r["email"],
            "address"     => $r["address"],
            "latitude"    => floatval($r["latitude"]),
            "longitude"   => floatval($r["longitude"]),
            "distance_km" => round(floatval($r["distance_km"]), 2),
        ];
    }, $rows);

    echo json_encode([
        "success"   => true,
        "hospitals" => $hospitals,
    ]);

} catch (Throwable $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to load nearby hospitals"
    ]);
}