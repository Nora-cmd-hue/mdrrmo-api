<?php
$allowed_origins = [
    "https://mdrrmo-command.hatchable.site",
    "https://mdrrmo-constituents-krpx.hatchable.site",
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowed_origins, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header("Vary: Origin");
}

header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json");

// --------------------------------------------------
// 1. JSON RESPONSE FUNCTION
// --------------------------------------------------

function respond(int $status, array $data): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// --------------------------------------------------
// 2. HANDLE OPTIONS PREFLIGHT
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// --------------------------------------------------
// 3. ALLOW POST ONLY
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST.'
    ]);
}

// --------------------------------------------------
// 4. LOAD DATABASE CONNECTION
// --------------------------------------------------

try {
    // Correct path:
    // api/incidents/create.php
    // ../../src/db/db_connection.php

    require_once __DIR__ . '/../../src/db/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection function was not found.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database connection did not return a PDO instance.'
        );
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // --------------------------------------------------
    // 5. RECEIVE JSON OR FORM DATA
    // --------------------------------------------------

    $rawBody = file_get_contents('php://input');
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $input = [];

    if (stripos($contentType, 'application/json') !== false) {
        if ($rawBody !== '' && $rawBody !== false) {
            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                respond(400, [
                    'success' => false,
                    'message' => 'Invalid JSON payload.'
                ]);
            }
            $input = $decoded;
        }
    } elseif (!empty($_POST)) {
        $input = $_POST;
    } elseif ($rawBody !== '' && $rawBody !== false) {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }

    $emergencyType = trim((string)($input['emergency_type'] ?? ''));
    $description = trim((string)($input['description'] ?? ''));

    $personsRaw = $input['persons_affected'] ?? null;
    $latitudeRaw = $input['latitude'] ?? null;
    $longitudeRaw = $input['longitude'] ?? null;
    $accuracyRaw = $input['gps_accuracy'] ?? null;

    // --------------------------------------------------
    // 6. VALIDATE EMERGENCY TYPE
    // --------------------------------------------------

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    // --------------------------------------------------
    // 7. VALIDATE DESCRIPTION
    // --------------------------------------------------

    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please provide an incident description.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'Description must not exceed 5000 characters.'
        ]);
    }

    // --------------------------------------------------
    // 8. VALIDATE PERSONS AFFECTED
    // --------------------------------------------------

    $isValidInt = is_int($personsRaw)
        || (is_string($personsRaw) && preg_match('/^-?\d+$/', trim($personsRaw)) === 1);

    if (
        $personsRaw === null ||
        is_bool($personsRaw) ||
        !$isValidInt ||
        (int)$personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int)$personsRaw;

    // --------------------------------------------------
    // 9. VALIDATE GPS COORDINATES
    // --------------------------------------------------

    if (
        $latitudeRaw === null ||
        $longitudeRaw === null ||
        is_bool($latitudeRaw) ||
        is_bool($longitudeRaw) ||
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;

    if (
        !is_finite($latitude) ||
        !is_finite($longitude) ||
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    // --------------------------------------------------
    // 10. VALIDATE GPS ACCURACY
    // --------------------------------------------------

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (
            is_bool($accuracyRaw) ||
            !is_numeric($accuracyRaw) ||
            !is_finite((float)$accuracyRaw) ||
            (float)$accuracyRaw < 0
        ) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // --------------------------------------------------
    // 11. VALIDATE OPTIONAL PHOTO (MULTIPART UPLOAD)
    // --------------------------------------------------

    $photoReceived = false;

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {
        $photo = $_FILES['photo'];

        if ($photo['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'Photo upload failed.'
            ]);
        }

        if ((int)$photo['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Photo must not exceed 5 MB.'
            ]);
        }

        if (!is_uploaded_file($photo['tmp_name'])) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid photo upload.'
            ]);
        }

        if (!class_exists('finfo')) {
            throw new RuntimeException(
                'PHP Fileinfo extension is not enabled.'
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($photo['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Only JPEG, PNG, WEBP, and GIF images are allowed.'
            ]);
        }

        $photoReceived = true;
    }

    /*
- IMPORTANT:
- The photo is validated but NOT saved by this version.
- Your provided database columns do not include a photo path.
- Implement secure file storage and a database reference separately
- before telling users that their uploaded photo has been stored.
     */

    // --------------------------------------------------
    // 12. INSERT INCIDENT INTO POSTGRESQL
    // --------------------------------------------------

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,

            ST_SetSRID(
                ST_MakePoint(
                    :geom_longitude,
                    :geom_latitude
                ),
                4326
            ),

            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Database did not return the newly created incident.'
        );
    }

    // --------------------------------------------------
    // 13. RETURN SUCCESS RESPONSE
    // --------------------------------------------------

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at'],
        'photo_received' => $photoReceived
    ]);

} catch (Throwable $e) {
    // --------------------------------------------------
    // 14. LOG INTERNAL ERROR
    // --------------------------------------------------

    error_log(
        'MDRRMO CREATE INCIDENT ERROR: ' .
        get_class($e) . ': ' .
        $e->getMessage()
    );

    // Do not expose database credentials or SQL errors publicly.

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
