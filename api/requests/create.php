<?php

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type");
header("Access-Control-Allow-Methods: POST, OPTIONS");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}

require_once "../../config/database.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);

    echo json_encode([
        "success" => false,
        "message" => "Only POST requests are allowed"
    ]);

    exit;
}

$data = json_decode(
    file_get_contents("php://input"),
    true
);

if (!is_array($data)) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Invalid request data"
    ]);

    exit;
}


// ==========================================================
// INPUT
// ==========================================================

$clientId = (int)($data["client_id"] ?? 0);

$patientName =
    trim($data["patient_name"] ?? "");

$dateOfBirth =
    trim($data["date_of_birth"] ?? "");

$sex =
    strtolower(trim($data["sex"] ?? ""));

$lastHospital =
    trim($data["last_hospital"] ?? "");

$knownCondition =
    trim($data["known_condition"] ?? "");

$latitude =
    isset($data["latitude"])
        ? (float)$data["latitude"]
        : null;

$longitude =
    isset($data["longitude"])
        ? (float)$data["longitude"]
        : null;

$addressText =
    trim($data["address_text"] ?? "");

$services =
    $data["services"] ?? [];

$searchRadiusKm = 15.00;


// ==========================================================
// VALIDATION
// ==========================================================

if ($clientId <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid client"
    ]);
    exit;
}

if ($patientName === "") {
    echo json_encode([
        "success" => false,
        "message" => "Patient name is required"
    ]);
    exit;
}

if (!in_array(
    $sex,
    ["male", "female", "other"],
    true
)) {
    echo json_encode([
        "success" => false,
        "message" => "Please select patient sex"
    ]);
    exit;
}

if ($latitude === null || $longitude === null) {
    echo json_encode([
        "success" => false,
        "message" => "Patient location is required"
    ]);
    exit;
}

if (
    !is_array($services) ||
    count($services) === 0
) {
    echo json_encode([
        "success" => false,
        "message" => "Please select at least one service"
    ]);
    exit;
}


$database = new Database();
$db = $database->connect();

if (!$db) {
    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);

    exit;
}


// ==========================================================
// BEGIN TRANSACTION
// ==========================================================

