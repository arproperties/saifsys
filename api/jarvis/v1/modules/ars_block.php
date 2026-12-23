<?php
/**
 * Jarvis API v1 — block an ARS unit's dates (maintenance, owner use, an Airbnb block, a hold), from Reem.
 *
 * Loaded only by ../act.php, after the action key has been checked and the acting user
 * found; opened directly it does nothing. $conn, $in (the JSON body), $action, $actorId,
 * $actorName and the jarvis_api_* helpers come from there. Reem calls `create` only after a
 * person said YES.
 *
 *   quote   what blocking would do, nothing saved: the unit, the dates, and anything in the way
 *           (an overlapping booking refuses it; an overlapping block is only a warning).
 *   create  the block, as the Blocked dates page's "add" (modules/ars/ajax_blocked_dates_actions.php):
 *           the same conflict check, then the row (block_type manual) and an audit line. An identical
 *           block that already exists (same unit and dates) is answered as already_done, nothing added.
 *
 * Body: unit_id (or unit, a unit number), from (first blocked day), to (the day the unit is free again,
 *   like a check-out), reason (required).
 *
 * Only for a saifsys user who is Owner, Admin, or in ARS Core or ARS Operations; anyone else is refused
 * with not_allowed (403), the quote included. Removing or changing a block is not here.
 */

declare(strict_types=1);

if (!defined('JARVIS_ACT')) {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 4);
require_once $root . '/modules/ars/includes/ars_helpers.php';
require_once $root . '/modules/ars/includes/ars_availability.php';
require_once $root . '/includes/AuditService.php';

function jarvis_blk_fail(string $code, string $message, int $status = 400, array $extra = []): void
{
    $conn = $GLOBALS['conn'] ?? null;
    if ($conn instanceof PDO && $conn->inTransaction()) {
        $conn->rollBack();
    }
    jarvis_api_error($code, $message, $status, $extra);
}

function jarvis_blk_actor_allowed(PDO $conn, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    $roles = $conn->prepare('SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?');
    $roles->execute([$userId]);
    if (array_intersect(['Owner', 'Admin'], $roles->fetchAll(PDO::FETCH_COLUMN) ?: [])) {
        return true;
    }
    $dept = $conn->prepare("SELECT COUNT(*) FROM user_roles ur JOIN role_departments rd ON rd.role_id = ur.role_id
        WHERE ur.user_id = ? AND rd.module = 'ars' AND rd.department IN ('ars_core', 'ars_operations')");
    $dept->execute([$userId]);
    return (int)$dept->fetchColumn() > 0;
}

if (!jarvis_blk_actor_allowed($conn, (int)$actorId)) {
    jarvis_blk_fail('not_allowed', ($actorName ?: 'This user') . ' has no ARS rights in saifsys (needs Owner, Admin, ARS Core or ARS Operations). Nothing was changed.', 403);
}
if (!in_array($action, ['quote', 'create'], true)) {
    jarvis_blk_fail('unknown_action', 'Unknown action. Try quote or create.', 404);
}

function jarvis_blk_date($v, string $name): string
{
    $v = trim((string)$v);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        jarvis_blk_fail('bad_date', "$name must be YYYY-MM-DD.");
    }
    return $v;
}

/** The request, checked: [company id, unit row, from, to, reason]. */
function jarvis_blk_input(PDO $conn, array $in, bool $lock = false): array
{
    $cid = (int)($conn->query("SELECT id FROM companies WHERE code = 'ARS' AND is_active = 1 LIMIT 1")->fetchColumn() ?: 0);
    if ($cid === 0) {
        jarvis_blk_fail('no_ars_company', 'No active company with code ARS.', 500);
    }
    $from = jarvis_blk_date($in['from'] ?? '', 'from');
    $to = jarvis_blk_date($in['to'] ?? '', 'to');
    if ($to <= $from) {
        jarvis_blk_fail('bad_dates', 'to (the day the unit is free again) must be after from.');
    }
    $reason = trim(mb_substr((string)($in['reason'] ?? ''), 0, 255));
    if ($reason === '') {
        jarvis_blk_fail('no_reason', 'A reason is required (maintenance, owner use, Airbnb block, hold ...).');
    }
    $id = (int)($in['unit_id'] ?? 0);
    $num = trim((string)($in['unit'] ?? ''));
    if ($id <= 0 && $num === '') {
        jarvis_blk_fail('no_unit', 'unit_id or unit (a unit number) is required.');
    }
    $q = "SELECT u.id, u.unit_number, bd.name AS building_name FROM re_units u LEFT JOIN re_buildings bd ON bd.id = u.building_id
          WHERE u.rental_mode IN ('short_term','both') AND " . ($id > 0 ? 'u.id = ?' : 'u.unit_number = ?') . ($lock ? ' FOR UPDATE' : '');
    $s = $conn->prepare($q);
    $s->execute([$id > 0 ? $id : $num]);
    $units = $s->fetchAll(PDO::FETCH_ASSOC);
    if (count($units) !== 1) {
        jarvis_blk_fail($units ? 'unit_ambiguous' : 'no_unit', $units
            ? "More than one ARS unit is numbered $num: " . implode(', ', array_map(static fn($u) => $u['building_name'] . ' ' . $u['unit_number'] . ' (unit_id ' . $u['id'] . ')', $units)) . '. Send unit_id.'
            : 'No ARS unit ' . ($id > 0 ? "with id $id" : "numbered $num") . '.', $units ? 409 : 404);
    }
    return [$cid, $units[0], $from, $to, $reason];
}

