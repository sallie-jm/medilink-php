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

/* ============================================================
   INPUT
   ============================================================ */

$clientId       = intval($input["client_id"] ?? 0);
$patientName    = trim($input["patient_name"] ?? "");
$dateOfBirth    = trim($input["date_of_birth"] ?? "");
$sex            = strtolower(trim($input["sex"] ?? ""));
$lastHospital   = trim($input["last_hospital"] ?? "");
$knownCondition = trim($input["known_condition"] ?? "");
$services       = $input["services"] ?? [];
$latitude       = floatval($input["latitude"] ?? 0);
$longitude      = floatval($input["longitude"] ?? 0);

/* ============================================================
   VALIDATION
   ============================================================ */

if ($clientId <= 0) {
    echo json_encode(["success" => false, "message" => "Client ID is required"]);
    exit;
}

if ($patientName === "") {
    echo json_encode(["success" => false, "message" => "Patient name is required"]);
    exit;
}

if (!preg_match("/^[A-Za-z\s'\-\.]+$/u", $patientName)) {
    echo json_encode(["success" => false, "message" => "Invalid patient name"]);
    exit;
}

if ($dateOfBirth === "") {
    echo json_encode(["success" => false, "message" => "Date of birth is required"]);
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

if (!is_array($services) || count($services) === 0) {
    echo json_encode(["success" => false, "message" => "Please select at least one service"]);
    exit;
}

if ($latitude === 0.0 && $longitude === 0.0) {
    echo json_encode(["success" => false, "message" => "Location is required"]);
    exit;
}

/* ============================================================
   DB
   ============================================================ */

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode(["success" => false, "message" => "Database connection failed"]);
    exit;
}

