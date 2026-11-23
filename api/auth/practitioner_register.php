<?php

header("Content-Type: application/json");

header(
    "Access-Control-Allow-Origin: *"
);

require_once "../../config/database.php";

$database = new Database();

$db = $database->connect();

if (!$db) {
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);

    exit;
}

$fullName =
    trim($_POST["full_name"] ?? "");

$qualification =
    trim($_POST["qualification"] ?? "");

$specialty =
    trim($_POST["specialty"] ?? "");

$licenseNumber =
    trim($_POST["license_number"] ?? "");

$dateOfBirth =
    trim($_POST["date_of_birth"] ?? "");

$sex =
    trim($_POST["sex"] ?? "");

$workstation =
    trim($_POST["workstation"] ?? "");

$college =
    trim($_POST["college"] ?? "");

$graduationYear =
    trim($_POST["graduation_year"] ?? "");

$phone =
    trim($_POST["phone"] ?? "");

$email =
    trim($_POST["email"] ?? "");

$password =
    $_POST["password"] ?? "";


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
    $email === "" ||
    $password === ""
) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Please fill all required fields"
    ]);

    exit;
}


/* ============================================================
   NAME VALIDATION
   ============================================================ */

if (strlen($fullName) > 100) {

    echo json_encode([
        "success" => false,
        "message" => "Full name is too long"
    ]);

    exit;
}

$nameRegex = "/^[A-Za-z\s'\-\.]+$/u";

if (!preg_match($nameRegex, $fullName)) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Full name contains invalid characters"
    ]);

    exit;
}


/* ============================================================
   LICENSE NUMBER VALIDATION
   ============================================================ */

if (strlen($licenseNumber) > 30) {

    echo json_encode([
        "success" => false,
        "message" => "License number is too long"
    ]);

    exit;
}

if (
    !preg_match(
        "/^[A-Za-z0-9\-\/]+$/",
        $licenseNumber
    )
) {

    echo json_encode([
        "success" => false,
        "message" =>
            "License number contains invalid characters"
    ]);

    exit;
}


/* ============================================================
   DATE OF BIRTH VALIDATION
   ============================================================ */

if (
    !preg_match(
        "/^\d{4}-\d{2}-\d{2}$/",
        $dateOfBirth
    )
) {

    echo json_encode([
        "success" => false,
        "message" => "Invalid date of birth format"
    ]);

    exit;
}

$dobObject =
    DateTime::createFromFormat(
        "Y-m-d",
        $dateOfBirth
    );

if (
    !$dobObject ||
    $dobObject->format("Y-m-d") !== $dateOfBirth
) {

    echo json_encode([
        "success" => false,
        "message" => "Invalid date of birth"
    ]);

    exit;
}

$age =
    $dobObject->diff(
        new DateTime()
    )->y;

if ($age < 18) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Practitioner must be at least 18 years old"
    ]);

    exit;
}


/* ============================================================
   SEX VALIDATION
   ============================================================ */

if (!in_array($sex, ["male", "female"])) {

    echo json_encode([
        "success" => false,
        "message" => "Invalid sex value"
    ]);

    exit;
}


/* ============================================================
   GRADUATION YEAR (optional)
   ============================================================ */

if ($graduationYear !== "") {

    $currentYear =
        (int) date("Y");

    if (
        !preg_match("/^\d{4}$/", $graduationYear) ||
        (int) $graduationYear < 1950 ||
        (int) $graduationYear > $currentYear
    ) {

        echo json_encode([
            "success" => false,
            "message" =>
                "Invalid graduation year"
        ]);

        exit;
    }
}


/* ============================================================
   PASSWORD VALIDATION
   ============================================================ */

if (strlen($password) < 6) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Password must contain at least 6 characters"
    ]);

    exit;
}


/* ============================================================
   PHONE VALIDATION (International East Africa)
   ============================================================ */

// Normalize: strip spaces, dashes, parentheses
$phone = preg_replace('/[\s\-()]/', '', $phone);

if (!str_starts_with($phone, '+')) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Phone must start with country code (e.g. +255)"
    ]);

    exit;
}

if (
    !preg_match(
        '/^(\+\d{1,3})(\d+)$/',
        $phone,
        $matches
    )
) {

    echo json_encode([
        "success" => false,
        "message" => "Invalid phone format"
    ]);

    exit;
}

$countryCode    = $matches[1];
$domesticNumber = $matches[2];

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
        "message" =>
            "Unsupported country code. Use +255, +254, +256, +250, +257, or +211."
    ]);

    exit;
}

$expectedLength =
    $allowedCountries[$countryCode];

if (strlen($domesticNumber) !== $expectedLength) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Phone number must have $expectedLength digits after $countryCode"
    ]);

    exit;
}

if (!ctype_digit($domesticNumber)) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Phone number must contain digits only"
    ]);

    exit;
}


