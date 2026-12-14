<?php

// Show errors while debugging — remove in production
error_reporting(E_ALL);
ini_set('display_errors', 1);

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

// PHP < 8.0 polyfills
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle) {
        return $needle === '' || strpos($haystack, $needle) === 0;
    }
}
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle) {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(204);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    echo json_encode(["success" => false, "message" => "Invalid request method"]);
    exit;
}

$rawBody = file_get_contents("php://input");
$input = json_decode($rawBody, true);

if (!$input) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid request data",
        "raw" => $rawBody
    ]);
    exit;
}

$identity = trim($input["identity"] ?? "");
$password = $input["password"] ?? "";

if ($identity === "" || $password === "") {
    echo json_encode([
        "success" => false,
        "message" => "Please enter your phone/email and password"
    ]);
    exit;
}

$identityClean = preg_replace('/[\s\-()]/', '', $identity);

// Everything that can throw goes inside the try, including require + connect
try {

    require_once __DIR__ . "/../../config/database.php";

    $database = new Database();
    $db = $database->connect();

    if (!$db) {
        echo json_encode(["success" => false, "message" => "Database connection failed"]);
        exit;
    }

    // ============================================================
    // Detect email vs phone
    // ============================================================
    $isEmail = strpos($identityClean, '@') !== false;

    // ============================================================
    // Country phone-length map
    // ============================================================
    $countryLengths = [
        '255' => 9, // Tanzania
        '254' => 9, // Kenya
        '256' => 9, // Uganda
        '250' => 9, // Rwanda
        '257' => 8, // Burundi
        '211' => 9, // South Sudan
    ];

    // ============================================================
    // Phone length validation
    // ============================================================
    if (!$isEmail) {
        $hasPlus = str_starts_with($identityClean, '+');
        $digits  = ltrim($identityClean, '+');

        if (!ctype_digit($digits)) {
            echo json_encode([
                "success" => false,
                "message" => "Use only digits in the phone number."
            ]);
            exit;
        }

        if ($hasPlus) {
            $matched = false;
            foreach ($countryLengths as $code => $expected) {
                if (str_starts_with($digits, $code)) {
                    $afterCode = substr($digits, strlen($code));
                    if (strlen($afterCode) === $expected) {
                        $matched = true;
                        break;
                    }
                    echo json_encode([
                        "success" => false,
                        "message" => "+$code numbers must have $expected digits after the country code."
                    ]);
                    exit;
                }
            }
            if (!$matched) {
                echo json_encode([
                    "success" => false,
                    "message" => "Unsupported country code. Use +255, +254, +256, +250, +257, or +211."
                ]);
                exit;
            }
        } elseif (str_starts_with($digits, '0')) {
            $withoutZero = substr($digits, 1);
            if (!in_array(strlen($withoutZero), array_values($countryLengths), true)) {
                echo json_encode([
                    "success" => false,
                    "message" => "Phone number must have 9 digits after the leading 0 (or 8 for Burundi)."
                ]);
                exit;
            }
        } else {
            echo json_encode([
                "success" => false,
                "message" => "Please include the country code (e.g. +255…) or a leading 0 (e.g. 07…). A bare number is not accepted."
            ]);
            exit;
        }
    }

    // ============================================================
    // Build phone variants
    // ============================================================
    $phoneVariants = [];
    if (!$isEmail) {
        $raw = $identityClean;
        $digits = ltrim($raw, '+');

        if (strlen($digits) >= 10 && $digits[0] === '0') {
            $domestic = substr($digits, 1);
        } else {
            $domestic = $digits;
        }

        $phoneVariants[] = '+' . $digits;
        $phoneVariants[] = $digits;
        $phoneVariants[] = '0' . $domestic;
        $phoneVariants[] = $domestic;
        $phoneVariants[] = $raw;
        $phoneVariants[] = $identityClean;

        $phoneVariants = array_values(array_unique($phoneVariants));
    }

    // ============================================================
    // Query clients
    // ============================================================
    if ($isEmail) {
        $stmt = $db->prepare(
            "SELECT id, first_name, second_name, surname, phone, email, password, is_active
             FROM clients WHERE email = :email LIMIT 1"
        );
        $stmt->execute([":email" => strtolower($identityClean)]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($client) {
            if (intval($client["is_active"]) !== 1) {
                echo json_encode(["success" => false, "message" => "Your account is not active"]);
                exit;
            }
            if (!password_verify($password, $client["password"])) {
                echo json_encode(["success" => false, "message" => "Incorrect password"]);
                exit;
            }
            echo json_encode([
                "success" => true,
                "message" => "Login successful",
                "role" => "client",
                "user" => [
                    "id" => intval($client["id"]),
                    "first_name" => $client["first_name"],
                    "second_name" => $client["second_name"],
                    "surname" => $client["surname"],
                    "phone" => $client["phone"],
                    "email" => $client["email"],
                ],
            ]);
            exit;
        }
    } else {
        foreach ($phoneVariants as $variant) {
            $stmt = $db->prepare(
                "SELECT id, first_name, second_name, surname, phone, email, password, is_active
                 FROM clients WHERE phone = :phone LIMIT 1"
            );
            $stmt->execute([":phone" => $variant]);
            $client = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($client) {
                if (intval($client["is_active"]) !== 1) {
                    echo json_encode(["success" => false, "message" => "Your account is not active"]);
                    exit;
                }
                if (!password_verify($password, $client["password"])) {
                    echo json_encode(["success" => false, "message" => "Incorrect password"]);
                    exit;
                }
                echo json_encode([
                    "success" => true,
                    "message" => "Login successful",
                    "role" => "client",
                    "user" => [
                        "id" => intval($client["id"]),
                        "first_name" => $client["first_name"],
                        "second_name" => $client["second_name"],
                        "surname" => $client["surname"],
                        "phone" => $client["phone"],
                        "email" => $client["email"],
                    ],
                ]);
                exit;
            }
        }
    }

    // ============================================================
    // Query medical_practitioners
    // ============================================================
    if ($isEmail) {
        $stmt = $db->prepare(
            "SELECT id, full_name, phone, email, password,
                    verification_status, is_active, passport_photo
             FROM medical_practitioners WHERE email = :email LIMIT 1"
        );
        $stmt->execute([":email" => strtolower($identityClean)]);
        $practitioner = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($practitioner) {
            if (intval($practitioner["is_active"]) !== 1) {
                echo json_encode(["success" => false, "message" => "Your account is not active"]);
                exit;
            }
            if (!password_verify($password, $practitioner["password"])) {
                echo json_encode(["success" => false, "message" => "Incorrect password"]);
                exit;
            }
            echo json_encode([
                "success" => true,
                "message" => "Login successful",
                "role" => "practitioner",
                "verification_status" => $practitioner["verification_status"],
                "user" => [
                    "id" => intval($practitioner["id"]),
                    "full_name" => $practitioner["full_name"],
                    "phone" => $practitioner["phone"],
                    "email" => $practitioner["email"],
                    "passport_photo" => $practitioner["passport_photo"],
                ],
            ]);
            exit;
        }
    } else {
        foreach ($phoneVariants as $variant) {
            $stmt = $db->prepare(
                "SELECT id, full_name, phone, email, password,
                        verification_status, is_active, passport_photo
                 FROM medical_practitioners WHERE phone = :phone LIMIT 1"
            );
            $stmt->execute([":phone" => $variant]);
            $practitioner = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($practitioner) {
                if (intval($practitioner["is_active"]) !== 1) {
                    echo json_encode(["success" => false, "message" => "Your account is not active"]);
                    exit;
                }
                if (!password_verify($password, $practitioner["password"])) {
                    echo json_encode(["success" => false, "message" => "Incorrect password"]);
                    exit;
                }
                echo json_encode([
                    "success" => true,
                    "message" => "Login successful",
                    "role" => "practitioner",
                    "verification_status" => $practitioner["verification_status"],
                    "user" => [
                        "id" => intval($practitioner["id"]),
                        "full_name" => $practitioner["full_name"],
                        "phone" => $practitioner["phone"],
                        "email" => $practitioner["email"],
                        "passport_photo" => $practitioner["passport_photo"],
                    ],
                ]);
                exit;
            }
        }
    }

    echo json_encode([
        "success" => false,
        "message" => "No account found with those credentials"
    ]);

} catch (Throwable $e) {

    echo json_encode([
        "success" => false,
        "message" => "Login error: " . $e->getMessage(),
        "file" => basename($e->getFile()),
        "line" => $e->getLine(),
    ]);
}