<?php

header("Content-Type: application/json");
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

$input = json_decode(file_get_contents("php://input"), true);

if (!$input) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid request data"
    ]);
    exit;
}

$clientId    = intval($input["client_id"] ?? 0);
$firstName   = trim($input["first_name"] ?? "");
$secondName  = trim($input["second_name"] ?? "");
$surname     = trim($input["surname"] ?? "");
$phone       = trim($input["phone"] ?? "");
$email       = trim($input["email"] ?? "");
$newPassword = $input["password"] ?? "";

/* ============================================================
   REQUIRED FIELDS
   ============================================================ */

if ($clientId <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "Client ID is required"
    ]);
    exit;
}

if (
    $firstName === "" ||
    $surname === "" ||
    $phone === ""
) {
    echo json_encode([
        "success" => false,
        "message" => "Please fill all required fields"
    ]);
    exit;
}

/* ============================================================
   NAME VALIDATION
   ============================================================ */

$nameRegex = "/^[A-Za-z\s'\-]+$/u";

if (
    strlen($firstName) > 50 ||
    !preg_match($nameRegex, $firstName)
) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid first name"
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
            "message" => "Invalid second name"
        ]);
        exit;
    }
}

if (
    strlen($surname) > 50 ||
    !preg_match($nameRegex, $surname)
) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid surname"
    ]);
    exit;
}

/* ============================================================
   PHONE VALIDATION (International)
   ============================================================ */

$phone = preg_replace('/[\s\-()]/', '', $phone);

if (!str_starts_with($phone, '+')) {
    echo json_encode([
        "success" => false,
        "message" => "Phone must start with country code"
    ]);
    exit;
}

if (!preg_match('/^(\+\d{1,3})(\d+)$/', $phone, $matches)) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid phone format"
    ]);
    exit;
}

$countryCode    = $matches[1];
$domesticNumber = $matches[2];

$allowedCountries = [
    '+255' => 9, '+254' => 9, '+256' => 9,
    '+250' => 9, '+257' => 8, '+211' => 9,
];

if (!array_key_exists($countryCode, $allowedCountries)) {
    echo json_encode([
        "success" => false,
        "message" => "Unsupported country code"
    ]);
    exit;
}

if (strlen($domesticNumber) !== $allowedCountries[$countryCode]) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid phone length for $countryCode"
    ]);
    exit;
}

/* ============================================================
   EMAIL VALIDATION (optional but validated if supplied)
   ============================================================ */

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

/* ============================================================
   PASSWORD (optional)
   ============================================================ */

if ($newPassword !== "" && strlen($newPassword) < 6) {
    echo json_encode([
        "success" => false,
        "message" => "Password must contain at least 6 characters"
    ]);
    exit;
}

/* ============================================================
   DATABASE
   ============================================================ */

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);
    exit;
}

try {

    // Confirm client exists
    $exists = $db->prepare(
        "SELECT id FROM clients WHERE id = :id LIMIT 1"
    );
    $exists->execute([":id" => $clientId]);
    if (!$exists->fetch()) {
        echo json_encode([
            "success" => false,
            "message" => "Client not found"
        ]);
        exit;
    }

    // Duplicate check (exclude self)
    $dupSql =
        "SELECT id FROM clients
         WHERE id <> :id AND phone = :phone";

    if ($email !== "") {
        $dupSql .= " OR (id <> :id AND email = :email)";
    }

    $dupSql .= " LIMIT 1";

    $dup = $db->prepare($dupSql);

    $dupParams = [
        ":id" => $clientId,
        ":phone" => $phone,
    ];

    if ($email !== "") {
        $dupParams[":email"] = $email;
    }

    $dup->execute($dupParams);

    if ($dup->fetch()) {
        echo json_encode([
            "success" => false,
            "message" => "Phone or email already used by another account"
        ]);
        exit;
    }

    // Build UPDATE
    $passwordSql = "";
    $passwordParams = [];

    if ($newPassword !== "") {
        $passwordSql = ", password = :password";
        $passwordParams = [
            ":password" => password_hash($newPassword, PASSWORD_DEFAULT)
        ];
    }

    $sql =
        "UPDATE clients SET
            first_name = :first_name,
            second_name = :second_name,
            surname = :surname,
            phone = :phone,
            email = :email
            $passwordSql
         WHERE id = :id";

    $params = array_merge(
        [
            ":first_name" => $firstName,
            ":second_name" => $secondName !== "" ? $secondName : null,
            ":surname" => $surname,
            ":phone" => $phone,
            ":email" => $email !== "" ? $email : null,
            ":id" => $clientId,
        ],
        $passwordParams
    );

    $update = $db->prepare($sql);
    $update->execute($params);

    echo json_encode([
        "success" => true,
        "message" => "Profile updated successfully"
    ]);

} catch (PDOException $e) {

    echo json_encode([
        "success" => false,
        "message" => "Unable to update profile"
    ]);
}