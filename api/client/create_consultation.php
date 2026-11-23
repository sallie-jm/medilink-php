<?php
error_reporting(0);
ini_set('display_errors', 0);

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

$clientId       = intval($input["client_id"] ?? 0);
$practitionerId = intval($input["practitioner_id"] ?? 0);
$specialtyId    = intval($input["specialty_id"] ?? 0);
$problem        = trim($input["problem_description"] ?? "");
$amount         = floatval($input["amount"] ?? 0);

if ($clientId <= 0 || $practitionerId <= 0 || $specialtyId <= 0) {
    echo json_encode(["success" => false, "message" => "Missing required IDs"]);
    exit;
}

if ($problem === "") {
    echo json_encode(["success" => false, "message" => "Please describe the medical problem"]);
    exit;
}

if (strlen($problem) > 2000) {
    echo json_encode(["success" => false, "message" => "Problem description is too long"]);
    exit;
}

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode(["success" => false, "message" => "Database connection failed"]);
    exit;
}

try {
    // Verify client
    $c = $db->prepare("SELECT id FROM clients WHERE id = :id LIMIT 1");
    $c->execute([":id" => $clientId]);
    if (!$c->fetch()) {
        echo json_encode(["success" => false, "message" => "Client not found"]);
        exit;
    }

    // Verify practitioner (must be verified, active, and match specialty)
    $p = $db->prepare(
        "SELECT id, specialty_id FROM medical_practitioners
         WHERE id = :id
           AND verification_status = 'verified'
           AND is_active = 1
         LIMIT 1"
    );
    $p->execute([":id" => $practitionerId]);
    $practitioner = $p->fetch(PDO::FETCH_ASSOC);

    if (!$practitioner) {
        echo json_encode(["success" => false, "message" => "Practitioner unavailable"]);
        exit;
    }

    if (intval($practitioner["specialty_id"]) !== $specialtyId) {
        echo json_encode(["success" => false, "message" => "Practitioner specialty mismatch"]);
        exit;
    }

    // Create consultation
    $ins = $db->prepare(
        "INSERT INTO consultations
         (client_id, practitioner_id, specialty_id, problem_description, amount, status)
         VALUES (:client_id, :practitioner_id, :specialty_id, :problem, :amount, 'pending_payment')"
    );
    $ins->execute([
        ":client_id" => $clientId,
        ":practitioner_id" => $practitionerId,
        ":specialty_id" => $specialtyId,
        ":problem" => $problem,
        ":amount" => $amount,
    ]);

    $consultationId = intval($db->lastInsertId());

    // Create pending payment row
    $pay = $db->prepare(
        "INSERT INTO payments
         (consultation_id, client_id, practitioner_id, amount, status)
         VALUES (:cid, :clid, :pid, :amount, 'pending')"
    );
    $pay->execute([
        ":cid" => $consultationId,
        ":clid" => $clientId,
        ":pid" => $practitionerId,
        ":amount" => $amount,
    ]);

    // Notify practitioner
    $notif = $db->prepare(
        "INSERT INTO notifications
         (user_type, user_id, title, message, notification_type, related_id)
         VALUES ('practitioner', :pid, 'New Consultation Request',
                 'A client has requested an online consultation with you.',
                 'consultation', :related)"
    );
    $notif->execute([
        ":pid" => $practitionerId,
        ":related" => $consultationId,
    ]);

    echo json_encode([
        "success" => true,
        "message" => "Consultation request submitted. Please complete payment.",
        "consultation_id" => $consultationId,
        "amount" => $amount,
        "status" => "pending_payment",
    ]);

} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Unable to create consultation: " . $e->getMessage()
    ]);
}