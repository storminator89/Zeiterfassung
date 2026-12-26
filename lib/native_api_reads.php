<?php

/** Keep validation errors separate from database or serialization failures. */
function native_api_error(int $status, string $message): void
{
    http_response_code($status);
    if ($status >= 500 && function_exists('chrono_native_error_correlation')) {
        chrono_native_error_correlation($status);
    }
    echo json_encode(['success' => false, 'message' => $message]);
}

/**
 * Native GET responses are encoded in full before any output. The read
 * transaction belongs to this function only. Never roll back a caller's work.
 */
function native_api_read(PDO $db, Closure $read, ?string $unavailable = null): void
{
    try {
        $db->beginTransaction();
        try {
            $result = $read();
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        native_api_error($unavailable === null ? 500 : 503, $unavailable ?? 'Internal server error');
    }
}

/**
 * @OA\Get(
 *     path="/api.php/users",
 *     summary="Get the authenticated user",
 *     @OA\Response(response=200, description="List of users"),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=500, description="Internal server error")
 * )
 */
function getUsers(PDO $conn, int $user_id): void
{
    native_api_read($conn, static function () use ($conn, $user_id): array {
        $statement = $conn->prepare('SELECT id, username, email, role FROM users WHERE id = ?');
        try {
            $statement->execute([$user_id]);
            return ['success' => true, 'data' => $statement->fetchAll(PDO::FETCH_ASSOC)];
        } finally {
            $statement->closeCursor();
        }
    });
}

function getCorrectionStatus(PDO $conn, int $user_id): void
{
    header('Cache-Control: no-store');
    require_once __DIR__.'/api_correction_status.php';
    try {
        $page = api_correction_status_query($_GET);
    } catch (InvalidArgumentException $error) {
        native_api_error(400, $error->getMessage());
        return;
    }
    native_api_read($conn, static fn() => api_own_correction_status_snapshot(
        $conn, $user_id, $page['status'], $page['limit'], $page['offset'],
        $page['request_id'] ?? null, $page['record_id'] ?? null, $page['before'] ?? null,
    ), 'Correction status unavailable.');
}

function getWorkModel(PDO $conn, int $user_id): void
{
    header('Cache-Control: no-store');
    require_once __DIR__.'/api_work_model.php';
    try {
        $day = api_work_model_query($_GET);
    } catch (InvalidArgumentException $error) {
        native_api_error(400, $error->getMessage());
        return;
    }
    native_api_read($conn, static fn() => api_own_work_model_snapshot($conn, $user_id, $day),
        'Work model unavailable.');
}

function getWorkModelVersions(PDO $conn, int $user_id): void
{
    header('Cache-Control: no-store');
    require_once __DIR__.'/api_work_model.php';
    try {
        $page = api_work_model_versions_query($_GET);
    } catch (InvalidArgumentException $error) {
        native_api_error(400, $error->getMessage());
        return;
    }
    native_api_read($conn, static fn() => api_own_work_model_versions_snapshot(
        $conn, $user_id, $page['limit'], $page['offset'],
    ), 'Work-model versions unavailable.');
}
