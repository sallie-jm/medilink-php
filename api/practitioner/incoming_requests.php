<?php

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type");
header("Access-Control-Allow-Methods: GET, OPTIONS");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}

/*
|--------------------------------------------------------------------------
| DATABASE
|--------------------------------------------------------------------------
|
| incoming_requests.php:
| doctor_api/api/practitioner/incoming_requests.php
|
| database.php:
| doctor_api/config/database.php
|
*/
require_once __DIR__ . "/../../config/database.php";

$database = new Database();
$pdo = $database->connect();

if ($pdo === null) {
    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);

    exit;
}

try {

    /*
    |--------------------------------------------------------------------------
    | PRACTITIONER ID
    |--------------------------------------------------------------------------
    */

    $practitionerId =
        isset($_GET["practitioner_id"])
            ? (int) $_GET["practitioner_id"]
            : 0;

    if ($practitionerId <= 0) {
        http_response_code(400);

        echo json_encode([
            "success" => false,
            "message" => "Practitioner ID is required"
        ]);

        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | CHECK PRACTITIONER
    |--------------------------------------------------------------------------
    */

    $check = $pdo->prepare(
        "SELECT
            id,
            full_name,
            verification_status,
            is_active
         FROM medical_practitioners
         WHERE id = ?
         LIMIT 1"
    );

    $check->execute([
        $practitionerId
    ]);

    $practitioner = $check->fetch();

    if (!$practitioner) {
        http_response_code(404);

        echo json_encode([
            "success" => false,
            "message" => "Practitioner account not found"
        ]);

        exit;
    }

    if ($practitioner["verification_status"] !== "verified") {
        http_response_code(403);

        echo json_encode([
            "success" => false,
            "message" => "Practitioner account is not verified"
        ]);

        exit;
    }

    if ((int) $practitioner["is_active"] !== 1) {
        http_response_code(403);

        echo json_encode([
            "success" => false,
            "message" => "Practitioner account is not active"
        ]);

        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | GET INCOMING REQUESTS
    |--------------------------------------------------------------------------
    */

    $sql = "
        SELECT
            rb.id AS broadcast_id,
            rb.request_id,
            rb.distance_km,
            rb.status AS broadcast_status,
            rb.sent_at,

            sr.client_id,
            sr.patient_id,
            sr.latitude,
            sr.longitude,
            sr.address_text,
            sr.search_radius_km,
            sr.status AS request_status,
            sr.total_amount,
            sr.created_at,

            CONCAT_WS(
                ' ',
                c.first_name,
                NULLIF(c.second_name, ''),
                c.surname
            ) AS client_name,

            c.phone AS client_phone,

            p.full_name AS patient_name,
            p.date_of_birth,
            p.sex,
            p.last_hospital_attended,

            GROUP_CONCAT(
                DISTINCT s.name
                ORDER BY s.name
                SEPARATOR ', '
            ) AS services,

            GROUP_CONCAT(
                DISTINCT
                CASE
                    WHEN mc.name = 'Other'
                         AND pc.notes IS NOT NULL
                         AND pc.notes <> ''
                    THEN pc.notes

                    WHEN pc.notes IS NOT NULL
                         AND pc.notes <> ''
                    THEN CONCAT(
                        mc.name,
                        ' - ',
                        pc.notes
                    )

                    ELSE mc.name
                END
                SEPARATOR ', '
            ) AS conditions

        FROM request_broadcasts rb

        INNER JOIN service_requests sr
            ON sr.id = rb.request_id

        INNER JOIN clients c
            ON c.id = sr.client_id

        INNER JOIN patients p
            ON p.id = sr.patient_id

        LEFT JOIN request_services rs
            ON rs.request_id = sr.id

        LEFT JOIN services s
            ON s.id = rs.service_id

        LEFT JOIN patient_conditions pc
            ON pc.patient_id = p.id

        LEFT JOIN medical_conditions mc
            ON mc.id = pc.condition_id

        WHERE rb.practitioner_id = ?

        AND rb.status IN (
            'sent',
            'viewed'
        )

        AND (
            sr.status = 'broadcasting'

            OR (
                sr.status = 'practitioner_selected'
                AND sr.assigned_practitioner_id = ?
            )
        )

        GROUP BY
            rb.id,
            rb.request_id,
            rb.distance_km,
            rb.status,
            rb.sent_at,

            sr.client_id,
            sr.patient_id,
            sr.latitude,
            sr.longitude,
            sr.address_text,
            sr.search_radius_km,
            sr.status,
            sr.total_amount,
            sr.created_at,

            c.first_name,
            c.second_name,
            c.surname,
            c.phone,

            p.full_name,
            p.date_of_birth,
            p.sex,
            p.last_hospital_attended

        ORDER BY rb.sent_at DESC
    ";

    $statement = $pdo->prepare($sql);

    $statement->execute([
        $practitionerId,
        $practitionerId
    ]);

    $rows = $statement->fetchAll();

    /*
    |--------------------------------------------------------------------------
    | FORMAT RESPONSE
    |--------------------------------------------------------------------------
    */

    $requests = [];

    foreach ($rows as $row) {

        $distanceKm = null;

        if (
            $row["distance_km"] !== null &&
            $row["distance_km"] !== ""
        ) {
            $distanceKm =
                (float) $row["distance_km"];
        }

        $latitude =
            (float) $row["latitude"];

        $longitude =
            (float) $row["longitude"];

        $services =
            $row["services"] ?? "";

        $conditions =
            $row["conditions"] ?? "";

        $address =
            trim(
                (string) (
                    $row["address_text"] ?? ""
                )
            );

        $requests[] = [

            "broadcast_id" =>
                (int) $row["broadcast_id"],

            "request_id" =>
                (int) $row["request_id"],

            "client_id" =>
                (int) $row["client_id"],

            "patient_id" =>
                (int) $row["patient_id"],

            "client_name" =>
                trim($row["client_name"]),

            "client_phone" =>
                $row["client_phone"],

            "patient_name" =>
                $row["patient_name"],

            "date_of_birth" =>
                $row["date_of_birth"],

            "sex" =>
                $row["sex"],

            "last_hospital_attended" =>
                $row["last_hospital_attended"],

            "latitude" =>
                $latitude,

            "longitude" =>
                $longitude,

            "address_text" =>
                $address,

            "location" =>
                $address !== ""
                    ? $address
                    : $latitude . ", " . $longitude,

            "search_radius_km" =>
                (float) $row["search_radius_km"],

            "distance_km" =>
                $distanceKm,

            "distance" =>
                $distanceKm !== null
                    ? number_format(
                        $distanceKm,
                        1
                    ) . " km away"
                    : "Distance unavailable",

            "services" =>
                $services,

            "service" =>
                $services !== ""
                    ? $services
                    : "Medical Service",

            "conditions" =>
                $conditions,

            "condition" =>
                $conditions !== ""
                    ? $conditions
                    : "Not specified",

            "request_status" =>
                $row["request_status"],

            "broadcast_status" =>
                $row["broadcast_status"],

            "total_amount" =>
                (float) $row["total_amount"],

            "sent_at" =>
                $row["sent_at"],

            "created_at" =>
                $row["created_at"]
        ];
    }

    echo json_encode(
        [
            "success" => true,
            "count" => count($requests),
            "requests" => $requests
        ],
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => $e->getMessage()
    ]);
}