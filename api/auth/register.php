<?php

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type");
header("Access-Control-Allow-Methods: POST, OPTIONS");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}

require_once "../../config/database.php";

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

if (!$data) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Invalid request data"
    ]);

    exit;
}

$firstName = trim($data["first_name"] ?? "");
$secondName = trim($data["second_name"] ?? "");
$surname = trim($data["surname"] ?? "");
$phone = trim($data["phone"] ?? "");
$email = trim($data["email"] ?? "");
$password = $data["password"] ?? "";

if (
    $firstName === "" ||
    $surname === "" ||
    $phone === "" ||
    $password === ""
) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Please fill in all required fields"
    ]);

    exit;
}

if (
    $email !== "" &&
    !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Please enter a valid email address"
    ]);

    exit;
}

if (strlen($password) < 6) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Password must contain at least 6 characters"
    ]);

    exit;
}

try {

    /*
    |--------------------------------------------------------------------------
    | Check phone
    |--------------------------------------------------------------------------
    */

    $checkPhone = $db->prepare(
        "SELECT id
         FROM clients
         WHERE phone = :phone
         LIMIT 1"
    );

    $checkPhone->execute([
        ":phone" => $phone
    ]);

    if ($checkPhone->fetch()) {
        http_response_code(409);

        echo json_encode([
            "success" => false,
            "message" => "Phone number is already registered"
        ]);

        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | Check email only if provided
    |--------------------------------------------------------------------------
    */

    if ($email !== "") {
        $checkEmail = $db->prepare(
            "SELECT id
             FROM clients
             WHERE email = :email
             LIMIT 1"
        );

        $checkEmail->execute([
            ":email" => $email
        ]);

        if ($checkEmail->fetch()) {
            http_response_code(409);

            echo json_encode([
                "success" => false,
                "message" => "Email address is already registered"
            ]);

            exit;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Hash password
    |--------------------------------------------------------------------------
    */

    $hashedPassword = password_hash(
        $password,
        PASSWORD_DEFAULT
    );

    /*
    |--------------------------------------------------------------------------
    | Insert client
    |--------------------------------------------------------------------------
    */

    $insert = $db->prepare(
        "INSERT INTO clients
        (
            first_name,
            second_name,
            surname,
            phone,
            email,
            password
        )
        VALUES
        (
            :first_name,
            :second_name,
            :surname,
            :phone,
            :email,
            :password
        )"
    );

    $insert->execute([
        ":first_name" => $firstName,
        ":second_name" =>
            $secondName !== "" ? $secondName : null,
        ":surname" => $surname,
        ":phone" => $phone,
        ":email" =>
            $email !== "" ? $email : null,
        ":password" => $hashedPassword
    ]);

    http_response_code(201);

    echo json_encode([
        "success" => true,
        "message" => "Client account created successfully",
        "client_id" => $db->lastInsertId()
    ]);

} catch (PDOException $e) {

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Unable to register client"
    ]);
}