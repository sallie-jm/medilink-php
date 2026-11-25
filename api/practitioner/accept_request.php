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

$requestId      = intval($input["request_id"] ?? 0);
$practitionerId = intval($input["practitioner_id"] ?? 0);

if ($requestId <= 0 || $practitionerId <= 0) {
    echo json_encode(["success" => false, "message" => "Missing required fields"]);
    exit;
}

$database = new Database();
$db = $database->connect();

if (!$db) {
    echo json_encode(["success" => false, "message" => "Database connection failed"]);
    exit;
}

try {
    $db->beginTransaction();

    // Confirm there's an active broadcast to this practitioner
    $b = $db->prepare(
        "SELECT id FROM request_broadcasts
         WHERE request_id = :rid
           AND practitioner_id = :pid
           AND status IN ('sent','viewed')
         LIMIT 1"
    );
    $b->execute([":rid" => $requestId, ":pid" => $practitionerId]);
    $broadcast = $b->fetch();

    if (!$broadcast) {
        $db->rollBack();
        echo json_encode([
            "success" => false,
            "message" => "Request not available or already handled"
        ]);
        exit;
    }

    // Check the request is still open
    $r = $db->prepare(
        "SELECT status FROM service_requests WHERE id = :rid LIMIT 1"
    );
    $r->execute([":rid" => $requestId]);
    $row = $r->fetch();

    if (!$row || !in_array($row["status"], ["broadcasting", "pending", "practitioner_selected"])) {
        $db->rollBack();
        echo json_encode([
            "success" => false,
            "message" => "Request is no longer available"
        ]);
        exit;
    }

    // Accept this broadcast
    $db->prepare(
        "UPDATE request_broadcasts
         SET status = 'accepted', responded_at = NOW()
         WHERE request_id = :rid AND practitioner_id = :pid"
    )->execute([":rid" => $requestId, ":pid" => $practitionerId]);

    // Expire all other broadcasts
    $db->prepare(
        "UPDATE request_broadcasts
         SET status = 'expired', responded_at = NOW()
         WHERE request_id = :rid
           AND practitioner_id <> :pid
           AND status IN ('sent','viewed')"
    )->execute([":rid" => $requestId, ":pid" => $practitionerId]);

    // Update the request
    $db->prepare(
        "UPDATE service_requests
         SET assigned_practitioner_id = :pid,
             status = 'practitioner_accepted'
         WHERE id = :rid"
    )->execute([":pid" => $practitionerId, ":rid" => $requestId]);

    // Notify the client
    $clientIdQ = $db->prepare(
        "SELECT client_id FROM service_requests WHERE id = :rid"
    );
    $clientIdQ->execute([":rid" => $requestId]);
    $clientId = intval($clientIdQ->fetchColumn());

    if ($clientId > 0) {
        $db->prepare(
            "INSERT INTO notifications
             (user_type, user_id, title, message, notification_type, related_id)
             VALUES ('client', :cid, 'Practitioner Accepted',
                     'A practitioner has accepted your medical request.',
                     'request', :rid)"
        )->execute([":cid" => $clientId, ":rid" => $requestId]);
    }

    $db->commit();

    echo json_encode([
        "success" => true,
        "message" => "Request accepted",
        "request_id" => $requestId,
    ]);

} catch (PDOException $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo json_encode([
        "success" => false,
        "message" => "Unable to accept request"
    ]);
}