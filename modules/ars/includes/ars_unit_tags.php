<?php
/**
 * Two tags the office sets per unit: listed on Airbnb, and has a DET holiday-home permit.
 * Shown on the ARS calendar. Airbnb starts from the Airbnb sync's own unit links until someone saves.
 */

function ars_unit_tags_ensure(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_unit_tags (
        company_id INT NOT NULL,
        unit_id INT NOT NULL,
        listed_airbnb TINYINT(1) NOT NULL DEFAULT 0,
        det_permit TINYINT(1) NOT NULL DEFAULT 0,
        det_permit_no VARCHAR(60) NOT NULL DEFAULT '',
        updated_by INT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (company_id, unit_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** @return array<int,array{airbnb:bool,det:bool,permit_no:string,saved:bool}> unit id => tags */
function ars_unit_tags_map(PDO $conn, int $companyId): array
{
    ars_unit_tags_ensure($conn);
    $out = [];
    $st = $conn->prepare('SELECT unit_id, listed_airbnb, det_permit, det_permit_no FROM ars_unit_tags WHERE company_id = ?');
    $st->execute([$companyId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['unit_id']] = ['airbnb' => (bool)$r['listed_airbnb'], 'det' => (bool)$r['det_permit'],
            'permit_no' => (string)$r['det_permit_no'], 'saved' => true];
    }
    // Not saved yet: Airbnb comes from the sync's listing links.
    try {
        $ls = $conn->prepare("SELECT DISTINCT unit_id FROM ars_channel_listings WHERE company_id = ? AND channel = 'airbnb' AND unit_id IS NOT NULL");
        $ls->execute([$companyId]);
        foreach ($ls->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            if (!isset($out[(int)$uid])) {
                $out[(int)$uid] = ['airbnb' => true, 'det' => false, 'permit_no' => '', 'saved' => false];
            }
        }
    } catch (Throwable $e) {
        // the Airbnb sync tables may not exist yet: no default
    }
    return $out;
}

/**
 * Saves the tags for the given units (only units of this company's short-term list are accepted).
 *
 * @param list<int> $allowedUnitIds
 * @param array<int,array{airbnb:bool,det:bool,permit_no:string}> $rows
 */
function ars_unit_tags_save(PDO $conn, int $companyId, array $allowedUnitIds, array $rows, ?int $userId): int
{
    ars_unit_tags_ensure($conn);
    $allowed = array_flip($allowedUnitIds);
    $st = $conn->prepare('INSERT INTO ars_unit_tags (company_id, unit_id, listed_airbnb, det_permit, det_permit_no, updated_by)
        VALUES (?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE listed_airbnb = VALUES(listed_airbnb), det_permit = VALUES(det_permit),
        det_permit_no = VALUES(det_permit_no), updated_by = VALUES(updated_by)');
    $n = 0;
    foreach ($rows as $uid => $r) {
        $uid = (int)$uid;
        if (!isset($allowed[$uid])) {
            continue;
        }
        $permit = mb_substr(trim((string)($r['permit_no'] ?? '')), 0, 60);
        $st->execute([$companyId, $uid, !empty($r['airbnb']) ? 1 : 0, !empty($r['det']) ? 1 : 0, $permit, $userId]);
        $n++;
    }
    return $n;
}
