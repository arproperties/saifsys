<?php
/**
 * ARS Assist - monthly rent negotiation bot. Scripted (no AI): every answer comes from the rules in
 * ars_assist_rent_config.php. The floor price never leaves this file's callers: replies carry only the
 * asking price, the current quote and the price agreed.
 *
 * ars_rent_*() functions are pure (no database, no session) so they can be tested; the page keeps the state.
 */

declare(strict_types=1);

function ars_rent_config(): array
{
    static $cfg = null;
    $cfg ??= require __DIR__ . '/ars_assist_rent_config.php';
    $chosen = ars_rent_chosen_units();
    if ($chosen !== null) {
        $cfg['units'] = $chosen; // the apartments picked on the leads page replace the ones in the config file
    }
    return $cfg;
}

/** Holds the apartments picked on the leads page (null = none loaded: the config file's units are used, as in the tests). */
function ars_rent_chosen_units(?array $set = null, bool $reset = false): ?array
{
    static $units = null;
    if ($reset) {
        $units = null;
    } elseif ($set !== null) {
        $units = $set;
    }
    return $units;
}

/** "If anything is unclear, get in touch with reception": the sentence the assistant adds when it cannot help. */
function ars_rent_reception_line(?PDO $conn = null): string
{
    $phone = trim((string)ars_rent_config()['reception_phone']);
    if ($phone === '' && $conn) {
        try {
            $phone = trim((string)$conn->query("SELECT doc_brand_phone FROM ars_company_settings WHERE doc_brand_phone IS NOT NULL AND doc_brand_phone <> '' LIMIT 1")->fetchColumn());
        } catch (Throwable $e) {
            $phone = '';
        }
    }
    return 'If anything is unclear, please get in touch with our reception team' . ($phone !== '' ? ' on ' . $phone : '') . ', they will gladly help.';
}

function ars_rent_round(float $n): int
{
    return (int)(round($n / 50) * 50);
}

function ars_rent_unit(string $key): ?array
{
    foreach (ars_rent_config()['units'] as $u) {
        if ($u['key'] === $key) {
            return $u;
        }
    }
    return null;
}

/**
 * The three prices for a contract length, from the monthly rent set on the leads page (the "base" = the opening price).
 * 12 months = the base; 1 to 11 months cost the extra percent.
 *   asking = the opening price   normal = the first counter (opening - first month step)   floor = the final price (opening - both steps)
 */
function ars_rent_prices(array $unit, int $months): array
{
    $cfg = ars_rent_config();
    $extra = $months < 12 ? 1 + ((float)$cfg['short_term_extra_percent'] / 100) : 1.0; // under 12 months costs the extra percent
    $base = ars_rent_round($unit['asking'] * $extra);
    [$s1, $s2] = $cfg['month_steps'];
    return ['asking' => $base, 'normal' => $base - (int)$s1, 'floor' => $base - (int)$s1 - (int)$s2];
}

/** The same three prices for a nightly rate (per night): opening, first counter, final. */
function ars_rent_night_prices(int $nightly): array
{
    [$s1, $s2] = ars_rent_config()['night_steps'];
    return ['asking' => $nightly, 'normal' => $nightly - (int)$s1, 'floor' => $nightly - (int)$s1 - (int)$s2];
}

/** What the bot quotes after $round counters already made: first the normal price, then the final price. */
function ars_rent_counter(array $prices, int $round): int
{
    return $round <= 0 ? $prices['normal'] : $prices['floor'];
}

/**
 * The visitor offers a rent (per month, or per night). The bot opens, drops to the first counter, then to the final price and stops:
 *  ['result' => 'accepted', 'price' => agreed monthly rent]
 *  ['result' => 'counter',  'price' => new quote, 'final' => bool]
 * An offer at or above the opening price pays the opening price; an offer at or above the next quote pays that quote.
 *
 * @param array{asking:int,normal:int,floor:int} $prices
 */
function ars_rent_offer(array $prices, float $offer, int $round): array
{
    if ($offer >= $prices['asking']) {
        return ['result' => 'accepted', 'price' => $prices['asking']];
    }
    $next = ars_rent_counter($prices, $round);
    if ($offer >= $next) {
        return ['result' => 'accepted', 'price' => $next];
    }
    return ['result' => 'counter', 'price' => $next, 'final' => $next <= $prices['floor']];
}

