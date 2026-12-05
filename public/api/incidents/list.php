<?php
/**
 * MDRRMO Response Emergency System
 * Command Center - Incident List API
 *
 * Endpoint:
 * GET /api/incidents/list.php
 *
 * Optional query parameters:
 * ?status=reported
 * ?type=Flood
 * ?limit=100
 *
 * Database:
 * PostgreSQL + PostGIS
 */

// --------------------------------------------------
// 1. ERROR AND RESPONSE CONFIGURATION
// --------------------------------------------------

ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// --------------------------------------------------
// 2. JSON RESPONSE FUNCTION
// --------------------------------------------------

function mdrrmoIncidentListResponse(
    int $statusCode,
    array $payload
): void {
    http_response_code($statusCode);

    $json = json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    if ($json === false) {
        http_response_code(500);
        echo '{"success":false,"message":"Unable to encode API response."}';
        exit;
    }

    echo $json;
    exit;
}

// --------------------------------------------------
// 3. HANDLE PREFLIGHT REQUEST
// --------------------------------------------------

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($requestMethod === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// --------------------------------------------------
// 4. ALLOW GET REQUESTS ONLY
// --------------------------------------------------

if ($requestMethod !== 'GET') {
    header('Allow: GET, OPTIONS');

    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

// --------------------------------------------------
// 5. DATABASE CONNECTION AND INCIDENT RETRIEVAL
// --------------------------------------------------

try {

    /**
     * Find the database connection helper.
     *
     * Expected location:
     * src/db/db_connection.php
     *
     * Supports common Render project directory layouts.
     */

    $databaseCandidates = [
        dirname(__DIR__, 2) . '/src/db/db_connection.php',
        dirname(__DIR__, 3) . '/src/db/db_connection.php',
        dirname(__DIR__, 2) . '/src/db_connection.php',
        dirname(__DIR__, 3) . '/src/db_connection.php'
    ];

    $databaseFile = null;

    foreach ($databaseCandidates as $candidate) {
        if (is_file($candidate) && is_readable($candidate)) {
            $databaseFile = $candidate;
            break;
        }
    }

    if ($databaseFile === null) {
        throw new RuntimeException(
            'Database connection helper was not found. Checked: ' .
            implode(', ', $databaseCandidates)
        );
    }

    require_once $databaseFile;

    // Verify database connection function.
    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() is not defined in the database helper.'
        );
    }

    // Connect to PostgreSQL.
    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database connection did not return a PDO instance.'
        );
    }

    // Set PDO behavior.
    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $pdo->setAttribute(
        PDO::ATTR_DEFAULT_FETCH_MODE,
        PDO::FETCH_ASSOC
    );

    // --------------------------------------------------
    // 6. BUILD SQL QUERY
    // --------------------------------------------------

    $sql = '
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at
        FROM public.emergency_incidents
        WHERE 1 = 1
    ';

    $params = [];

    // Filter by incident status.
    if (
        isset($_GET['status']) &&
        trim((string) $_GET['status']) !== ''
    ) {
        $sql .= ' AND LOWER(status) = LOWER(:status)';

        $params['status'] = trim(
            (string) $_GET['status']
        );
    }

    // Filter by emergency type.
    if (
        isset($_GET['type']) &&
        trim((string) $_GET['type']) !== ''
    ) {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';

        $params['type'] = trim(
            (string) $_GET['type']
        );
    }

    // --------------------------------------------------
    // 7. VALIDATE RESULT LIMIT
    // --------------------------------------------------

    $requestedLimit = $_GET['limit'] ?? 100;

    if (
        filter_var(
            $requestedLimit,
            FILTER_VALIDATE_INT
        ) === false
    ) {
        $requestedLimit = 100;
    }

    $limit = max(
        1,
        min(500, (int) $requestedLimit)
    );

    $sql .= '
        ORDER BY
            reported_at DESC NULLS LAST,
            incident_id DESC
        LIMIT :limit
    ';

    // --------------------------------------------------
    // 8. EXECUTE QUERY
    // --------------------------------------------------

    $stmt = $pdo->prepare($sql);

    foreach ($params as $key => $value) {
        $stmt->bindValue(
            ':' . $key,
            $value,
            PDO::PARAM_STR
        );
    }

    $stmt->bindValue(
        ':limit',
        $limit,
        PDO::PARAM_INT
    );

    $stmt->execute();

    $incidents = $stmt->fetchAll();

    // --------------------------------------------------
    // 9. NORMALIZE DATABASE VALUES
    // --------------------------------------------------

    foreach ($incidents as &$incident) {

        // Incident ID.
        if (isset($incident['incident_id'])) {
            $incident['incident_id'] =
                (int) $incident['incident_id'];
        }

        // Persons affected.
        if (
            isset($incident['persons_affected']) &&
            is_numeric($incident['persons_affected'])
        ) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        // GPS coordinates and accuracy.
        foreach (
            ['latitude', 'longitude', 'gps_accuracy'] as $field
        ) {
            if (
                isset($incident[$field]) &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] =
                    (float) $incident[$field];
            }
        }
    }

    unset($incident);

    // --------------------------------------------------
    // 10. RETURN SUCCESSFUL RESPONSE
    // --------------------------------------------------

    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {

    // Write full diagnostic details to Render logs.
    error_log(
        'MDRRMO INCIDENT LIST ERROR: ' .
        $e->getMessage() .
        ' | FILE: ' . $e->getFile() .
        ' | LINE: ' . $e->getLine()
    );

    // Never expose database credentials or internal errors publicly.
    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check Render logs.',
        'error_code' => 'INCIDENT_LIST_ERROR'
    ]);
}