try {

    $db->beginTransaction();


    // ======================================================
    // VERIFY CLIENT
    // ======================================================

    $clientCheck = $db->prepare(
        "SELECT id
         FROM clients
         WHERE id = :client_id
           AND is_active = 1
         LIMIT 1"
    );

    $clientCheck->execute([
        ":client_id" => $clientId
    ]);

    if (!$clientCheck->fetch()) {
        throw new Exception(
            "Client account does not exist or is inactive"
        );
    }


    // ======================================================
    // CREATE PATIENT
    // ======================================================

    $patientInsert = $db->prepare(
        "INSERT INTO patients
        (
            client_id,
            full_name,
            date_of_birth,
            sex,
            last_hospital_attended
        )
        VALUES
        (
            :client_id,
            :full_name,
            :date_of_birth,
            :sex,
            :last_hospital
        )"
    );

    $patientInsert->execute([
        ":client_id" => $clientId,
        ":full_name" => $patientName,

        ":date_of_birth" =>
            $dateOfBirth !== ""
                ? $dateOfBirth
                : null,

        ":sex" => $sex,

        ":last_hospital" =>
            $lastHospital !== ""
                ? $lastHospital
                : null
    ]);

    $patientId =
        (int)$db->lastInsertId();


    // ======================================================
    // SAVE KNOWN MEDICAL CONDITION
    // ======================================================

    if ($knownCondition !== "") {

        $conditionQuery = $db->prepare(
            "SELECT id
             FROM medical_conditions
             WHERE LOWER(name) = LOWER(:name)
             LIMIT 1"
        );

        $conditionQuery->execute([
            ":name" => $knownCondition
        ]);

        $condition =
            $conditionQuery->fetch();

        $conditionId = null;
        $conditionNotes = null;

        if ($condition) {

            $conditionId =
                (int)$condition["id"];

        } else {

            // Use the "Other" condition
            $otherQuery = $db->query(
                "SELECT id
                 FROM medical_conditions
                 WHERE name = 'Other'
                 LIMIT 1"
            );

            $other =
                $otherQuery->fetch();

            if ($other) {
                $conditionId =
                    (int)$other["id"];

                $conditionNotes =
                    $knownCondition;
            }
        }

        if ($conditionId !== null) {

            $patientCondition =
                $db->prepare(
                    "INSERT INTO patient_conditions
                    (
                        patient_id,
                        condition_id,
                        notes
                    )
                    VALUES
                    (
                        :patient_id,
                        :condition_id,
                        :notes
                    )"
                );

            $patientCondition->execute([
                ":patient_id" => $patientId,
                ":condition_id" => $conditionId,
                ":notes" => $conditionNotes
            ]);
        }
    }


    // ======================================================
    // VALIDATE SERVICES
    // ======================================================

    $serviceIds = [];
    $totalAmount = 0;

    $serviceQuery = $db->prepare(
        "SELECT
            id,
            name,
            default_fee
         FROM services
         WHERE name = :name
           AND is_active = 1
           AND service_type = 'home_care'
         LIMIT 1"
    );

    foreach ($services as $serviceName) {

        $serviceName =
            trim((string)$serviceName);

        if ($serviceName === "") {
            continue;
        }

        $serviceQuery->execute([
            ":name" => $serviceName
        ]);

        $service =
            $serviceQuery->fetch();

        if (!$service) {
            continue;
        }

        $serviceIds[] = [
            "id" => (int)$service["id"],
            "fee" => (float)$service["default_fee"]
        ];

        $totalAmount +=
            (float)$service["default_fee"];
    }


    if (count($serviceIds) === 0) {
        throw new Exception(
            "No valid medical service was selected"
        );
    }


    // ======================================================
    // CREATE SERVICE REQUEST
    // ======================================================

    $requestInsert = $db->prepare(
        "INSERT INTO service_requests
        (
            client_id,
            patient_id,
            latitude,
            longitude,
            address_text,
            search_radius_km,
            status,
            total_amount
        )
        VALUES
        (
            :client_id,
            :patient_id,
            :latitude,
            :longitude,
            :address_text,
            :radius,
            'pending',
            :total_amount
        )"
    );

    $requestInsert->execute([
        ":client_id" => $clientId,
        ":patient_id" => $patientId,
        ":latitude" => $latitude,
        ":longitude" => $longitude,

        ":address_text" =>
            $addressText !== ""
                ? $addressText
                : null,

        ":radius" => $searchRadiusKm,
        ":total_amount" => $totalAmount
    ]);

    $requestId =
        (int)$db->lastInsertId();


    // ======================================================
    // SAVE REQUESTED SERVICES
    // ======================================================

    $requestServiceInsert =
        $db->prepare(
            "INSERT INTO request_services
            (
                request_id,
                service_id,
                fee
            )
            VALUES
            (
                :request_id,
                :service_id,
                :fee
            )"
        );


    foreach ($serviceIds as $service) {

        $requestServiceInsert->execute([
            ":request_id" => $requestId,
            ":service_id" => $service["id"],
            ":fee" => $service["fee"]
        ]);
    }


    // ======================================================
    // FIND VERIFIED ACTIVE PRACTITIONERS WITHIN 15 KM
    //
    // Haversine calculation
    // ======================================================

    $nearbyQuery = $db->prepare(
        "SELECT
            mp.id,
            mp.full_name,
            mp.qualification,
            mp.latitude,
            mp.longitude,

            (
                6371 *
                ACOS(
                    COS(RADIANS(:latitude1))
                    *
                    COS(RADIANS(mp.latitude))
                    *
                    COS(
                        RADIANS(mp.longitude)
                        -
                        RADIANS(:longitude)
                    )
                    +
                    SIN(RADIANS(:latitude2))
                    *
                    SIN(RADIANS(mp.latitude))
                )
            ) AS distance_km

         FROM medical_practitioners mp

         WHERE
            mp.verification_status = 'verified'
            AND mp.is_active = 1
            AND mp.latitude IS NOT NULL
            AND mp.longitude IS NOT NULL

         HAVING distance_km <= :radius

         ORDER BY distance_km ASC"
    );

    $nearbyQuery->execute([
        ":latitude1" => $latitude,
        ":latitude2" => $latitude,
        ":longitude" => $longitude,
        ":radius" => $searchRadiusKm
    ]);

    $nearbyPractitioners =
        $nearbyQuery->fetchAll();


    // ======================================================
    // NO PRACTITIONER FOUND
    // ======================================================

    if (count($nearbyPractitioners) === 0) {

        $updateRequest = $db->prepare(
            "UPDATE service_requests
             SET status = 'no_practitioner_found'
             WHERE id = :request_id"
        );

        $updateRequest->execute([
            ":request_id" => $requestId
        ]);

        $db->commit();

        echo json_encode([
            "success" => true,
            "request_id" => $requestId,
            "patient_id" => $patientId,
            "status" => "no_practitioner_found",
            "practitioners_found" => 0,
            "message" =>
                "NO AVAILABLE MP NEAR YOU"
        ]);

        exit;
    }


    // ======================================================
    // CREATE BROADCASTS
    // ======================================================

    $broadcastInsert =
        $db->prepare(
            "INSERT INTO request_broadcasts
            (
                request_id,
                practitioner_id,
                distance_km,
                status
            )
            VALUES
            (
                :request_id,
                :practitioner_id,
                :distance,
                'sent'
            )"
        );


    foreach ($nearbyPractitioners as $practitioner) {

        $broadcastInsert->execute([
            ":request_id" => $requestId,

            ":practitioner_id" =>
                $practitioner["id"],

            ":distance" =>
                round(
                    (float)$practitioner["distance_km"],
                    2
                )
        ]);


        // Practitioner notification
        $notification =
            $db->prepare(
                "INSERT INTO notifications
                (
                    user_type,
                    user_id,
                    title,
                    message,
                    notification_type,
                    related_id
                )
                VALUES
                (
                    'practitioner',
                    :user_id,
                    'New Medical Request',
                    'A new patient request is available near you.',
                    'service_request',
                    :request_id
                )"
            );

        $notification->execute([
            ":user_id" =>
                $practitioner["id"],

            ":request_id" =>
                $requestId
        ]);
    }


    // ======================================================
    // UPDATE REQUEST STATUS
    // ======================================================

    $updateStatus = $db->prepare(
        "UPDATE service_requests
         SET status = 'broadcasting'
         WHERE id = :request_id"
    );

    $updateStatus->execute([
        ":request_id" => $requestId
    ]);


    $db->commit();


    // ======================================================
    // SUCCESS
    // ======================================================

    echo json_encode([
        "success" => true,

        "message" =>
            "Request submitted successfully",

        "request_id" =>
            $requestId,

        "patient_id" =>
            $patientId,

        "status" =>
            "broadcasting",

        "search_radius_km" =>
            $searchRadiusKm,

        "practitioners_found" =>
            count($nearbyPractitioners)
    ]);


} catch (Throwable $e) {

    if ($db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => $e->getMessage()
    ]);
}