<?php

error_reporting(0);
ini_set('display_errors', 0);

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET");
header("Access-Control-Allow-Headers: Content-Type");

require_once "../../config/database.php";

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    echo json_encode(["success" => false, "message" => "Invalid request method"]);
    exit;
}

$practitionerId = intval($_GET["practitioner_id"] ?? 0);

if ($practitionerId <= 0) {
    echo json_encode(["success" => false, "message" => "Practitioner ID is required"]);
    exit;
}

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode(["success" => false, "message" => "Database connection failed"]);
    exit;
}

try {

    // -------------------------------------------
    // Practitioner coordinates for distance calc
    // -------------------------------------------
    $p = $db->prepare(
        "SELECT id, latitude, longitude
         FROM medical_practitioners
         WHERE id = :id
           AND is_active = 1
           AND verification_status = 'verified'
         LIMIT 1"
    );
    $p->execute([":id" => $practitionerId]);
    $practitioner = $p->fetch(PDO::FETCH_ASSOC);

    if (!$practitioner) {
        echo json_encode([
            "success" => false,
            "message" => "Practitioner not found or not verified"
        ]);
        exit;
    }

    $pLat = $practitioner["latitude"];
    $pLng = $practitioner["longitude"];

    // -------------------------------------------
    // Requests that have an active broadcast to this
    // practitioner (sent / viewed, not yet responded)
    // -------------------------------------------
    $stmt = $db->prepare(
        "SELECT
            sr.id                AS request_id,
            sr.client_id,
            sr.patient_id,
            sr.latitude,
            sr.longitude,
            sr.address_text,
            sr.status            AS request_status,
            sr.total_amount,
            sr.created_at,
            p.full_name          AS patient_name,
            p.sex                AS patient_sex,
            p.date_of_birth      AS patient_dob,
            p.last_hospital_attended,
            c.first_name,
            c.second_name,
            c.surname,
            c.phone              AS client_phone,
            rb.id                AS broadcast_id,
            rb.status            AS broadcast_status,
            rb.sent_at,
            rb.distance_km       AS stored_distance_km
         FROM request_broadcasts rb
         INNER JOIN service_requests sr ON sr.id = rb.request_id
         INNER JOIN patients p          ON p.id = sr.patient_id
         INNER JOIN clients c           ON c.id = sr.client_id
         WHERE rb.practitioner_id = :pid
           AND rb.status IN ('sent','viewed')
           AND sr.status IN ('broadcasting','practitioner_selected','pending')
         ORDER BY rb.sent_at DESC
         LIMIT 100"
    );
    $stmt->execute([":pid" => $practitionerId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($rows) === 0) {
        echo json_encode([
            "success" => true,
            "requests" => [],
        ]);
        exit;
    }

    // Collect request IDs
    $requestIds = array_map(fn($r) => intval($r["request_id"]), $rows);
    $in = implode(",", array_fill(0, count($requestIds), "?"));

    // -------------------------------------------
    // Services for each request
    // -------------------------------------------
    $svcStmt = $db->prepare(
        "SELECT rs.request_id, s.id AS service_id, s.name
         FROM request_services rs
         INNER JOIN services s ON s.id = rs.service_id
         WHERE rs.request_id IN ($in)"
    );
    $svcStmt->execute($requestIds);
    $servicesByRequest = [];
    foreach ($svcStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $servicesByRequest[intval($s["request_id"])][] = [
            "id" => intval($s["service_id"]),
            "name" => $s["name"],
        ];
    }

    // -------------------------------------------
    // Conditions for each patient
    // -------------------------------------------
    $patientIds = array_values(array_unique(array_map(
        fn($r) => intval($r["patient_id"]),
        $rows
    )));
    $pidIn = implode(",", array_fill(0, count($patientIds), "?"));

    $condStmt = $db->prepare(
        "SELECT pc.patient_id, mc.id AS condition_id, mc.name, pc.notes
         FROM patient_conditions pc
         INNER JOIN medical_conditions mc ON mc.id = pc.condition_id
         WHERE pc.patient_id IN ($pidIn)"
    );
    $condStmt->execute($patientIds);
    $conditionsByPatient = [];
    foreach ($condStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $conditionsByPatient[intval($c["patient_id"])][] = [
            "id" => intval($c["condition_id"]),
            "name" => $c["name"],
            "notes" => $c["notes"],
        ];
    }

    // -------------------------------------------
    // Recalculate distance with live practitioner coords
    // -------------------------------------------
    function haversineKm($lat1, $lng1, $lat2, $lng2)
    {
        $R = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLng / 2) ** 2;
        return 2 * $R * asin(sqrt($a));
    }

    // -------------------------------------------
    // Assemble response
    // -------------------------------------------
    $requests = [];
    foreach ($rows as $r) {
        $patientId = intval($r["patient_id"]);
        $requestId = intval($r["request_id"]);

        $clientName = trim(
            ($r["first_name"] ?? "") . " " .
            ($r["second_name"] ?? "") . " " .
            ($r["surname"] ?? "")
        );

        $distance = null;
        if ($pLat !== null && $pLng !== null &&
            $r["latitude"] !== null && $r["longitude"] !== null) {
            $distance = round(haversineKm(
                floatval($pLat), floatval($pLng),
                floatval($r["latitude"]), floatval($r["longitude"])
            ), 2);
        } elseif ($r["stored_distance_km"] !== null) {
            $distance = round(floatval($r["stored_distance_km"]), 2);
        }

        $requests[] = [
            "request_id"       => $requestId,
            "client_id"        => intval($r["client_id"]),
            "client_name"      => $clientName !== "" ? $clientName : "Client",
            "client_phone"     => $r["client_phone"],
            "patient_id"       => $patientId,
            "patient_name"     => $r["patient_name"],
            "patient_sex"      => $r["patient_sex"],
            "patient_dob"      => $r["patient_dob"],
            "last_hospital"    => $r["last_hospital_attended"],
            "address_text"     => $r["address_text"],
            "latitude"         => floatval($r["latitude"]),
            "longitude"        => floatval($r["longitude"]),
            "distance_km"      => $distance,
            "status"           => $r["request_status"],
            "broadcast_status" => $r["broadcast_status"],
            "total_amount"     => floatval($r["total_amount"]),
            "created_at"       => $r["created_at"],
            "services"         => $servicesByRequest[$requestId] ?? [],
            "conditions"       => $conditionsByPatient[$patientId] ?? [],
        ];
    }

    echo json_encode([
        "success" => true,
        "requests" => $requests,
    ]);

} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to load incoming requests"
    ]);
}