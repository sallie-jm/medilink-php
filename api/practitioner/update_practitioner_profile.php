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

/* ============================================================
   INPUT
   ============================================================ */

$practitionerId = intval($_POST["practitioner_id"] ?? 0);

if ($practitionerId <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "Practitioner ID is required"
    ]);
    exit;
}

$fullName       = trim($_POST["full_name"] ?? "");
$qualification  = trim($_POST["qualification"] ?? "");
$specialty      = trim($_POST["specialty"] ?? "");
$licenseNumber  = trim($_POST["license_number"] ?? "");
$dateOfBirth    = trim($_POST["date_of_birth"] ?? "");
$sex            = trim($_POST["sex"] ?? "");
$workstation    = trim($_POST["workstation"] ?? "");
$college        = trim($_POST["college"] ?? "");
$graduationYear = trim($_POST["graduation_year"] ?? "");
$phone          = trim($_POST["phone"] ?? "");
$email          = trim($_POST["email"] ?? "");
$newPassword    = $_POST["password"] ?? "";

/* ============================================================
   REQUIRED FIELDS
   ============================================================ */

if (
    $fullName === "" ||
    $qualification === "" ||
    $specialty === "" ||
    $licenseNumber === "" ||
    $dateOfBirth === "" ||
    $sex === "" ||
    $phone === "" ||
    $email === ""
) {
    echo json_encode([
        "success" => false,
        "message" => "Please fill all required fields"
    ]);
    exit;
}

/* ============================================================
   NAME
   ============================================================ */

if (strlen($fullName) > 100) {
    echo json_encode([
        "success" => false,
        "message" => "Full name is too long"
    ]);
    exit;
}

if (!preg_match("/^[A-Za-z\s'\-\.]+$/u", $fullName)) {
    echo json_encode([
        "success" => false,
        "message" => "Full name contains invalid characters"
    ]);
    exit;
}

/* ============================================================
   LICENSE
   ============================================================ */

if (strlen($licenseNumber) > 30) {
    echo json_encode([
        "success" => false,
        "message" => "License number is too long"
    ]);
    exit;
}

if (!preg_match("/^[A-Za-z0-9\-\/]+$/", $licenseNumber)) {
    echo json_encode([
        "success" => false,
        "message" => "License number contains invalid characters"
    ]);
    exit;
}

/* ============================================================
   DATE OF BIRTH
   ============================================================ */

if (!preg_match("/^\d{4}-\d{2}-\d{2}$/", $dateOfBirth)) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid date of birth format"
    ]);
    exit;
}

$dobObject = DateTime::createFromFormat("Y-m-d", $dateOfBirth);

if (!$dobObject || $dobObject->format("Y-m-d") !== $dateOfBirth) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid date of birth"
    ]);
    exit;
}

$age = $dobObject->diff(new DateTime())->y;

if ($age < 18) {
    echo json_encode([
        "success" => false,
        "message" => "Practitioner must be at least 18 years old"
    ]);
    exit;
}

/* ============================================================
   SEX
   ============================================================ */

if (!in_array($sex, ["male", "female"])) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid sex value"
    ]);
    exit;
}

/* ============================================================
   GRADUATION YEAR
   ============================================================ */

if ($graduationYear !== "") {
    $currentYear = (int) date("Y");

    if (
        !preg_match("/^\d{4}$/", $graduationYear) ||
        (int) $graduationYear < 1950 ||
        (int) $graduationYear > $currentYear
    ) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid graduation year"
        ]);
        exit;
    }
}

/* ============================================================
   PHONE
   ============================================================ */

$phone = preg_replace('/[\s\-()]/', '', $phone);

if (!str_starts_with($phone, '+')) {
    echo json_encode([
        "success" => false,
        "message" => "Phone must start with country code (e.g. +255)"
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
    '+255' => 9,
    '+254' => 9,
    '+256' => 9,
    '+250' => 9,
    '+257' => 8,
    '+211' => 9,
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
        "message" => "Phone number must have " .
            $allowedCountries[$countryCode] .
            " digits after $countryCode"
    ]);
    exit;
}

/* ============================================================
   EMAIL
   ============================================================ */

$email = strtolower($email);

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid email address"
    ]);
    exit;
}

/* ============================================================
   PASSWORD (only if provided)
   ============================================================ */

if ($newPassword !== "" && strlen($newPassword) < 6) {
    echo json_encode([
        "success" => false,
        "message" => "Password must contain at least 6 characters"
    ]);
    exit;
}

