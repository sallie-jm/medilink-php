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

$firstName  = trim($input["first_name"] ?? "");
$secondName = trim($input["second_name"] ?? "");
$surname    = trim($input["surname"] ?? "");
$phone      = trim($input["phone"] ?? "");
$email      = trim($input["email"] ?? "");
$password   = $input["password"] ?? "";

// ---------- REQUIRED FIELDS ----------
if (
    $firstName === "" ||
    $surname === "" ||
    $phone === "" ||
    $password === ""
) {
    echo json_encode([
        "success" => false,
        "message" => "Please fill all required fields"
    ]);
    exit;
}

// ---------- NAME VALIDATION ----------
if (strlen($firstName) > 50 || strlen($surname) > 50) {
    echo json_encode([
        "success" => false,
        "message" => "Name is too long"
    ]);
    exit;
}

$nameRegex = "/^[A-Za-z\s'\-]+$/u";

if (!preg_match($nameRegex, $firstName)) {
    echo json_encode([
        "success" => false,
        "message" => "First name contains invalid characters"
    ]);
    exit;
}

if (!preg_match($nameRegex, $surname)) {
    echo json_encode([
        "success" => false,
        "message" => "Surname contains invalid characters"
    ]);
    exit;
}

if ($secondName !== "") {
    if (
        strlen($secondName) > 50 ||
        !preg_match($nameRegex, $secondName)
    ) {
        echo json_encode([
            "success" => false,
            "message" => "Second name is invalid"
        ]);
        exit;
    }
}

// ---------- PASSWORD VALIDATION ----------
if (strlen($password) < 6) {
    echo json_encode([
        "success" => false,
        "message" => "Password must contain at least 6 characters"
    ]);
    exit;
}

// ---------- PHONE VALIDATION (International) ----------
// Normalize: strip spaces, dashes, parentheses
$phone = preg_replace('/[\s\-()]/', '', $phone);

// Must start with +
if (!str_starts_with($phone, '+')) {
    echo json_encode([
        "success" => false,
        "message" => "Phone must start with country code (e.g. +255)"
    ]);
    exit;
}

// Extract country code + domestic number
if (!preg_match('/^(\+\d{1,3})(\d+)$/', $phone, $matches)) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid phone format"
    ]);
    exit;
}

$countryCode    = $matches[1];
$domesticNumber = $matches[2];

// Allowed East African country codes -> expected domestic length
$allowedCountries = [
    '+255' => 9, // Tanzania
    '+254' => 9, // Kenya
    '+256' => 9, // Uganda
    '+250' => 9, // Rwanda
    '+257' => 8, // Burundi
    '+211' => 9, // South Sudan
];

if (!array_key_exists($countryCode, $allowedCountries)) {
    echo json_encode([
        "success" => false,
        "message" => "Unsupported country code. Use +255, +254, +256, +250, +257, or +211."
    ]);
    exit;
}

$expectedLength = $allowedCountries[$countryCode];

if (strlen($domesticNumber) !== $expectedLength) {
    echo json_encode([
        "success" => false,
        "message" => "Phone number must have $expectedLength digits after $countryCode"
    ]);
    exit;
}

if (!ctype_digit($domesticNumber)) {
    echo json_encode([
        "success" => false,
        "message" => "Phone number must contain digits only"
    ]);
    exit;
}

// ---------- EMAIL VALIDATION ----------
if ($email !== "") {
    $email = strtolower($email);

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid email address"
        ]);
        exit;
    }
}

// ---------- DB CONNECTION ----------
$database = new Database();
$conn = $database->connect();

if (!$conn) {
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);
    exit;
}

try {

    // ---------- CHECK PHONE ----------
    $stmt = $conn->prepare(
        "SELECT id
         FROM clients
         WHERE phone = ?
         LIMIT 1"
    );

    $stmt->execute([$phone]);

    if ($stmt->fetch()) {
        echo json_encode([
            "success" => false,
            "message" => "Phone number is already registered"
        ]);
        exit;
    }

    // ---------- CHECK EMAIL (if supplied) ----------
    if ($email !== "") {

        $stmt = $conn->prepare(
            "SELECT id
             FROM clients
             WHERE email = ?
             LIMIT 1"
        );

        $stmt->execute([$email]);

        if ($stmt->fetch()) {
            echo json_encode([
                "success" => false,
                "message" => "Email address is already registered"
            ]);
            exit;
        }
    }

    // ---------- HASH PASSWORD ----------
    $hashedPassword = password_hash(
        $password,
        PASSWORD_DEFAULT
    );

    // ---------- INSERT ----------
    $stmt = $conn->prepare(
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

    $stmt->execute([
        ":first_name" => $firstName,
        ":second_name" =>
            $secondName !== "" ? $secondName : null,
        ":surname" => $surname,
        ":phone" => $phone,
        ":email" =>
            $email !== "" ? $email : null,
        ":password" => $hashedPassword
    ]);

    echo json_encode([
        "success" => true,
        "message" => "Client account created successfully",
        "client_id" => $conn->lastInsertId()
    ]);

} catch (PDOException $e) {

    echo json_encode([
        "success" => false,
        "message" => "Registration failed"
    ]);
}