try {

    // Verify client
    $check = $db->prepare("SELECT id FROM clients WHERE id = :id LIMIT 1");
    $check->execute([":id" => $clientId]);
    if (!$check->fetch()) {
        echo json_encode(["success" => false, "message" => "Client not found"]);
        exit;
    }

    /* --------------------------------------------------------
       REUSE OR CREATE PATIENT
       -------------------------------------------------------- */

    $findPatient = $db->prepare(
        "SELECT id FROM patients
         WHERE client_id = :cid
           AND full_name = :name
           AND date_of_birth = :dob
         LIMIT 1"
    );
    $findPatient->execute([
        ":cid" => $clientId,
        ":name" => $patientName,
        ":dob" => $dateOfBirth,
    ]);
    $existingPatient = $findPatient->fetch();

    if ($existingPatient) {
        $patientId = (int) $existingPatient["id"];

        // Update last hospital if provided
        if ($lastHospital !== "") {
            $db->prepare(
                "UPDATE patients SET last_hospital_attended = :h WHERE id = :id"
            )->execute([":h" => $lastHospital, ":id" => $patientId]);
        }

    } else {
        $insertPatient = $db->prepare(
            "INSERT INTO patients
             (client_id, full_name, date_of_birth, sex, last_hospital_attended)
             VALUES (:cid, :name, :dob, :sex, :hosp)"
        );
        $insertPatient->execute([
            ":cid" => $clientId,
            ":name" => $patientName,
            ":dob" => $dateOfBirth,
            ":sex" => $sex,
            ":hosp" => $lastHospital !== "" ? $lastHospital : null,
        ]);
        $patientId = (int) $db->lastInsertId();
    }

    /* --------------------------------------------------------
       CONDITION (optional)
       -------------------------------------------------------- */

    if ($knownCondition !== "") {

        // Try exact name match
        $cond = $db->prepare(
            "SELECT id FROM medical_conditions WHERE name = :n LIMIT 1"
        );
        $cond->execute([":n" => $knownCondition]);
        $condRow = $cond->fetch();

        $conditionId = null;

        if ($condRow) {
            $conditionId = (int) $condRow["id"];
        } else {
            // Fall back to "Other"
            $other = $db->prepare(
                "SELECT id FROM medical_conditions WHERE name = 'Other' LIMIT 1"
            );
            $other->execute();
            $otherRow = $other->fetch();
            if ($otherRow) {
                $conditionId = (int) $otherRow["id"];
            }
        }

        if ($conditionId !== null) {
            // Upsert patient_conditions (unique on patient_id + condition_id)
            $upsert = $db->prepare(
                "INSERT INTO patient_conditions
                 (patient_id, condition_id, notes)
                 VALUES (:pid, :cid, :notes)
                 ON DUPLICATE KEY UPDATE notes = :notes2"
            );
            $upsert->execute([
                ":pid" => $patientId,
                ":cid" => $conditionId,
                ":notes" => $knownCondition,
                ":notes2" => $knownCondition,
            ]);
        }
    }

    /* --------------------------------------------------------
       CREATE SERVICE REQUEST
       -------------------------------------------------------- */

    $insertRequest = $db->prepare(
        "INSERT INTO service_requests
         (client_id, patient_id, latitude, longitude, status)
         VALUES (:cid, :pid, :lat, :lng, 'pending')"
    );
    $insertRequest->execute([
        ":cid" => $clientId,
        ":pid" => $patientId,
        ":lat" => $latitude,
        ":lng" => $longitude,
    ]);

    $requestId = (int) $db->lastInsertId();

    /* --------------------------------------------------------
       ATTACH SERVICES (by name -> id)
       -------------------------------------------------------- */

    $findService = $db->prepare(
        "SELECT id FROM services WHERE name = :n AND is_active = 1 LIMIT 1"
    );
    $insertRequestService = $db->prepare(
        "INSERT INTO request_services (request_id, service_id, fee)
         VALUES (:rid, :sid, 0.00)"
    );

    $validServiceIds = [];

    foreach ($services as $serviceName) {
        $findService->execute([":n" => $serviceName]);
        $svc = $findService->fetch();
        if ($svc) {
            $sid = (int) $svc["id"];
            $insertRequestService->execute([
                ":rid" => $requestId,
                ":sid" => $sid,
            ]);
            $validServiceIds[] = $sid;
        }
    }

    if (count($validServiceIds) === 0) {
        // Rollback: delete orphan request
        $db->prepare("DELETE FROM service_requests WHERE id = :id")
           ->execute([":id" => $requestId]);

        echo json_encode([
            "success" => false,
            "message" => "No valid services selected"
        ]);
        exit;
    }

    /* --------------------------------------------------------
       BROADCAST TO NEARBY PRACTITIONERS
       -------------------------------------------------------- */

    // Find verified & active practitioners within radius
    // (simple bounding-box search on lat/lng — swap for haversine later)
    $radiusKm = 15.0;
    $latDelta = $radiusKm / 111.0;
    $lngDelta = $radiusKm / (111.0 * cos(deg2rad($latitude)));

    $findPractitioners = $db->prepare(
        "SELECT id,
                (6371 * ACOS(
                    COS(RADIANS(:lat1)) * COS(RADIANS(latitude)) *
                    COS(RADIANS(longitude) - RADIANS(:lng1)) +
                    SIN(RADIANS(:lat2)) * SIN(RADIANS(latitude))
                )) AS distance_km
         FROM medical_practitioners
         WHERE is_active = 1
           AND verification_status = 'verified'
           AND latitude IS NOT NULL
           AND longitude IS NOT NULL
         HAVING distance_km <= :radius
         ORDER BY distance_km ASC
         LIMIT 50"
    );
    $findPractitioners->bindValue(":lat1", $latitude);
    $findPractitioners->bindValue(":lat2", $latitude);
    $findPractitioners->bindValue(":lng1", $longitude);
    $findPractitioners->bindValue(":radius", $radiusKm);
    $findPractitioners->execute();

    $practitioners = $findPractitioners->fetchAll(PDO::FETCH_ASSOC);
    $broadcastCount = 0;

    if (count($practitioners) > 0) {
        $insertBroadcast = $db->prepare(
            "INSERT INTO request_broadcasts
             (request_id, practitioner_id, distance_km, status)
             VALUES (:rid, :pid, :dist, 'sent')"
        );

        foreach ($practitioners as $p) {
            $insertBroadcast->execute([
                ":rid" => $requestId,
                ":pid" => $p["id"],
                ":dist" => $p["distance_km"],
            ]);
            $broadcastCount++;
        }

        $db->prepare(
            "UPDATE service_requests SET status = 'broadcasting' WHERE id = :id"
        )->execute([":id" => $requestId]);
    } else {
        $db->prepare(
            "UPDATE service_requests SET status = 'no_practitioner_found' WHERE id = :id"
        )->execute([":id" => $requestId]);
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
        "message" => "Unable to create request: " . $e->getMessage()
    ]);
}