<?php

header("Content-Type: application/json; charset=UTF-8");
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

$identity = trim(
    $input["identity"] ?? ""
);

$password =
    $input["password"] ?? "";

if ($identity === "" || $password === "") {
    echo json_encode([
        "success" => false,
        "message" =>
            "Phone number/email and password are required"
    ]);
    exit;
}

$database = new Database();
$conn = $database->connect();

if (!$conn) {
    echo json_encode([
        "success" => false,
        "message" =>
            "Database connection failed"
    ]);
    exit;
}

try {

    /*
    |--------------------------------------------------------------------------
    | 1. CHECK CLIENT
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare(
        "SELECT
            id,
            first_name,
            second_name,
            surname,
            phone,
            email,
            password,
            profile_photo,
            is_active
         FROM clients
         WHERE phone = :identity
            OR email = :identity
         LIMIT 1"
    );

    $stmt->execute([
        ":identity" => $identity
    ]);

    $client = $stmt->fetch();

    if ($client) {

        if ((int)$client["is_active"] !== 1) {
            echo json_encode([
                "success" => false,
                "message" =>
                    "Your account is currently inactive"
            ]);
            exit;
        }

        if (
            !password_verify(
                $password,
                $client["password"]
            )
        ) {
            echo json_encode([
                "success" => false,
                "message" =>
                    "Incorrect phone/email or password"
            ]);
            exit;
        }

        unset($client["password"]);

        echo json_encode([
            "success" => true,
            "message" =>
                "Login successful",
            "role" => "client",
            "user" => $client
        ]);

        exit;
    }


    /*
    |--------------------------------------------------------------------------
    | 2. CHECK MEDICAL PRACTITIONER
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare(
        "SELECT
            id,
            full_name,
            phone,
            email,
            password,
            qualification,
            specialty_id,
            license_number,
            passport_photo,
            verification_status,
            is_active
         FROM medical_practitioners
         WHERE phone = :identity
            OR email = :identity
         LIMIT 1"
    );

    $stmt->execute([
        ":identity" => $identity
    ]);

    $practitioner = $stmt->fetch();

    if ($practitioner) {

        if ((int)$practitioner["is_active"] !== 1) {
            echo json_encode([
                "success" => false,
                "message" =>
                    "Your practitioner account is currently inactive"
            ]);
            exit;
        }

        if (
            !password_verify(
                $password,
                $practitioner["password"]
            )
        ) {
            echo json_encode([
                "success" => false,
                "message" =>
                    "Incorrect phone/email or password"
            ]);
            exit;
        }

        $verificationStatus =
            $practitioner["verification_status"];

        unset($practitioner["password"]);

        echo json_encode([
            "success" => true,
            "message" =>
                "Login successful",
            "role" => "practitioner",
            "verification_status" =>
                $verificationStatus,
            "user" => $practitioner
        ]);

        exit;
    }


    /*
    |--------------------------------------------------------------------------
    | ACCOUNT NOT FOUND
    |--------------------------------------------------------------------------
    */

    echo json_encode([
        "success" => false,
        "message" =>
            "No account found with that phone number or email"
    ]);

} catch (PDOException $e) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Login failed"
    ]);
}