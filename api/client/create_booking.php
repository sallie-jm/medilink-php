<?php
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

$clientId       = intval($input["client_id"] ?? 0);
$patientName    = trim($input["patient_name"] ?? "");
$dateOfBirth    = trim($input["date_of_birth"] ?? "");
$sex            = strtolower(trim($input["sex"] ?? ""));
$lastHospital   = trim($input["last_hospital"] ?? "");
$serviceIds     = $input["service_ids"] ?? [];
$conditionIds   = $input["condition_ids"] ?? [];
$otherCondition = trim($input["other_condition"] ?? "");
$latitude       = floatval($input["latitude"] ?? 0);
$longitude      = floatval($input["longitude"] ?? 0);
$address        = trim($input["address"] ?? "");

/* VALIDATION */
if ($clientId <= 0) {
    echo json_encode(["success" => false, "message" => "Client ID is required"]);
    exit;
}
if ($patientName === "" || !preg_match("/^[A-Za-z\s'\-\.]+$/u", $patientName)) {
    echo json_encode(["success" => false, "message" => "Invalid patient name"]);
    exit;
}
$dobObj = DateTime::createFromFormat("Y-m-d", $dateOfBirth);
if (!$dobObj || $dobObj->format("Y-m-d") !== $dateOfBirth) {
    echo json_encode(["success" => false, "message" => "Invalid date of birth"]);
    exit;
}
if (!in_array($sex, ["male", "female", "other"])) {
    echo json_encode(["success" => false, "message" => "Invalid sex"]);
    exit;
}
if (!is_array($serviceIds) || count($serviceIds) === 0) {
    echo json_encode(["success" => false, "message" => "Please select at least one service"]);
    exit;
}
if ($latitude === 0.0 && $longitude === 0.0) {
    echo json_encode(["success" => false, "message" => "Location is required"]);
    exit;
}

$database = new Database();
$db = $database->connect();
if (!$db) {
    echo json_encode(["success" => false, "message" => "Database connection failed"]);
    exit;
}