/* ============================================================
   EMAIL VALIDATION
   ============================================================ */

$email = strtolower($email);

if (!filter_var(
    $email,
    FILTER_VALIDATE_EMAIL
)) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Invalid email address"
    ]);

    exit;
}


/* ============================================================
   PASSPORT PHOTO
   ============================================================ */

if (
    !isset($_FILES["passport_photo"]) ||
    $_FILES["passport_photo"]["error"]
        !== UPLOAD_ERR_OK
) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Passport photo is required"
    ]);

    exit;
}

$allowedMimeTypes = [
    "image/jpeg",
    "image/png"
];

$detectedMime =
    mime_content_type(
        $_FILES["passport_photo"]["tmp_name"]
    );

if (!in_array($detectedMime, $allowedMimeTypes)) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Photo must be JPG, JPEG or PNG"
    ]);

    exit;
}

// Max 5 MB
if ($_FILES["passport_photo"]["size"] > 5 * 1024 * 1024) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Passport photo must be less than 5 MB"
    ]);

    exit;
}


/* ============================================================
   DATABASE WORK
   ============================================================ */

try {

    $check = $db->prepare(
        "SELECT id
         FROM medical_practitioners
         WHERE phone = :phone
            OR email = :email
            OR license_number = :license
         LIMIT 1"
    );

    $check->execute([
        ":phone" => $phone,
        ":email" => $email,
        ":license" => $licenseNumber
    ]);

    if ($check->fetch()) {

        echo json_encode([
            "success" => false,
            "message" =>
                "Phone, email or license number already registered"
        ]);

        exit;
    }


    /* ---------- Find specialty ---------- */

    $specialtyQuery =
        $db->prepare(
            "SELECT id
             FROM specialties
             WHERE name = :name
             LIMIT 1"
        );

    $specialtyQuery->execute([
        ":name" => $specialty
    ]);

    $specialtyRow =
        $specialtyQuery->fetch();

    if (!$specialtyRow) {

        echo json_encode([
            "success" => false,
            "message" =>
                "Invalid medical specialty"
        ]);

        exit;
    }

    $specialtyId =
        $specialtyRow["id"];


    /* ---------- Upload passport photo ---------- */

    $absoluteDirectory =
        dirname(__DIR__, 2)
        . "/uploads/practitioners/";

    if (!is_dir($absoluteDirectory)) {

        mkdir(
            $absoluteDirectory,
            0777,
            true
        );
    }

    $extension =
        $detectedMime === "image/png"
            ? "png"
            : "jpg";

    $fileName =
        uniqid(
            "practitioner_",
            true
        )
        . "."
        . $extension;

    $destination =
        $absoluteDirectory
        . $fileName;

    if (
        !move_uploaded_file(
            $_FILES["passport_photo"]["tmp_name"],
            $destination
        )
    ) {

        echo json_encode([
            "success" => false,
            "message" =>
                "Failed to upload passport photo"
        ]);

        exit;
    }

    $databasePhotoPath =
        "uploads/practitioners/"
        . $fileName;


    /* ---------- Save practitioner ---------- */

    $hashedPassword =
        password_hash(
            $password,
            PASSWORD_DEFAULT
        );


    $insert =
        $db->prepare(
            "INSERT INTO medical_practitioners
            (
                full_name,
                passport_photo,
                qualification,
                specialty_id,
                license_number,
                date_of_birth,
                sex,
                current_work_station,
                college_name,
                graduation_year,
                phone,
                email,
                password,
                verification_status,
                is_active
            )
            VALUES
            (
                :full_name,
                :passport_photo,
                :qualification,
                :specialty_id,
                :license_number,
                :date_of_birth,
                :sex,
                :workstation,
                :college,
                :graduation_year,
                :phone,
                :email,
                :password,
                'pending',
                0
            )"
        );


    $insert->execute([
        ":full_name" =>
            $fullName,

        ":passport_photo" =>
            $databasePhotoPath,

        ":qualification" =>
            $qualification,

        ":specialty_id" =>
            $specialtyId,

        ":license_number" =>
            $licenseNumber,

        ":date_of_birth" =>
            $dateOfBirth,

        ":sex" =>
            $sex,

        ":workstation" =>
            $workstation !== ""
                ? $workstation
                : null,

        ":college" =>
            $college !== ""
                ? $college
                : null,

        ":graduation_year" =>
            $graduationYear !== ""
                ? $graduationYear
                : null,

        ":phone" =>
            $phone,

        ":email" =>
            $email,

        ":password" =>
            $hashedPassword
    ]);


    echo json_encode([
        "success" => true,
        "message" =>
            "Practitioner registration submitted for verification",
        "practitioner_id" =>
            $db->lastInsertId(),
        "verification_status" =>
            "pending"
    ]);


} catch (PDOException $e) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Unable to register practitioner"
    ]);
}