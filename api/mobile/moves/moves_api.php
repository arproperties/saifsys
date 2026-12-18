<?php
/**
 * Moves API (the staff app's Move In / Move Out button) — the gate and who is calling.
 *
 * Same plumbing as Store and Purchase: the same app key, PIN and token signing. The token carries
 * typ `staff_moves`, and every request checks again that the PIN is the one it was issued from,
 * the login is open, and Moves is still switched on in HR (staff_app_access, app 'moves').
 *
 * What staff do here is written straight into the ARS move-in / move-out inspection of the booking
 * (modules/ars/includes/ars_move_inspection.php), so it shows on the saifsys move page at once.
 * It never touches money, keys records or the deposit.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/fleet/fleet_api.php';
require_once dirname(__DIR__, 3) . '/modules/ars/includes/ars_helpers.php';
require_once dirname(__DIR__, 3) . '/modules/ars/includes/ars_move_inspection.php';
require_once dirname(__DIR__, 3) . '/modules/ars/includes/ars_staff_moves.php';

const STAFF_MOVES_APP = 'moves';

/** Moves switched on for this login in HR. */
const STAFF_MOVES_CONFIRM_APP = 'moves_confirm';

/** May this person confirm a pending booking from the app? A separate switch in HR (it posts to accounting). */
function moves_api_can_confirm(PDO $conn, int $userId): bool
{
    return $userId > 0 && fleet_app_access_has($conn, $userId, STAFF_MOVES_CONFIRM_APP);
}

function moves_api_allowed(PDO $conn, int $userId): bool
{
    return $userId > 0 && fleet_tables_ready($conn) && fleet_app_access_has($conn, $userId, STAFF_MOVES_APP)
        && getArsCompanyId($conn) > 0;
}

/** @return array{token:string,expires_in:int} */
function moves_api_issue_token(int $userId, int $pinEpoch): array
{
    $ttl = ops_api_token_ttl();
    return ['token' => ops_api_jwt_sign(['typ' => 'staff_moves', 'sub' => $userId, 'pin' => $pinEpoch], $ttl), 'expires_in' => $ttl];
}

function moves_api_boot(PDO $conn): void
{
    customer_api_json_headers();
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Ops-App-Key, X-Ops-Device-Id, X-Ops-Request-Id');
    customer_api_handle_options();
    header('Cache-Control: no-store');

    ops_api_require_app_key();

    if (!fleet_tables_ready($conn)) {
        customer_api_send_error('not_configured', 'This service is not available.', 503);
    }
}

function moves_api_parse_route(): string
{
    $fromQuery = trim((string)($_GET['route'] ?? ''), '/');
    if ($fromQuery !== '') {
        return $fromQuery;
    }
    $uriPath = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '');
    $prefix = get_application_web_root() . '/api/mobile/moves';
    if (strpos($uriPath, $prefix) !== 0) {
        return '';
    }
    $rest = trim(substr($uriPath, strlen($prefix)), '/');
    if ($rest === 'index.php' || str_starts_with($rest, 'index.php/')) {
        $rest = trim(substr($rest, strlen('index.php')), '/');
    }
    return $rest;
}

/**
 * The staff member named by the token, or 401.
 *
 * @return array{user_id:int,name:string,company_id:int}
 */
function moves_api_current_staff(PDO $conn): array
{
    $token = ops_api_bearer_token();
    $claims = $token === '' ? null : ops_api_jwt_verify($token);
    if (!$claims || ($claims['typ'] ?? '') !== 'staff_moves') {
        customer_api_send_error('unauthorized', 'Not authorised.', 401);
    }
    $userId = (int)($claims['sub'] ?? 0);
    $epoch = $userId > 0 ? ops_pin_current_epoch($conn, $userId) : null;
    if ($epoch === null || $epoch !== (int)($claims['pin'] ?? -1)) {
        customer_api_send_error('unauthorized', 'Not authorised.', 401);
    }
    require_once dirname(__DIR__, 3) . '/includes/account_status.php';
    if (account_login_block_reason($conn, $userId) !== null || !moves_api_allowed($conn, $userId)) {
        customer_api_send_error('unauthorized', 'Not authorised.', 401);
    }
    $stmt = $conn->prepare("SELECT COALESCE(NULLIF(fullname, ''), username) FROM `user` WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    return ['user_id' => $userId, 'name' => (string)$stmt->fetchColumn(), 'company_id' => getArsCompanyId($conn)];
}

/** The body: JSON, or a form whose "data" field holds the JSON. */
function moves_api_body(): array
{
    if (isset($_POST['data'])) {
        $data = json_decode((string)$_POST['data'], true);
        return is_array($data) ? $data : [];
    }
    return customer_api_read_json_body();
}
