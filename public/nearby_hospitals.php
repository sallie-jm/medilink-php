
<?php

error_reporting(0);
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// --------------------------------------------------
// JSON RESPONSE
// --------------------------------------------------

function sendResponse($success, $message = '', $data = [])
{
    http_response_code($success ? 200 : 400);

    echo json_encode(
        array_merge([
            'success' => $success,
            'message' => $message
        ], $data),
        JSON_UNESCAPED_UNICODE
    );

    exit;
}

// --------------------------------------------------
// CORS PREFLIGHT
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// --------------------------------------------------
// REQUEST METHOD
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Invalid request method');
}

// --------------------------------------------------
// READ REQUEST DATA
// --------------------------------------------------

$input = json_decode(
    file_get_contents('php://input'),
    true
);

if (!is_array($input)) {
    sendResponse(false, 'Invalid request data');
}

// --------------------------------------------------
// VALIDATE LOCATION
// --------------------------------------------------

if (
    !isset($input['latitude']) ||
    !isset($input['longitude']) ||
    !is_numeric($input['latitude']) ||
    !is_numeric($input['longitude'])
) {
    sendResponse(false, 'Valid location is required');
}

$lat = (float)$input['latitude'];
$lng = (float)$input['longitude'];

if (
    $lat < -90 || $lat > 90 ||
    $lng < -180 || $lng > 180
) {
    sendResponse(false, 'Invalid coordinates');
}

// --------------------------------------------------
// SEARCH RADIUS
// --------------------------------------------------

$radius = isset($input['radius_km']) &&
          is_numeric($input['radius_km'])
    ? (float)$input['radius_km']
    : 50;

if ($radius <= 0 || $radius > 200) {
    $radius = 50;
}

// --------------------------------------------------
// DATABASE CONNECTION
// --------------------------------------------------

require_once dirname(__DIR__, 2) . '/config/database.php';

try {

    $database = new Database();
    $db = $database->connect();

    if (!$db) {
        sendResponse(false, 'Database connection failed');
    }

    // --------------------------------------------------
    // FIND NEARBY HOSPITALS
    // --------------------------------------------------

    $sql = "
        SELECT
            id,
            name,
            phone,
            email,
            address,
            latitude,
            longitude,

            (
                6371 * ACOS(
                    LEAST(1, GREATEST(-1,
                        COS(RADIANS(:lat1))
                        * COS(RADIANS(latitude))
                        * COS(RADIANS(longitude) - RADIANS(:lng1))
                        + SIN(RADIANS(:lat2))
                        * SIN(RADIANS(latitude))
                    ))
                )
            ) AS distance_km

        FROM hospitals

        WHERE is_active = 1
          AND latitude IS NOT NULL
          AND longitude IS NOT NULL
          AND latitude BETWEEN -90 AND 90
          AND longitude BETWEEN -180 AND 180

        HAVING distance_km <= :radius

        ORDER BY distance_km ASC

        LIMIT 50
    ";

    $stmt = $db->prepare($sql);

    $stmt->bindValue(':lat1', $lat);
    $stmt->bindValue(':lat2', $lat);
    $stmt->bindValue(':lng1', $lng);
    $stmt->bindValue(':radius', $radius);

    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // --------------------------------------------------
    // FORMAT RESULTS
    // --------------------------------------------------

    $hospitals = [];

    foreach ($rows as $row) {

        $hospitals[] = [
            'id' => (int)$row['id'],

            'name' => $row['name'],

            'phone' => $row['phone'],

            'email' => $row['email'],

            'address' => $row['address'],

            'latitude' => (float)$row['latitude'],

            'longitude' => (float)$row['longitude'],

            'distance_km' => round(
                (float)$row['distance_km'],
                2
            )
        ];
    }

    // --------------------------------------------------
    // SUCCESS RESPONSE
    // --------------------------------------------------

    sendResponse(
        true,
        'Nearby hospitals loaded successfully',
        [
            'total' => count($hospitals),
            'radius_km' => $radius,
            'hospitals' => $hospitals
        ]
    );

} catch (Throwable $e) {

    error_log(
        'Nearby hospitals API error: ' . $e->getMessage()
    );

    sendResponse(
        false,
        'Unable to load nearby hospitals'
    );
}