/** What stands in the way, the Blocked dates page's own check, plus blocks already there. */
function jarvis_blk_check(PDO $conn, int $cid, array $unit, string $from, string $to): array
{
    $occEnd = ars_booking_occupancy_end_sql();
    $s = $conn->prepare("SELECT booking_number, check_in, check_out FROM ars_bookings
        WHERE unit_id = ? AND company_id = ? AND status NOT IN ('cancelled','expired') AND check_in < ? AND {$occEnd} > ? LIMIT 5");
    $s->execute([(int)$unit['id'], $cid, $to, $from]);
    $bookings = $s->fetchAll(PDO::FETCH_ASSOC);
    $b = $conn->prepare('SELECT id, start_date, end_date, reason FROM ars_blocked_dates WHERE unit_id = ? AND company_id = ? AND start_date < ? AND end_date > ? LIMIT 5');
    $b->execute([(int)$unit['id'], $cid, $to, $from]);
    return ['bookings' => $bookings, 'blocks' => $b->fetchAll(PDO::FETCH_ASSOC)];
}

function jarvis_blk_summary(array $unit, string $from, string $to, string $reason, array $c): array
{
    return [
        'unit_id' => (int)$unit['id'], 'unit' => $unit['unit_number'], 'building' => $unit['building_name'],
        'from' => $from, 'to' => $to, 'nights' => (int)(new DateTime($to))->diff(new DateTime($from))->days, 'reason' => $reason,
        'free' => !$c['bookings'], 'in_the_way' => $c['bookings'], 'already_blocked' => $c['blocks'],
    ];
}

if ($action === 'quote') {
    [$cid, $unit, $from, $to, $reason] = jarvis_blk_input($conn, $in);
    jarvis_api_send(['ok' => true, 'quote' => jarvis_blk_summary($unit, $from, $to, $reason, jarvis_blk_check($conn, $cid, $unit, $from, $to))]);
}

// ---------- create ----------
$conn->beginTransaction();
try {
    [$cid, $unit, $from, $to, $reason] = jarvis_blk_input($conn, $in, true); // the unit row is locked: two at once wait their turn
    $c = jarvis_blk_check($conn, $cid, $unit, $from, $to);
    if ($c['bookings']) {
        jarvis_blk_fail('booking_in_the_way', 'Cannot block: overlapping bookings exist — ' . implode(', ', array_column($c['bookings'], 'booking_number')) . '. Nothing was changed.', 409,
            ['quote' => jarvis_blk_summary($unit, $from, $to, $reason, $c)]);
    }
    foreach ($c['blocks'] as $x) {
        if ($x['start_date'] === $from && $x['end_date'] === $to) {
            $conn->rollBack();
            jarvis_api_send(['ok' => true, 'created' => ['already_done' => true, 'block_id' => (int)$x['id'], 'unit' => $unit['unit_number'], 'from' => $from, 'to' => $to]]);
        }
    }
    $conn->prepare("INSERT INTO ars_blocked_dates (unit_id, company_id, start_date, end_date, reason, block_type, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, 'manual', ?, NOW())")->execute([(int)$unit['id'], $cid, $from, $to, $reason . ' (through Reem)', (int)$actorId]);
    $blockId = (int)$conn->lastInsertId();
    $conn->commit();
} catch (Throwable $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    jarvis_blk_fail('block_failed', 'The block was not made: ' . $e->getMessage(), 500);
}

try {
    AuditService::logEvent([
        'action' => 'unit_blocked', 'module' => 'ars', 'company_id' => $cid,
        'object_type' => 'ars_blocked_dates', 'object_id' => (string)$blockId,
        'object_ref' => $unit['building_name'] . ' ' . $unit['unit_number'],
        'summary' => 'Blocked ' . $unit['unit_number'] . ' ' . $from . ' to ' . $to . ': ' . $reason . ' (through Reem)',
        'user_id' => (int)$actorId, 'source' => 'user', 'success' => true,
        'new_data' => ['from' => $from, 'to' => $to, 'reason' => $reason],
    ]);
} catch (Throwable $ignored) {
}
jarvis_api_send(['ok' => true, 'created' => ['already_done' => false, 'block_id' => $blockId, 'unit' => $unit['unit_number'], 'building' => $unit['building_name'], 'from' => $from, 'to' => $to, 'warnings' => $c['blocks'] ? ['It overlaps a block that was already there.'] : []]]);
