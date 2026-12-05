<?php
/**
 * ARS Rental Contract clauses: the standard clauses (edited by Owner / Admin on rental_contract_clauses.php)
 * and each contract's own copy of them (edited while the contract is a draft, in the Clauses popup).
 *
 *   ars_contract_clauses      the standard wording, per company, in order; new contracts start with the ones switched on.
 *                             Seeded the first time from templates/ars_rental_clauses.json (the wording the template had).
 *   ars_rental_contracts.clauses
 *                             the contract's own copy (JSON), made the first time one of its clauses is changed and when it
 *                             is confirmed, so a final contract never changes when the standard wording does. NULL on a draft
 *                             = it still follows the standard clauses.
 *   ars_contract_clause_log   who changed which clause of a contract, and when.
 *
 * A clause: ckey, title_en, body_en, title_ar, body_ar, split. Bodies are plain text, one paragraph a line; fields such as
 * {{RENT}} are filled by arc_fill(). split = each paragraph pair is its own row (long clauses, so the PDF breaks well).
 * The clause "intro" (the opening lines, before the parties) is always first and cannot be removed or moved.
 */

const ACL_SEED_FILE = __DIR__ . '/../templates/ars_rental_clauses.json';

/** The fields a clause can use (filled from the contract). */
const ACL_FIELDS = ['{{DATE}}', '{{DATE_LONG}}', '{{TENANT_NAME}}', '{{TENANT_EID}}', '{{TENANT_PASSPORT}}', '{{TENANT_MOBILE}}',
    '{{TENANT_EMAIL}}', '{{TENANT_ADDRESS}}', '{{LANDLORD_NAME}}', '{{UNIT_NO}}', '{{UNIT_TYPE}}', '{{START_DATE}}', '{{END_DATE}}',
    '{{RENT}}', '{{RENT_WORDS_EN}}', '{{RENT_WORDS_AR}}', '{{TERMS_OF_PAYMENT}}', '{{DEPOSIT}}', '{{DEPOSIT_WORDS_EN}}', '{{CONTRACT_TYPE}}'];