function ars_rent_ensure_table(PDO $conn): void
{
    $conn->exec("
        CREATE TABLE IF NOT EXISTS ars_rent_leads (
          id INT AUTO_INCREMENT PRIMARY KEY,
          unit_number VARCHAR(50) NOT NULL,
          unit_label VARCHAR(100) NOT NULL,
          months INT NOT NULL,
          asking_price INT NOT NULL,
          agreed_price INT NOT NULL,
          name VARCHAR(150) NOT NULL,
          phone VARCHAR(40) NOT NULL,
          emirates_id VARCHAR(20) NULL,
          move_in DATE NULL,
          note VARCHAR(500) NULL,
          ip VARCHAR(45) NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    // Table made before the Emirates ID was asked for.
    if (!$conn->query("SHOW COLUMNS FROM ars_rent_leads LIKE 'emirates_id'")->fetch(PDO::FETCH_ASSOC)) {
        $conn->exec("ALTER TABLE ars_rent_leads ADD COLUMN emirates_id VARCHAR(20) NULL AFTER phone");
    }
}

/** Units as the visitor sees them: label, balcony, asking price, building and size read from saifsys. */
function ars_rent_cards(PDO $conn): array
{
    $out = [];
    foreach (ars_rent_config()['units'] as $u) {
        $st = $conn->prepare("SELECT b.name AS building, ru.unit_size_sqft FROM re_units ru LEFT JOIN re_buildings b ON b.id = ru.building_id WHERE ru.unit_number = ? ORDER BY ru.id LIMIT 1");
        $st->execute([$u['unit']]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out[] = [
            'key' => $u['key'], 'type' => (string)($u['type'] ?? ''), 'label' => $u['label'], 'balcony' => (bool)$u['balcony'], 'short' => (string)($u['short'] ?? ($u['balcony'] ? 'With balcony' : 'Without balcony')),
            'building' => (string)($row['building'] ?? ''), 'size' => (int)($row['unit_size_sqft'] ?? 0),
            'asking' => ars_rent_prices($u, 12)['asking'],
        ];
    }
    return $out;
}


/* ------------------------------------------------------------------------------------------------
 * Which apartments Ayla offers: picked on the leads page from the ARS units that are vacant now or
 * free within 30 days. At most 4 (for example 2 studios and 2 one-bedrooms). The lowest price (floor) is kept here and never sent to a visitor.
 * ---------------------------------------------------------------------------------------------- */

function ars_rent_ensure_units_table(PDO $conn): void
{
    $conn->exec("
        CREATE TABLE IF NOT EXISTS ars_rent_chat_units (
            slot TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            unit_id INT NOT NULL,
            asking INT NOT NULL,
            floor_price INT NOT NULL,
            updated_by INT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** "Studio" / "1 bedroom" from the unit's type. */
function ars_rent_type_label(string $type): string
{
    $names = ['studio' => 'Studio', '1br' => '1 bedroom', '2br' => '2 bedroom', '3br' => '3 bedroom', '4br' => '4 bedroom', 'penthouse' => 'Penthouse'];
    return $names[$type] ?? 'Apartment';
}

/** "1 bedroom with balcony" / "Studio without balcony" from the unit's type. */
function ars_rent_unit_label(string $type, bool $balcony): string
{
    return ars_rent_type_label($type) . ($balcony ? ' with balcony' : ' without balcony');
}

/**
 * The ARS units that can be offered for monthly rent: vacant now, or whose running stays end within $days
 * days with nothing booked straight after. Each: unit_id, unit_number, building, label, balcony, state
 * ('vacant'|'soon'), free_from (Y-m-d), next_booking (Y-m-d|null), monthly_rate.
 */
function ars_rent_candidates(PDO $conn, int $companyId, int $days = 30): array
{
    require_once __DIR__ . '/ars_permissions.php';
    [$where, $params] = ars_short_term_units_where($companyId, 'ru'); // the same ARS units the booking form offers
    $st = $conn->prepare("
        SELECT ru.id, ru.unit_number, ru.unit_type, ru.balcony, ru.monthly_rate, b.name AS building
        FROM re_units ru LEFT JOIN re_buildings b ON b.id = ru.building_id
        WHERE {$where} AND ru.status <> 'maintenance'
        ORDER BY b.name, ru.unit_number");
    $st->execute($params);
    $units = $st->fetchAll(PDO::FETCH_ASSOC);

    $bk = $conn->prepare("
        SELECT check_in, COALESCE(actual_check_out, check_out) AS end_date FROM ars_bookings
        WHERE unit_id = ? AND status IN ('pending','confirmed','checked_in') AND COALESCE(actual_check_out, check_out) > CURDATE()
        ORDER BY check_in");
    $today = date('Y-m-d');
    $limit = date('Y-m-d', strtotime("+$days days"));
    $out = [];
    foreach ($units as $u) {
        $bk->execute([$u['id']]);
        $free = $today;
        $next = null;
        foreach ($bk->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $in = substr((string)$b['check_in'], 0, 10);
            $end = substr((string)$b['end_date'], 0, 10);
            if ($in <= $free) {
                $free = max($free, $end); // the stay is running now, or follows straight on
            } else {
                $next = $in;
                break;
            }
        }
        if ($free > $limit) {
            continue;
        }
        $out[] = [
            'unit_id' => (int)$u['id'], 'unit_number' => (string)$u['unit_number'], 'building' => (string)($u['building'] ?? ''),
            'label' => ars_rent_unit_label((string)$u['unit_type'], (bool)$u['balcony']), 'balcony' => (bool)$u['balcony'],
            'state' => $free <= $today ? 'vacant' : 'soon', 'free_from' => $free, 'next_booking' => $next,
            'monthly_rate' => (int)$u['monthly_rate'],
        ];
    }
    return $out;
}

/** The saved picks: slot => [unit_id, asking, floor]. */
function ars_rent_saved_picks(PDO $conn): array
{
    ars_rent_ensure_units_table($conn);
    $out = [];
    foreach ($conn->query("SELECT slot, unit_id, asking, floor_price FROM ars_rent_chat_units ORDER BY slot")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['slot']] = ['unit_id' => (int)$r['unit_id'], 'asking' => (int)$r['asking'], 'floor' => (int)$r['floor_price']];
    }
    return $out;
}

/**
 * Save the picks (replaces the old ones). $picks = list of [unit_id, asking, floor]; empty rows are skipped.
 * Returns error text, or '' when saved.
 */
function ars_rent_save_picks(PDO $conn, int $companyId, array $picks, ?int $userId): string
{
    $clean = [];
    foreach ($picks as $p) {
        $uid = (int)($p['unit_id'] ?? 0);
        if ($uid <= 0) {
            continue;
        }
        $ask = (int)round((float)preg_replace('/[^\d.]/', '', (string)($p['asking'] ?? '')));
        if ($ask < 1000 || $ask > 100000) {
            return 'Type the monthly rent for each apartment, in AED.';
        }
        $clean[$uid] = ['unit_id' => $uid, 'asking' => $ask, 'floor' => $ask - array_sum(ars_rent_config()['month_steps'])];
    }
    if (count($clean) > 4) {
        return 'Choose at most 4 apartments.';
    }
    $known = array_column(ars_rent_candidates($conn, $companyId), 'unit_id');
    $had = array_column(ars_rent_saved_picks($conn), 'unit_id');
    foreach ($clean as $uid => $_) {
        if (!in_array($uid, $known, true) && !in_array($uid, $had, true)) {
            return 'That apartment is not vacant or about to be vacant.';
        }
    }
    $conn->beginTransaction();
    try {
        $conn->exec("DELETE FROM ars_rent_chat_units");
        $ins = $conn->prepare("INSERT INTO ars_rent_chat_units (slot, unit_id, asking, floor_price, updated_by) VALUES (?,?,?,?,?)");
        $slot = 1;
        foreach ($clean as $c) {
            $ins->execute([$slot++, $c['unit_id'], $c['asking'], $c['floor'], $userId]);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollBack();
        return 'Could not save. Please try again.';
    }
    return '';
}

/**
 * Put the saved picks to work for this request. Nothing saved = no apartment is offered (the chat says so),
 * so a forgotten setup never shows placeholder prices.
 */
function ars_rent_load_units(PDO $conn): void
{
    $units = [];
    $q = $conn->prepare("SELECT unit_number, unit_type, balcony, nightly_rate FROM re_units WHERE id = ?");
    foreach (ars_rent_saved_picks($conn) as $slot => $p) {
        $q->execute([$p['unit_id']]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            continue;
        }
        $units[] = [
            'key' => 'u' . $slot, 'unit' => (string)$r['unit_number'], 'type' => (string)$r['unit_type'], 'balcony' => (bool)$r['balcony'],
            'label' => ars_rent_unit_label((string)$r['unit_type'], (bool)$r['balcony']),
            'asking' => $p['asking'], 'floor' => $p['floor'], 'nightly' => (int)round((float)$r['nightly_rate']),
        ];
    }
    // Within one type, two apartments that differ only by balcony get "With/Without balcony" buttons, otherwise the unit number.
    $byType = [];
    foreach ($units as $u) {
        $byType[$u['type']][] = $u;
    }
    foreach ($units as &$u) {
        $g = $byType[$u['type']];
        $differ = count($g) === 2 && $g[0]['balcony'] !== $g[1]['balcony'];
        $u['short'] = $differ ? ($u['balcony'] ? 'With balcony' : 'Without balcony') : 'Unit ' . $u['unit'];
    }
    unset($u);
    ars_rent_chosen_units($units);
}