/* ============================================================
   DB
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

    // Confirm practitioner exists
    $exists = $db->prepare(
        "SELECT id FROM medical_practitioners WHERE id = :id LIMIT 1"
    );
    $exists->execute([":id" => $practitionerId]);

    if (!$exists->fetch()) {
        echo json_encode([
            "success" => false,
            "message" => "Practitioner not found"
        ]);
        exit;
    }

    // Check duplicates (exclude self)
    $dup = $db->prepare(
        "SELECT id FROM medical_practitioners
         WHERE id <> :id
           AND (phone = :phone
             OR email = :email
             OR license_number = :license)
         LIMIT 1"
    );
    $dup->execute([
        ":id" => $practitionerId,
        ":phone" => $phone,
        ":email" => $email,
        ":license" => $licenseNumber,
    ]);

    if ($dup->fetch()) {
        echo json_encode([
            "success" => false,
            "message" =>
                "Phone, email or license number already used by another account"
        ]);
        exit;
    }

    // Specialty
    $sp = $db->prepare(
        "SELECT id FROM specialties WHERE name = :name LIMIT 1"
    );
    $sp->execute([":name" => $specialty]);
    $spRow = $sp->fetch();

    if (!$spRow) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid medical specialty"
        ]);
        exit;
    }

    $specialtyId = $spRow["id"];

    // Optional photo replacement
    $photoSql = "";
    $photoParams = [];

    if (
        isset($_FILES["passport_photo"]) &&
        $_FILES["passport_photo"]["error"] === UPLOAD_ERR_OK
    ) {
        $allowedMimeTypes = ["image/jpeg", "image/png"];
        $detectedMime = mime_content_type(
            $_FILES["passport_photo"]["tmp_name"]
        );

        if (!in_array($detectedMime, $allowedMimeTypes)) {
            echo json_encode([
                "success" => false,
                "message" => "Photo must be JPG, JPEG or PNG"
            ]);
            exit;
        }

        if ($_FILES["passport_photo"]["size"] > 5 * 1024 * 1024) {
            echo json_encode([
                "success" => false,
                "message" => "Passport photo must be less than 5 MB"
            ]);
            exit;
        }

        $absoluteDirectory =
            dirname(__DIR__, 2) . "/uploads/practitioners/";

        if (!is_dir($absoluteDirectory)) {
            mkdir($absoluteDirectory, 0777, true);
        }

        $extension = $detectedMime === "image/png" ? "png" : "jpg";
        $fileName = uniqid("practitioner_", true) . "." . $extension;
        $destination = $absoluteDirectory . $fileName;

        if (!move_uploaded_file(
            $_FILES["passport_photo"]["tmp_name"],
            $destination
        )) {
            echo json_encode([
                "success" => false,
                "message" => "Failed to upload passport photo"
            ]);
            exit;
        }

        // Delete old photo if it exists
        $oldStmt = $db->prepare(
            "SELECT passport_photo FROM medical_practitioners WHERE id = :id"
        );
        $oldStmt->execute([":id" => $practitionerId]);
        $oldRow = $oldStmt->fetch();

        if ($oldRow && !empty($oldRow["passport_photo"])) {
            $oldFile =
                dirname(__DIR__, 2) .
                "/" . $oldRow["passport_photo"];

            if (is_file($oldFile)) {
                @unlink($oldFile);
            }
        }

        $photoSql = ", passport_photo = :passport_photo";
        $photoParams = [
            ":passport_photo" =>
                "uploads/practitioners/" . $fileName
        ];
    }

    // Password change
    $passwordSql = "";
    $passwordParams = [];

    if ($newPassword !== "") {
        $passwordSql = ", password = :password";
        $passwordParams = [
            ":password" => password_hash(
                $newPassword,
                PASSWORD_DEFAULT
            )
        ];
    }

    $sql =
        "UPDATE medical_practitioners SET
            full_name = :full_name,
            qualification = :qualification,
            specialty_id = :specialty_id,
            license_number = :license_number,
            date_of_birth = :date_of_birth,
            sex = :sex,
            current_work_station = :workstation,
            college_name = :college,
            graduation_year = :graduation_year,
            phone = :phone,
            email = :email
            $photoSql
            $passwordSql
         WHERE id = :id";

    $params = array_merge(
        [
            ":full_name" => $fullName,
            ":qualification" => $qualification,
            ":specialty_id" => $specialtyId,
            ":license_number" => $licenseNumber,
            ":date_of_birth" => $dateOfBirth,
            ":sex" => $sex,
            ":workstation" => $workstation !== "" ? $workstation : null,
            ":college" => $college !== "" ? $college : null,
            ":graduation_year" =>
                $graduationYear !== "" ? $graduationYear : null,
            ":phone" => $phone,
            ":email" => $email,
            ":id" => $practitionerId,
        ],
        $photoParams,
        $passwordParams
    );

    $update = $db->prepare($sql);
    $update->execute($params);

    echo json_encode([
        "success" => true,
        "message" => "Profile updated successfully",
    ]);

} catch (PDOException $e) {

    echo json_encode([
        "success" => false,
        "message" => "Unable to update profile"
    ]);
}