function acl_ensure_tables(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->exec("
        CREATE TABLE IF NOT EXISTS `ars_contract_clauses` (
          `id` INT(11) NOT NULL AUTO_INCREMENT,
          `company_id` INT(11) NOT NULL,
          `sort_order` INT(11) NOT NULL DEFAULT 0,
          `ckey` VARCHAR(20) NOT NULL,
          `title_en` VARCHAR(300) NOT NULL DEFAULT '',
          `body_en` TEXT NOT NULL,
          `title_ar` VARCHAR(300) NOT NULL DEFAULT '',
          `body_ar` TEXT NOT NULL,
          `split` TINYINT(1) NOT NULL DEFAULT 0,
          `is_active` TINYINT(1) NOT NULL DEFAULT 1,
          `updated_by` INT(11) DEFAULT NULL,
          `updated_at` DATETIME DEFAULT NULL,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uq_company_ckey` (`company_id`, `ckey`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $conn->exec("
        CREATE TABLE IF NOT EXISTS `ars_contract_clause_log` (
          `id` INT(11) NOT NULL AUTO_INCREMENT,
          `contract_id` INT(11) NOT NULL,
          `ckey` VARCHAR(20) DEFAULT NULL,
          `title` VARCHAR(300) NOT NULL DEFAULT '',
          `action` VARCHAR(20) NOT NULL,
          `user_id` INT(11) DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_contract` (`contract_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $has = $conn->query("SHOW COLUMNS FROM `ars_rental_contracts` LIKE 'clauses'")->fetch(PDO::FETCH_ASSOC);
    if (!$has) {
        $conn->exec("ALTER TABLE `ars_rental_contracts` ADD COLUMN `clauses` LONGTEXT DEFAULT NULL AFTER `security_deposit`");
        // Contracts already confirmed were made with the template's wording: they keep it.
        $conn->prepare("UPDATE `ars_rental_contracts` SET `clauses` = ? WHERE `status` IN ('final', 'cancelled') AND `clauses` IS NULL")
            ->execute([json_encode(acl_seed(), JSON_UNESCAPED_UNICODE)]);
    }
    $done = true;
}

/** The wording the template had, as clauses. */
function acl_seed(): array
{
    $list = json_decode((string)@file_get_contents(ACL_SEED_FILE), true);
    if (!is_array($list) || !$list) {
        throw new RuntimeException('The standard clauses file is missing (modules/ars/templates/ars_rental_clauses.json).');
    }
    return array_map('acl_clean', $list);
}

/** A clause as kept: the six fields, trimmed; the bodies one paragraph a line, no empty lines, no HTML. */
function acl_clean(array $c): array
{
    $text = function ($s, int $max) {
        $s = str_replace(["\r\n", "\r"], "\n", strip_tags((string)$s));
        $lines = array_values(array_filter(array_map('trim', explode("\n", $s)), fn($l) => $l !== ''));
        return mb_substr(implode("\n", $lines), 0, $max);
    };
    return [
        'ckey' => preg_replace('/[^a-z0-9]/', '', (string)($c['ckey'] ?? '')),
        'title_en' => $text($c['title_en'] ?? '', 300),
        'body_en' => $text($c['body_en'] ?? '', 20000),
        'title_ar' => $text($c['title_ar'] ?? '', 300),
        'body_ar' => $text($c['body_ar'] ?? '', 20000),
        'split' => !empty($c['split']),
    ];
}

/** The standard clauses of a company, in order (all, or only the ones switched on). Seeded the first time. */
function acl_standard(PDO $conn, int $companyId, bool $activeOnly = true): array
{
    acl_ensure_tables($conn);
    $count = $conn->prepare('SELECT COUNT(*) FROM ars_contract_clauses WHERE company_id = ?');
    $count->execute([$companyId]);
    if ((int)$count->fetchColumn() === 0) {
        $ins = $conn->prepare('INSERT IGNORE INTO ars_contract_clauses (company_id, sort_order, ckey, title_en, body_en, title_ar, body_ar, split)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach (acl_seed() as $i => $c) {
            $ins->execute([$companyId, ($i + 1) * 10, $c['ckey'], $c['title_en'], $c['body_en'], $c['title_ar'], $c['body_ar'], $c['split'] ? 1 : 0]);
        }
    }
    $st = $conn->prepare('SELECT * FROM ars_contract_clauses WHERE company_id = ?' . ($activeOnly ? ' AND is_active = 1' : '')
        . " ORDER BY ckey = 'intro' DESC, sort_order, id");
    $st->execute([$companyId]);
    return array_map(fn($r) => acl_clean($r) + ['id' => (int)$r['id'], 'is_active' => (int)$r['is_active'],
        'updated_by' => $r['updated_by'], 'updated_at' => $r['updated_at']], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** ckey => standard clause (all of them, so a clause switched off still counts as standard). */
function acl_standard_by_key(PDO $conn, int $companyId): array
{
    $out = [];
    foreach (acl_standard($conn, $companyId, false) as $c) {
        $out[$c['ckey']] = $c;
    }
    return $out;
}

/** A contract's clauses: its own copy, or the standard ones it still follows. */
function acl_contract_clauses(PDO $conn, int $companyId, ?array $contract): array
{
    acl_ensure_tables($conn);
    $own = $contract && !empty($contract['clauses']) ? json_decode((string)$contract['clauses'], true) : null;
    if (is_array($own)) {
        return array_map('acl_clean', $own);
    }
    return array_map(fn($c) => array_intersect_key($c, array_flip(['ckey', 'title_en', 'body_en', 'title_ar', 'body_ar', 'split'])),
        acl_standard($conn, $companyId, true));
}

/** 'added' (not a standard clause), 'changed' (differs from the standard wording) or ''. */
function acl_status(array $c, array $stdByKey): string
{
    $s = $stdByKey[$c['ckey']] ?? null;
    if (!$s) {
        return 'added';
    }
    foreach (['title_en', 'body_en', 'title_ar', 'body_ar'] as $k) {
        if ($c[$k] !== $s[$k]) {
            return 'changed';
        }
    }
    return '';
}

/** The clause rows for the template: ['intro' => rows, 'body' => rows]. $mark: a yellow bar on changed clauses (draft preview only). */
function acl_render(array $clauses, array $stdByKey, bool $mark): array
{
    $e = fn($s) => htmlspecialchars((string)$s, ENT_NOQUOTES, 'UTF-8'); // element text only
    $paras = fn($s) => implode('', array_map(fn($l) => '<div class="cp">' . $e($l) . '</div>', $s === '' ? [] : explode("\n", $s)));
    $out = ['intro' => '', 'body' => ''];
    foreach ($clauses as $c) {
        $intro = $c['ckey'] === 'intro';
        $cls = 'r' . ($intro ? ' intro' : '');
        $bar = $mark && acl_status($c, $stdByKey) !== '' ? ' style="border-left:4px solid #ffc107; padding-left:6px;"' : '';
        $head = fn($t) => $t !== '' ? '<div class="ch">' . $e($t) . '</div>' : '';
        $en = $c['body_en'] === '' ? [] : explode("\n", $c['body_en']);
        $ar = $c['body_ar'] === '' ? [] : explode("\n", $c['body_ar']);
        $row = fn($rowCls, $enHtml, $arHtml) => '<tr class="' . $rowCls . '"><td class="en"' . $bar . '>' . $enHtml . '</td><td class="ar" dir="rtl">' . $arHtml . '</td></tr>' . "\n";
        $html = '';
        if ($c['split'] && count($en) === count($ar) && count($en) > 0) {
            // The title on its own row, then one row a paragraph pair, so the PDF can break between them.
            if ($c['title_en'] . $c['title_ar'] !== '') {
                $html .= $row($cls, $head($c['title_en']), $head($c['title_ar']));
            }
            foreach ($en as $i => $line) {
                $html .= $row($intro ? $cls : $cls . ' sub', '<div class="cp">' . $e($line) . '</div>', '<div class="cp">' . $e($ar[$i]) . '</div>');
            }
        } else {
            $html .= $row($cls, $head($c['title_en']) . $paras($c['body_en']), $head($c['title_ar']) . $paras($c['body_ar']));
        }
        $out[$intro ? 'intro' : 'body'] .= $html;
    }
    return $out;
}

/** The contract template with the clauses put in (fields still to fill with arc_fill). */
function acl_template_with_clauses(string $template, array $clauses, array $stdByKey, bool $mark): string
{
    $rows = acl_render($clauses, $stdByKey, $mark);
    return str_replace(['{{CLAUSES_INTRO}}', '{{CLAUSES}}'], [$rows['intro'], $rows['body']], $template);
}

/** A draft contract of the company, or an error. */
function acl_draft(PDO $conn, int $companyId, int $contractId): array
{
    $st = $conn->prepare('SELECT * FROM ars_rental_contracts WHERE id = ? AND company_id = ?');
    $st->execute([$contractId, $companyId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) {
        throw new RuntimeException('Contract not found.');
    }
    if ($c['status'] !== 'draft') {
        throw new RuntimeException('The clauses of a final or cancelled contract cannot be changed.');
    }
    return $c;
}

function acl_save_own(PDO $conn, int $contractId, ?array $clauses): void
{
    $conn->prepare("UPDATE ars_rental_contracts SET clauses = ? WHERE id = ? AND status = 'draft'")
        ->execute([$clauses === null ? null : json_encode(array_values($clauses), JSON_UNESCAPED_UNICODE), $contractId]);
}

function acl_log(PDO $conn, int $contractId, ?string $ckey, string $title, string $action, ?int $userId): void
{
    $conn->prepare('INSERT INTO ars_contract_clause_log (contract_id, ckey, title, action, user_id) VALUES (?, ?, ?, ?, ?)')
        ->execute([$contractId, $ckey, mb_substr($title, 0, 300), $action, $userId]);
}

/** What was done to a contract's clauses, newest first: [['title', 'action', 'by', 'at']]. */
function acl_history(PDO $conn, int $contractId): array
{
    acl_ensure_tables($conn);
    $st = $conn->prepare("SELECT l.title, l.action, l.created_at AS at, COALESCE(NULLIF(u.fullname, ''), u.username) AS `by`
        FROM ars_contract_clause_log l LEFT JOIN user u ON u.id = l.user_id WHERE l.contract_id = ? ORDER BY l.id DESC LIMIT 200");
    $st->execute([$contractId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** A clause's name for lists and the log: its English title, else the start of its text. */
function acl_name(array $c): string
{
    if ($c['ckey'] === 'intro') {
        return 'Opening lines';
    }
    $t = $c['title_en'] !== '' ? $c['title_en'] : ($c['title_ar'] !== '' ? $c['title_ar'] : $c['body_en']);
    return mb_strlen($t) > 70 ? mb_substr($t, 0, 68) . '…' : ($t !== '' ? $t : '(empty clause)');
}

/**
 * A change to one draft contract's clauses. $do: save (ckey + fields; ckey 'new' adds one), remove, reset (to the standard
 * wording), add_std (puts a standard clause back), up, down, reset_all (follow the standard clauses again).
 * Returns the ckey the popup should show next.
 */
function acl_contract_change(PDO $conn, int $companyId, int $contractId, string $do, string $ckey, array $fields, ?int $userId): string
{
    acl_ensure_tables($conn);
    $contract = acl_draft($conn, $companyId, $contractId);
    $std = acl_standard_by_key($conn, $companyId);
    if ($do === 'reset_all') {
        acl_save_own($conn, $contractId, null);
        acl_log($conn, $contractId, null, 'All clauses', 'reset_all', $userId);
        return 'intro';
    }
    $list = acl_contract_clauses($conn, $companyId, $contract);
    $at = null;
    foreach ($list as $i => $c) {
        if ($c['ckey'] === $ckey) {
            $at = $i;
        }
    }
    $name = $at !== null ? acl_name($list[$at]) : '';
    switch ($do) {
        case 'save':
            $new = acl_clean(['ckey' => $ckey === 'new' ? 'x' . bin2hex(random_bytes(4)) : $ckey] + $fields
                + ['split' => $at !== null ? $list[$at]['split'] : false]);
            if ($new['title_en'] . $new['body_en'] . $new['title_ar'] . $new['body_ar'] === '') {
                throw new RuntimeException('The clause is empty: type its English and Arabic text.');
            }
            if ($ckey === 'new') {
                $list[] = $new;
                acl_log($conn, $contractId, $new['ckey'], acl_name($new), 'added', $userId);
                $ckey = $new['ckey'];
            } elseif ($at === null) {
                throw new RuntimeException('That clause is no longer in this contract.');
            } else {
                $list[$at] = $new;
                acl_log($conn, $contractId, $ckey, acl_name($new), 'edited', $userId);
            }
            break;
        case 'remove':
            if ($at === null || $ckey === 'intro') {
                throw new RuntimeException('That clause cannot be removed.');
            }
            array_splice($list, $at, 1);
            acl_log($conn, $contractId, $ckey, $name, 'removed', $userId);
            $ckey = $list[max(0, $at - 1)]['ckey'] ?? 'intro';
            break;
        case 'reset':
            if ($at === null || !isset($std[$ckey])) {
                throw new RuntimeException('That clause has no standard wording to go back to.');
            }
            $list[$at] = array_intersect_key($std[$ckey], $list[$at]);
            acl_log($conn, $contractId, $ckey, $name, 'reset', $userId);
            break;
        case 'add_std':
            if ($at !== null || !isset($std[$ckey])) {
                throw new RuntimeException('That clause is already in this contract.');
            }
            // Back where it stands in the standard order.
            $order = array_keys($std);
            $pos = count($list);
            foreach ($list as $i => $c) {
                $ci = array_search($c['ckey'], $order, true);
                if ($ci !== false && $ci > array_search($ckey, $order, true)) {
                    $pos = $i;
                    break;
                }
            }
            array_splice($list, $pos, 0, [array_intersect_key($std[$ckey], array_flip(['ckey', 'title_en', 'body_en', 'title_ar', 'body_ar', 'split']))]);
            acl_log($conn, $contractId, $ckey, acl_name($std[$ckey]), 'added back', $userId);
            break;
        case 'up':
        case 'down':
            $to = $at === null ? null : ($do === 'up' ? $at - 1 : $at + 1);
            if ($at === null || $ckey === 'intro' || $to < 1 || $to >= count($list)) {
                return $ckey; // already first / last
            }
            [$list[$at], $list[$to]] = [$list[$to], $list[$at]];
            acl_log($conn, $contractId, $ckey, $name, 'moved ' . $do, $userId);
            break;
        default:
            throw new RuntimeException('Unknown clause action.');
    }
    acl_save_own($conn, $contractId, $list);
    return $ckey;
}

/** On confirming: the contract keeps the clauses it has (its own copy, or the standard ones as they are now). */
function acl_freeze(PDO $conn, int $companyId, array $contract): void
{
    acl_ensure_tables($conn);
    if (empty($contract['clauses'])) {
        acl_save_own($conn, (int)$contract['id'], acl_contract_clauses($conn, $companyId, null));
    }
}

/**
 * A change to the standard clauses (Owner / Admin). $do: save (ckey 'new' adds one), toggle (on / off), up, down.
 * Returns the ckey to show next.
 */
function acl_standard_change(PDO $conn, int $companyId, string $do, string $ckey, array $fields, ?int $userId): string
{
    $all = acl_standard($conn, $companyId, false);
    $at = null;
    foreach ($all as $i => $c) {
        if ($c['ckey'] === $ckey) {
            $at = $i;
        }
    }
    if ($do === 'save') {
        $new = acl_clean(['ckey' => $ckey === 'new' ? 's' . bin2hex(random_bytes(4)) : $ckey] + $fields
            + ['split' => $at !== null ? $all[$at]['split'] : false]);
        if ($new['title_en'] . $new['body_en'] . $new['title_ar'] . $new['body_ar'] === '') {
            throw new RuntimeException('The clause is empty: type its English and Arabic text.');
        }
        if ($ckey === 'new') {
            $st =$conn->prepare('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM ars_contract_clauses WHERE company_id = ?');
            $st->execute([$companyId]);
            $conn->prepare('INSERT INTO ars_contract_clauses (company_id, sort_order, ckey, title_en, body_en, title_ar, body_ar, split, updated_by, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, NOW())')
                ->execute([$companyId, (int)$st->fetchColumn(), $new['ckey'], $new['title_en'], $new['body_en'], $new['title_ar'], $new['body_ar'], $userId]);
            return $new['ckey'];
        }
        if ($at === null) {
            throw new RuntimeException('That clause is not there any more.');
        }
        $conn->prepare('UPDATE ars_contract_clauses SET title_en = ?, body_en = ?, title_ar = ?, body_ar = ?, updated_by = ?, updated_at = NOW()
            WHERE company_id = ? AND ckey = ?')
            ->execute([$new['title_en'], $new['body_en'], $new['title_ar'], $new['body_ar'], $userId, $companyId, $ckey]);
        return $ckey;
    }
    if ($at === null || $ckey === 'intro') {
        throw new RuntimeException($ckey === 'intro' ? 'The opening lines are always in the contract.' : 'That clause is not there any more.');
    }
    if ($do === 'toggle') {
        $conn->prepare('UPDATE ars_contract_clauses SET is_active = 1 - is_active, updated_by = ?, updated_at = NOW() WHERE company_id = ? AND ckey = ?')
            ->execute([$userId, $companyId, $ckey]);
        return $ckey;
    }
    if ($do === 'up' || $do === 'down') {
        $to = $do === 'up' ? $at - 1 : $at + 1;
        if ($to < 1 || $to >= count($all)) {
            return $ckey;
        }
        // Number them again in the new order (10, 20, …).
        [$all[$at], $all[$to]] = [$all[$to], $all[$at]];
        $upd = $conn->prepare('UPDATE ars_contract_clauses SET sort_order = ? WHERE company_id = ? AND ckey = ?');
        foreach ($all as $i => $c) {
            $upd->execute([($i + 1) * 10, $companyId, $c['ckey']]);
        }
        return $ckey;
    }
    throw new RuntimeException('Unknown clause action.');
}