try {
    // Verify client
    $c = $db->prepare("SELECT id FROM clients WHERE id = :id LIMIT 1");
    $c->execute([":id" => $clientId]);
    if (!$c->fetch()) {
        echo json_encode(["success" => false, "message" => "Client not found"]);
        exit;
    }

    // Reuse or create patient
    $find = $db->prepare(
        "SELECT id FROM patients
         WHERE client_id = :cid AND full_name = :n AND date_of_birth = :d
         LIMIT 1"
    );
    $find->execute([":cid" => $clientId, ":n" => $patientName, ":d" => $dateOfBirth]);
    $existing = $find->fetch();

    if ($existing) {
        $patientId = (int)$existing["id"];
        if ($lastHospital !== "") {
            $db->prepare("UPDATE patients SET last_hospital_attended = :h WHERE id = :id")
               ->execute([":h" => $lastHospital, ":id" => $patientId]);
        }
    } else {
        $ins = $db->prepare(
            "INSERT INTO patients
             (client_id, full_name, date_of_birth, sex, last_hospital_attended)
             VALUES (:cid, :n, :d, :s, :h)"
        );
        $ins->execute([
            ":cid" => $clientId,
            ":n" => $patientName,
            ":d" => $dateOfBirth,
            ":s" => $sex,
            ":h" => $lastHospital !== "" ? $lastHospital : null,
        ]);
        $patientId = (int)$db->lastInsertId();
    }

    // Attach conditions (each condition id -> notes)
    $insCond = $db->prepare(
        "INSERT INTO patient_conditions (patient_id, condition_id, notes)
         VALUES (:pid, :cid, :notes)
         ON DUPLICATE KEY UPDATE notes = :notes2"
    );
    foreach ($conditionIds as $cid) {
        $cidInt = intval($cid);
        if ($cidInt <= 0) continue;

        // Look up condition name — if it's "Other", use the free text
        $nameQ = $db->prepare("SELECT name FROM medical_conditions WHERE id = :id LIMIT 1");
        $nameQ->execute([":id" => $cidInt]);
        $nameRow = $nameQ->fetch();
        $notes = $nameRow && strtolower($nameRow["name"]) === "other"
            ? $otherCondition
            : ($nameRow ? $nameRow["name"] : "");

        $insCond->execute([
            ":pid" => $patientId,
            ":cid" => $cidInt,
            ":notes" => $notes,
            ":notes2" => $notes,
        ]);
    }

    // Create request
    $db->prepare(
        "INSERT INTO service_requests
         (client_id, patient_id, latitude, longitude, address_text, status)
         VALUES (:cid, :pid, :lat, :lng, :addr, 'pending')"
    )->execute([
        ":cid" => $clientId,
        ":pid" => $patientId,
        ":lat" => $latitude,
        ":lng" => $longitude,
        ":addr" => $address !== "" ? $address : null,
    ]);
    $requestId = (int)$db->lastInsertId();

    // Attach services
    $insSvc = $db->prepare(
        "INSERT INTO request_services (request_id, service_id, fee)
         VALUES (:rid, :sid, 0.00)"
    );
    $validCount = 0;
    foreach ($serviceIds as $sid) {
        $sidInt = intval($sid);
        if ($sidInt <= 0) continue;
        $exists = $db->prepare("SELECT id FROM services WHERE id = :id AND is_active = 1 LIMIT 1");
        $exists->execute([":id" => $sidInt]);
        if ($exists->fetch()) {
            $insSvc->execute([":rid" => $requestId, ":sid" => $sidInt]);
            $validCount++;
        }
    }

    if ($validCount === 0) {
        $db->prepare("DELETE FROM service_requests WHERE id = :id")->execute([":id" => $requestId]);
        echo json_encode(["success" => false, "message" => "No valid services selected"]);
        exit;
    }

    // Broadcast to nearby practitioners
    $radiusKm = 15.0;
    $findP = $db->prepare(
        "SELECT id,
                (6371 * ACOS(
                    COS(RADIANS(:la1)) * COS(RADIANS(latitude)) *
                    COS(RADIANS(longitude) - RADIANS(:lo1)) +
                    SIN(RADIANS(:la2)) * SIN(RADIANS(latitude))
                )) AS distance_km
         FROM medical_practitioners
         WHERE is_active = 1
           AND verification_status = 'verified'
           AND latitude IS NOT NULL
           AND longitude IS NOT NULL
         HAVING distance_km <= :rad
         ORDER BY distance_km ASC
         LIMIT 50"
    );
    $findP->bindValue(":la1", $latitude);
    $findP->bindValue(":la2", $latitude);
    $findP->bindValue(":lo1", $longitude);
    $findP->bindValue(":rad", $radiusKm);
    $findP->execute();
    $practitioners = $findP->fetchAll(PDO::FETCH_ASSOC);

    $broadcastCount = 0;
    if (count($practitioners) > 0) {
        $insB = $db->prepare(
            "INSERT INTO request_broadcasts
             (request_id, practitioner_id, distance_km, status)
             VALUES (:rid, :pid, :d, 'sent')"
        );
        foreach ($practitioners as $p) {
            $insB->execute([
                ":rid" => $requestId,
                ":pid" => $p["id"],
                ":d" => $p["distance_km"],
            ]);
            $broadcastCount++;
        }
        $db->prepare("UPDATE service_requests SET status = 'broadcasting' WHERE id = :id")
           ->execute([":id" => $requestId]);
    } else {
        $db->prepare("UPDATE service_requests SET status = 'no_practitioner_found' WHERE id = :id")
           ->execute([":id" => $requestId]);
    }

    echo json_encode([
        "success" => true,
        "message" => "Request created successfully",
        "request_id" => $requestId,
        "patient_id" => $patientId,
        "practitioners_found" => $broadcastCount,
        "status" => $broadcastCount > 0 ? "broadcasting" : "no_practitioner_found",
    ]);

} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to create booking: " . $e->getMessage()
    ]);
}