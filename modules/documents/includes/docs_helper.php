<?php
/**
 * Documents — one place to find every document saifsys already keeps.
 *
 * This module has no tables of its own. It reads the stores that already exist and,
 * when a document is added here, saves it into the store for that kind, so the old
 * screens (HR, Real Estate) still show it:
 *
 *   emp  employee_documents     (HR → Documents, employee profile)     files: uploads/docs/<code>/
 *   co   hr_company_documents   (HR → Company Documents)               files: uploads/company_docs/<company>/
 *   re   re_documents           (Real Estate: lease, tenant, unit, building, maintenance)
 *                                                                       files: uploads/realestate/<type>/<id>/
 *   ven  re_vendor_documents    (Real Estate vendors)       read only here
 *   sup  co_supplier_documents  (Construction suppliers)    read only here
 *
 * Files are only ever opened through file.php (login, role tick, company check, file kept
 * inside uploads/, Content-Type from our own extension list).
 */

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once dirname(__DIR__, 3) . '/includes/auth.php';
require_once dirname(__DIR__, 3) . '/includes/db_connect.php';
require_once dirname(__DIR__, 3) . '/includes/branding.php';
require_once dirname(__DIR__, 3) . '/includes/company_helper.php';
require_once dirname(__DIR__, 3) . '/includes/module_access.php';
require_once dirname(__DIR__, 3) . '/includes/rbac_department.php';
require_once dirname(__DIR__, 3) . '/includes/url_helper.php';
require_once dirname(__DIR__, 3) . '/hr/includes/hr_document_file_helper.php';
require_once dirname(__DIR__, 3) . '/hr/includes/hr_company_documents.php';

// Expiry is about Dubai days; live PHP runs in UTC.
date_default_timezone_set('Asia/Dubai');

/** A document expiring within this many days is "expiring soon". */
const DOCS_SOON_DAYS = 30;
/** Largest file accepted on Add. */
const DOCS_MAX_BYTES = 10 * 1024 * 1024;
const DOCS_PER_PAGE = 50;

if (!function_exists('h')) {
    function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

function docs_require_access(PDO $conn): void
{
    require_login();
    require_department_access(MODULE_DOCUMENTS, DEPT_DOCUMENTS, $conn);
}

function docs_base(): string
{
    return get_application_web_root() . '/modules/documents';
}

/** What a document is about. Order = order of the filter chips. */
function docs_kinds(): array
{
    return [
        'employee' => ['label' => 'Employees', 'one' => 'Employee', 'icon' => 'user'],
        'company'  => ['label' => 'Companies', 'one' => 'Company', 'icon' => 'building-2'],
        'building' => ['label' => 'Buildings & units', 'one' => 'Building', 'icon' => 'home'],
        'lease'    => ['label' => 'Leases / contracts', 'one' => 'Lease', 'icon' => 'file-signature'],
        'tenant'   => ['label' => 'Tenants', 'one' => 'Tenant', 'icon' => 'users'],
        'supplier' => ['label' => 'Suppliers & vendors', 'one' => 'Supplier', 'icon' => 'truck'],
        'other'    => ['label' => 'Other', 'one' => 'Other', 'icon' => 'folder'],
    ];
}

/* ───────────── Who may see which company ───────────── */

function docs_is_owner_admin(PDO $conn): bool
{
    return has_role('Owner', $conn) || has_role('Admin', $conn);
}

/** [id => name] of the companies this user may see documents of. */
function docs_companies(PDO $conn): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $rows = docs_is_owner_admin($conn)
        ? get_all_companies($conn, false)
        : get_user_companies($conn, (int)current_user_id());
    $cache = [];
    foreach ($rows as $r) $cache[(int)$r['id']] = (string)$r['name'];
    asort($cache, SORT_NATURAL | SORT_FLAG_CASE);
    return $cache;
}

function docs_can_see_company(PDO $conn, ?int $companyId): bool
{
    if (docs_is_owner_admin($conn)) return true;
    return $companyId !== null && isset(docs_companies($conn)[$companyId]);
}

/** "IN (1,2,3)" for the user's companies; "IN (0)" when none. Ints only, safe to inline. */
function docs_company_in(PDO $conn): string
{
    $ids = array_keys(docs_companies($conn));
    return 'IN (' . ($ids ? implode(',', array_map('intval', $ids)) : '0') . ')';
}

/* ───────────── Dates ───────────── */

function docs_clean_date(?string $d): ?string
{
    $d = trim((string)$d);
    if ($d === '' || $d === '0000-00-00') return null;
    $dt = DateTime::createFromFormat('!Y-m-d', substr($d, 0, 10));
    return $dt ? $dt->format('Y-m-d') : null;
}

function docs_date(?string $d): string
{
    $d = docs_clean_date($d);
    return $d ? date('j M Y', strtotime($d)) : '—';
}

/** 'expired' | 'soon' | 'ok' | 'none', and days left (negative = days ago). */
function docs_expiry_state(?string $expiry): array
{
    $d = docs_clean_date($expiry);
    if (!$d) return ['none', null];
    $days = (int)floor((strtotime($d) - strtotime(date('Y-m-d'))) / 86400);
    if ($days < 0) return ['expired', $days];
    if ($days <= DOCS_SOON_DAYS) return ['soon', $days];
    return ['ok', $days];
}

/* ───────────── Reading every store ───────────── */

/**
 * Every document the user may see, as one list of plain rows:
 * src, id, kind, title, number, owner, owner_sub, company_id, company, issued, expiry,
 * added, has_file, file_name, page (the screen it came from), page_label, notes, left.
 */
function docs_all(PDO $conn): array
{
    $in = docs_company_in($conn);
    $companies = docs_companies($conn);
    $app = get_application_web_root();
    $out = [];
    $add = function (array $r) use (&$out, $companies) {
        $cid = $r['company_id'] !== null ? (int)$r['company_id'] : null;
        $r['company_id'] = $cid;
        $r['company'] = $cid !== null ? ($companies[$cid] ?? ('Company #' . $cid)) : '';
        $r['has_file'] = trim((string)$r['file']) !== '';
        unset($r['file']);
        $out[] = $r;
    };

    // Employees (HR). Company = the employee's company.
    try {
        $leftList = "'resigned','terminated','not_renewed','inactive'";
        $sql = "SELECT d.id, COALESCE(dt.name, NULLIF(d.doc_type,''), 'Document') AS title, d.doc_number,
                       d.issued_at, d.expires_at, d.created_at, d.file_path, d.notes,
                       e.id AS emp_id, e.full_name, e.employee_code, e.status AS emp_status,
                       COALESCE(e.company_id, d.company_id) AS company_id
                FROM employee_documents d
                JOIN employees e ON e.id = d.employee_id
                LEFT JOIN document_types dt ON dt.id = d.doc_type_id
                WHERE COALESCE(e.company_id, d.company_id) $in";
        foreach ($conn->query($sql) as $r) {
            $left = in_array(strtolower((string)$r['emp_status']), ['resigned', 'terminated', 'not_renewed', 'inactive'], true);
            $add([
                'src' => 'emp', 'id' => (int)$r['id'], 'kind' => 'employee',
                'title' => $r['title'], 'number' => (string)$r['doc_number'],
                'owner' => trim((string)$r['full_name']) ?: ('Employee #' . $r['emp_id']),
                'owner_sub' => (string)$r['employee_code'],
                'company_id' => $r['company_id'], 'issued' => $r['issued_at'], 'expiry' => $r['expires_at'],
                'added' => $r['created_at'], 'file' => $r['file_path'], 'file_name' => basename((string)$r['file_path']),
                'page' => $app . '/hr/employee_view.php?id=' . (int)$r['emp_id'], 'page_label' => 'Employee profile',
                'notes' => (string)$r['notes'], 'left' => $left,
            ]);
        }
    } catch (Throwable $e) { error_log('docs_all emp: ' . $e->getMessage()); }

    // Companies (HR company documents).
    try {
        $sql = "SELECT id, company_id, doc_type, title, doc_number, issue_date, expiry_date, created_at,
                       file_path, file_name, notes, issuing_authority
                FROM hr_company_documents WHERE status = 'active' AND company_id $in";
        foreach ($conn->query($sql) as $r) {
            $t = trim((string)$r['title']);
            $label = hr_company_document_type_label((string)$r['doc_type']);
            $add([
                'src' => 'co', 'id' => (int)$r['id'], 'kind' => 'company',
                'title' => $t !== '' ? $t : $label, 'number' => (string)$r['doc_number'],
                'owner' => '', 'owner_sub' => (string)$r['issuing_authority'],
                'company_id' => $r['company_id'], 'issued' => $r['issue_date'], 'expiry' => $r['expiry_date'],
                'added' => $r['created_at'], 'file' => $r['file_path'], 'file_name' => (string)$r['file_name'],
                'page' => $app . '/hr/company_documents.php', 'page_label' => 'HR company documents',
                'notes' => (string)$r['notes'], 'left' => false,
            ]);
        }
    } catch (Throwable $e) { error_log('docs_all co: ' . $e->getMessage()); }

    // Real Estate documents: leases, tenants, units, buildings, maintenance.
    try {
        $sql = "SELECT d.id, d.company_id, d.document_name, d.document_number, d.related_type, d.related_id,
                       d.issue_date, d.expiry_date, d.created_at, d.file_path, d.file_name, d.notes,
                       t.document_type_name,
                       l.lease_number, lu.unit_number AS l_unit, lb.name AS l_building,
                       COALESCE(NULLIF(lt.company_name,''), TRIM(CONCAT(COALESCE(lt.first_name,''),' ',COALESCE(lt.last_name,'')))) AS l_tenant,
                       COALESCE(NULLIF(tt.company_name,''), TRIM(CONCAT(COALESCE(tt.first_name,''),' ',COALESCE(tt.last_name,'')))) AS t_name,
                       uu.unit_number AS u_unit, ub.name AS u_building,
                       bb.name AS b_name
                FROM re_documents d
                LEFT JOIN re_document_types t ON t.id = d.document_type_id
                LEFT JOIN re_leases l ON d.related_type = 'lease' AND l.id = d.related_id
                LEFT JOIN re_units lu ON lu.id = l.unit_id
                LEFT JOIN re_buildings lb ON lb.id = lu.building_id
                LEFT JOIN re_tenants lt ON lt.id = l.tenant_id
                LEFT JOIN re_tenants tt ON d.related_type = 'tenant' AND tt.id = d.related_id
                LEFT JOIN re_units uu ON d.related_type = 'unit' AND uu.id = d.related_id
                LEFT JOIN re_buildings ub ON ub.id = uu.building_id
                LEFT JOIN re_buildings bb ON d.related_type = 'building' AND bb.id = d.related_id
                WHERE d.status <> 'deleted' AND d.company_id $in";
        foreach ($conn->query($sql) as $r) {
            $rid = (int)$r['related_id'];
            $title = trim((string)$r['document_type_name']) ?: (trim((string)$r['document_name']) ?: 'Document');
            switch ($r['related_type']) {
                case 'lease':
                    $kind = 'lease';
                    $owner = trim(($r['l_building'] ?? '') . ' ' . ($r['l_unit'] ? '· Unit ' . $r['l_unit'] : '')) ?: ('Lease #' . $rid);
                    $sub = trim(($r['lease_number'] ? $r['lease_number'] . ' · ' : '') . ($r['l_tenant'] ?? ''), ' ·');
                    $page = $app . '/modules/realestate/lease_view.php?id=' . $rid; $pl = 'Lease';
                    break;
                case 'tenant':
                    $kind = 'tenant';
                    $owner = trim((string)$r['t_name']) ?: ('Tenant #' . $rid); $sub = '';
                    $page = $app . '/modules/realestate/tenant_view.php?id=' . $rid; $pl = 'Tenant';
                    break;
                case 'unit':
                    $kind = 'building';
                    $owner = trim(($r['u_building'] ?? '') . ' · Unit ' . ($r['u_unit'] ?? $rid), ' ·'); $sub = 'Unit';
                    $page = $app . '/modules/realestate/unit_view.php?id=' . $rid; $pl = 'Unit';
                    break;
                case 'building':
                    $kind = 'building';
                    $owner = trim((string)$r['b_name']) ?: ('Building #' . $rid); $sub = 'Building';
                    $page = $app . '/modules/realestate/building_view.php?id=' . $rid; $pl = 'Building';
                    break;
                default:
                    $kind = 'other';
                    $owner = ucfirst((string)$r['related_type']) . ' #' . $rid; $sub = '';
                    $page = $app . '/modules/realestate/documents_view.php?id=' . (int)$r['id']; $pl = 'Real Estate document';
            }
            $add([
                'src' => 're', 'id' => (int)$r['id'], 'kind' => $kind,
                'title' => $title, 'number' => (string)$r['document_number'],
                'owner' => $owner, 'owner_sub' => $sub,
                'company_id' => $r['company_id'], 'issued' => $r['issue_date'], 'expiry' => $r['expiry_date'],
                'added' => $r['created_at'], 'file' => $r['file_path'], 'file_name' => (string)$r['file_name'],
                'page' => $page, 'page_label' => $pl, 'notes' => (string)$r['notes'], 'left' => false,
            ]);
        }
    } catch (Throwable $e) { error_log('docs_all re: ' . $e->getMessage()); }

    // Real Estate vendors.
    try {
        $sql = "SELECT d.id, d.company_id, d.document_type, d.document_name, d.expiry_date, d.uploaded_at,
                       d.file_path, d.file_name, d.notes, v.vendor_name
                FROM re_vendor_documents d LEFT JOIN re_vendors v ON v.id = d.vendor_id
                WHERE d.company_id $in";
        foreach ($conn->query($sql) as $r) {
            $add([
                'src' => 'ven', 'id' => (int)$r['id'], 'kind' => 'supplier',
                'title' => trim((string)$r['document_name']) ?: ucfirst((string)$r['document_type']),
                'number' => '', 'owner' => trim((string)$r['vendor_name']) ?: 'Vendor', 'owner_sub' => 'Vendor · ' . ucfirst((string)$r['document_type']),
                'company_id' => $r['company_id'], 'issued' => null, 'expiry' => $r['expiry_date'],
                'added' => $r['uploaded_at'], 'file' => $r['file_path'], 'file_name' => (string)$r['file_name'],
                'page' => '', 'page_label' => '', 'notes' => (string)$r['notes'], 'left' => false,
            ]);
        }
    } catch (Throwable $e) { error_log('docs_all ven: ' . $e->getMessage()); }

    // Construction suppliers.
    try {
        $sql = "SELECT d.id, d.company_id, d.doc_type, d.title, d.uploaded_at, d.file_path, d.notes, s.supplier_name
                FROM co_supplier_documents d LEFT JOIN co_suppliers s ON s.id = d.supplier_id
                WHERE d.company_id $in";
        foreach ($conn->query($sql) as $r) {
            $add([
                'src' => 'sup', 'id' => (int)$r['id'], 'kind' => 'supplier',
                'title' => trim((string)$r['title']) ?: ucfirst((string)$r['doc_type']),
                'number' => '', 'owner' => trim((string)$r['supplier_name']) ?: 'Supplier', 'owner_sub' => 'Supplier · ' . ucfirst((string)$r['doc_type']),
                'company_id' => $r['company_id'], 'issued' => null, 'expiry' => null,
                'added' => $r['uploaded_at'], 'file' => $r['file_path'], 'file_name' => basename((string)$r['file_path']),
                'page' => '', 'page_label' => '', 'notes' => (string)$r['notes'], 'left' => false,
            ]);
        }
    } catch (Throwable $e) { error_log('docs_all sup: ' . $e->getMessage()); }

    foreach ($out as &$r) {
        [$r['state'], $r['days']] = docs_expiry_state($r['expiry']);
    }
    unset($r);
    return $out;
}

/** Filter by kind / company / state / words. Every word must match somewhere. */
function docs_filter(array $rows, string $kind, int $companyId, string $state, string $q): array
{
    $words = preg_split('/\s+/', mb_strtolower(trim($q)), -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_filter($rows, function ($r) use ($kind, $companyId, $state, $words) {
        if ($kind !== '' && $r['kind'] !== $kind) return false;
        if ($companyId > 0 && $r['company_id'] !== $companyId) return false;
        if ($state === 'attention' && !in_array($r['state'], ['expired', 'soon'], true)) return false;
        if ($state === 'expired' && $r['state'] !== 'expired') return false;
        if ($state === 'soon' && $r['state'] !== 'soon') return false;
        if ($state === 'nofile' && $r['has_file']) return false;
        if ($words) {
            $hay = mb_strtolower(implode(' ', [$r['title'], $r['number'], $r['owner'], $r['owner_sub'], $r['company'], $r['file_name'], $r['notes']]));
            foreach ($words as $w) if (mb_strpos($hay, $w) === false) return false;
        }
        return true;
    }));
}

/** Expired first (most overdue first), then expiring soon (soonest first), then newest added. */
function docs_sort(array &$rows): void
{
    $rank = ['expired' => 0, 'soon' => 1, 'ok' => 2, 'none' => 2];
    usort($rows, function ($a, $b) use ($rank) {
        $ra = $rank[$a['state']]; $rb = $rank[$b['state']];
        if ($ra !== $rb) return $ra <=> $rb;
        if ($ra < 2) return $a['days'] <=> $b['days'];
        return strcmp((string)$b['added'], (string)$a['added']);
    });
}

function docs_file_url(array $r, bool $download = false): string
{
    return docs_base() . '/file.php?src=' . rawurlencode($r['src']) . '&id=' . (int)$r['id'] . ($download ? '&mode=download' : '');
}

/* ───────────── One document's file ───────────── */

/** The stored path and company of one document, or null when it is not there / not allowed. */
function docs_find_file(PDO $conn, string $src, int $id): ?array
{
    $queries = [
        'emp' => "SELECT d.file_path, '' AS file_name, COALESCE(e.company_id, d.company_id) AS company_id
                  FROM employee_documents d JOIN employees e ON e.id = d.employee_id WHERE d.id = ?",
        'co'  => "SELECT file_path, file_name, company_id FROM hr_company_documents WHERE id = ?",
        're'  => "SELECT file_path, file_name, company_id FROM re_documents WHERE id = ? AND status <> 'deleted'",
        'ven' => "SELECT file_path, file_name, company_id FROM re_vendor_documents WHERE id = ?",
        'sup' => "SELECT file_path, '' AS file_name, company_id FROM co_supplier_documents WHERE id = ?",
    ];
    if (!isset($queries[$src]) || $id <= 0) return null;
    $st = $conn->prepare($queries[$src]);
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || trim((string)$row['file_path']) === '') return null;
    $cid = $row['company_id'] !== null ? (int)$row['company_id'] : null;
    if (!docs_can_see_company($conn, $cid)) return null;

    $root = dirname(__DIR__, 3);
    $stored = (string)$row['file_path'];
    $rel = $src === 'emp' ? hr_document_file_relative_path($stored) : ltrim(str_replace('\\', '/', $stored), '/');
    if (preg_match('#^https?://#i', $rel)) return null;
    $uploads = realpath($root . '/uploads');
    foreach ([$root . '/' . $rel, $root . '/modules/realestate/' . $rel] as $cand) {
        $real = realpath($cand);
        if ($real && $uploads && is_file($real) && strpos($real, $uploads . DIRECTORY_SEPARATOR) === 0) {
            $name = trim((string)$row['file_name']) ?: basename($real);
            return ['path' => $real, 'name' => $name];
        }
    }
    return ['path' => null, 'name' => basename($rel)];
}

/** Content-Type for showing a file in the browser, from its extension; null = download only. */
function docs_inline_mime(string $fileName): ?string
{
    static $safe = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp',
    ];
    return $safe[strtolower(pathinfo($fileName, PATHINFO_EXTENSION))] ?? null;
}

/* ───────────── Adding a document ───────────── */

/** Things a document can be added to, for the picker. Returns [['id','label','sub','company_id']]. */
function docs_lookup(PDO $conn, string $for, string $q, int $companyId = 0): array
{
    $in = docs_company_in($conn);
    $cFilter = $companyId > 0 ? ' AND x.company_id = ' . (int)$companyId : '';
    $tenantName = "COALESCE(NULLIF(t.company_name,''), TRIM(CONCAT(COALESCE(t.first_name,''),' ',COALESCE(t.last_name,''))))";
    // Per kind: the query, and the fields a typed word may match. Every word must match one of them.
    switch ($for) {
        case 'employee':
            $sql = "SELECT x.id, x.full_name AS label, CONCAT(COALESCE(x.employee_code,''), ' · ', COALESCE(x.position_title,'')) AS sub, x.company_id
                    FROM employees x WHERE x.company_id $in $cFilter %s
                    ORDER BY (x.status IN ('resigned','terminated','not_renewed','inactive')), x.full_name LIMIT 30";
            $fields = ['x.full_name', 'x.employee_code', 'x.position_title'];
            break;
        case 'building':
            $sql = "SELECT x.id, x.name AS label, COALESCE(x.address,'') AS sub, x.company_id
                    FROM re_buildings x WHERE x.company_id $in $cFilter %s ORDER BY x.name LIMIT 30";
            $fields = ['x.name', 'x.address'];
            break;
        case 'unit':
            $sql = "SELECT x.id, CONCAT(COALESCE(b.name,''), ' · Unit ', x.unit_number) AS label, COALESCE(x.unit_type,'') AS sub, x.company_id
                    FROM re_units x LEFT JOIN re_buildings b ON b.id = x.building_id
                    WHERE x.company_id $in $cFilter %s ORDER BY b.name, x.unit_number LIMIT 30";
            $fields = ['x.unit_number', 'b.name'];
            break;
        case 'lease':
            $sql = "SELECT x.id, CONCAT(COALESCE(b.name,''), ' · Unit ', COALESCE(u.unit_number,'?')) AS label,
                           CONCAT(COALESCE(x.lease_number,''), ' · ', $tenantName, ' · ', x.status) AS sub, x.company_id
                    FROM re_leases x
                    LEFT JOIN re_units u ON u.id = x.unit_id
                    LEFT JOIN re_buildings b ON b.id = u.building_id
                    LEFT JOIN re_tenants t ON t.id = x.tenant_id
                    WHERE x.company_id $in $cFilter %s
                    ORDER BY (x.status IN ('active','renewed')) DESC, x.end_date DESC LIMIT 30";
            $fields = ['x.lease_number', 'u.unit_number', 'b.name', 't.first_name', 't.last_name', 't.company_name'];
            break;
        case 'tenant':
            $sql = "SELECT t.id, $tenantName AS label, CONCAT(COALESCE(t.phone,''), ' ', COALESCE(t.email,'')) AS sub, t.company_id
                    FROM re_tenants t WHERE t.company_id $in " . str_replace('x.', 't.', $cFilter) . " %s
                    ORDER BY label LIMIT 30";
            $fields = ['t.first_name', 't.last_name', 't.company_name', 't.phone', 't.email'];
            break;
        default:
            return [];
    }
    $where = ''; $params = [];
    foreach (array_slice(preg_split('/\s+/', trim($q), -1, PREG_SPLIT_NO_EMPTY), 0, 6) as $w) {
        $or = [];
        foreach ($fields as $f) { $or[] = "$f LIKE ?"; $params[] = '%' . $w . '%'; }
        $where .= ' AND (' . implode(' OR ', $or) . ')';
    }
    $st = $conn->prepare(sprintf($sql, $where));
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['id' => (int)$r['id'], 'label' => trim((string)$r['label'], ' ·'), 'sub' => trim((string)$r['sub'], ' ·'), 'company_id' => (int)$r['company_id']];
    }
    return $out;
}

/** The types offered on Add, per target. Real Estate types are per company. */
function docs_types(PDO $conn, string $for, int $companyId = 0): array
{
    if ($for === 'employee') {
        $rows = $conn->query("SELECT id, name FROM document_types WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) $out[(string)$r['id']] = (string)$r['name'];
        return $out;
    }
    if ($for === 'company') {
        $out = [];
        foreach (hr_company_document_types() as $code => $t) $out[$code] = $t['label'];
        return $out;
    }
    if ($companyId <= 0) return [];
    $st = $conn->prepare("SELECT id, document_type_name FROM re_document_types WHERE company_id = ? AND is_active = 1 ORDER BY display_order, document_type_name");
    $st->execute([$companyId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['id']] = (string)$r['document_type_name'];
    return $out;
}

/**
 * Save one new document into the store for its kind.
 * $in: for, target_id, company_id (for 'company'), type, title, number, issued, expiry, notes.
 * Returns ['ok'=>bool, 'error'=>string, 'src'=>, 'id'=>].
 */
function docs_save(PDO $conn, array $in, array $file): array
{
    $fail = fn(string $m) => ['ok' => false, 'error' => $m];
    $for = (string)($in['for'] ?? '');
    $uid = (int)current_user_id();
    $issued = docs_clean_date($in['issued'] ?? '');
    $expiry = docs_clean_date($in['expiry'] ?? '');
    $number = mb_substr(trim((string)($in['number'] ?? '')), 0, 100);
    $notes = mb_substr(trim((string)($in['notes'] ?? '')), 0, 255);
    $type = trim((string)($in['type'] ?? ''));

    // The file: required here, one place for every kind.
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_NO_FILE || ($file['name'] ?? '') === '') return $fail('Please choose the file.');
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return $fail('The file is too big for the server.');
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) return $fail('The file did not arrive. Please try again.');
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) return $fail('The file is empty.');
    if ($size > DOCS_MAX_BYTES) return $fail('The file is bigger than 10 MB.');
    $orig = (string)$file['name'];
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $allowed = in_array($for, ['employee', 'company'], true) ? ['pdf', 'jpg', 'jpeg', 'png'] : ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx'];
    if (!in_array($ext, $allowed, true)) return $fail('This file type is not allowed. Use ' . strtoupper(implode(', ', $allowed)) . '.');
    $base = preg_replace('/[^A-Za-z0-9_\-]/', '_', pathinfo($orig, PATHINFO_FILENAME)) ?: 'document';
    $base = substr($base, 0, 80);
    $root = dirname(__DIR__, 3);

    $move = function (string $relDir, string $name) use ($root, $file): ?string {
        $dir = $root . '/' . $relDir;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return null;
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) return null;
        // Prove it is there: never report "saved" for a file that was not written.
        return is_file($dir . '/' . $name) ? $relDir . '/' . $name : null;
    };

    if ($for === 'employee') {
        $empId = (int)($in['target_id'] ?? 0);
        $typeId = (int)$type;
        $st = $conn->prepare("SELECT id, employee_code, full_name, company_id FROM employees WHERE id = ?");
        $st->execute([$empId]);
        $emp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$emp || !docs_can_see_company($conn, $emp['company_id'] !== null ? (int)$emp['company_id'] : null)) return $fail('Please pick the employee.');
        $types = docs_types($conn, 'employee');
        if (!isset($types[(string)$typeId])) return $fail('Please pick the document type.');
        require_once $root . '/hr/includes/hr_required_docs.php';
        $expErr = hr_required_docs_expiry_error('', $typeId, (string)$expiry, !empty($in['no_expiry']));
        if ($expErr !== null) return $fail($expErr);
        $code = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string)$emp['employee_code']) ?: 'EMP';
        $rel = $move('uploads/docs/' . $code, $base . '_' . date('Ymd_His') . '.' . $ext);
        if (!$rel) return $fail('The file could not be saved on the server. Nothing was added.');
        $conn->prepare("INSERT INTO employee_documents (employee_id, doc_type, doc_type_id, doc_number, issued_at, expires_at, notes, file_path, uploaded_by, company_id)
                        VALUES (?,?,?,?,?,?,?,?,?,?)")
             ->execute([$empId, mb_substr($types[(string)$typeId], 0, 50), $typeId, $number ?: null, $issued, $expiry, $notes ?: null, $rel, $uid ?: null, $emp['company_id']]);
        $id = (int)$conn->lastInsertId();
        docs_audit_hr('document_uploaded', 'employee_documents', $id,
            'Uploaded document ' . $types[(string)$typeId] . ($number !== '' ? ' #' . $number : '') . ' for ' . $emp['full_name'] . ' (' . $emp['employee_code'] . ') from Documents',
            (int)$emp['company_id'], $uid);
        return ['ok' => true, 'error' => '', 'src' => 'emp', 'id' => $id];
    }

    if ($for === 'company') {
        $cid = (int)($in['company_id'] ?? 0);
        if ($cid <= 0 || !isset(docs_companies($conn)[$cid])) return $fail('Please pick the company.');
        if (!hr_company_document_type_is_valid($type)) return $fail('Please pick the document type.');
        $title = mb_substr(trim((string)($in['title'] ?? '')), 0, 200);
        if ($title === '') $title = hr_company_document_type_label($type);
        $up = hr_company_document_store_upload($file, $cid, $type);
        if (!$up['ok'] || !$up['file_path']) return $fail($up['error'] ?: 'The file could not be saved on the server.');
        $conn->prepare("INSERT INTO hr_company_documents
                          (company_id, doc_type, title, doc_number, issuing_authority, issue_date, expiry_date, notes,
                           file_path, file_name, file_size, mime_type, status, created_by, updated_by)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'active',?,?)")
             ->execute([$cid, $type, $title, $number ?: null, null, $issued, $expiry, $notes ?: null,
                        $up['file_path'], $up['file_name'], $up['file_size'], $up['mime_type'], $uid ?: null, $uid ?: null]);
        $id = (int)$conn->lastInsertId();
        docs_audit_hr('company_document_created', 'hr_company_documents', $id,
            'Added ' . hr_company_document_type_label($type) . ' for ' . docs_companies($conn)[$cid] . ' from Documents', $cid, $uid);
        return ['ok' => true, 'error' => '', 'src' => 'co', 'id' => $id];
    }

    // Real Estate: building, unit, lease, tenant.
    $tables = ['building' => 're_buildings', 'unit' => 're_units', 'lease' => 're_leases', 'tenant' => 're_tenants'];
    if (!isset($tables[$for])) return $fail('Please pick what the document is for.');
    $targetId = (int)($in['target_id'] ?? 0);
    $st = $conn->prepare("SELECT company_id FROM {$tables[$for]} WHERE id = ?");
    $st->execute([$targetId]);
    $cid = $st->fetchColumn();
    if ($cid === false || !docs_can_see_company($conn, (int)$cid)) return $fail('Please pick the ' . strtolower(docs_kinds()[$for === 'unit' ? 'building' : $for]['one'] ?? 'item') . '.');
    $cid = (int)$cid;

    $typeId = null; $typeName = ''; $legacy = 'other';
    $types = docs_types($conn, $for, $cid);
    if ($types) {
        if (!isset($types[$type])) return $fail('Please pick the document type.');
        $typeId = (int)$type;
        $tr = $conn->prepare("SELECT document_type_name, document_type_code FROM re_document_types WHERE id = ?");
        $tr->execute([$typeId]);
        $t = $tr->fetch(PDO::FETCH_ASSOC);
        $typeName = (string)$t['document_type_name'];
        require_once $root . '/modules/realestate/includes/document_manager.php';
        if (function_exists('re_legacy_document_type_from_code')) $legacy = re_legacy_document_type_from_code((string)$t['document_type_code']);
    }
    $title = mb_substr(trim((string)($in['title'] ?? '')), 0, 255);
    $docName = $title !== '' ? $title : ($typeName !== '' ? $typeName : 'Document');

    $rel = $move('uploads/realestate/' . $for . '/' . $targetId, $base . '_' . bin2hex(random_bytes(4)) . '_' . time() . '.' . $ext);
    if (!$rel) return $fail('The file could not be saved on the server. Nothing was added.');
    // Type from our own extension list, never sniffed (an HTML-looking file must not become text/html).
    $mime = docs_inline_mime($rel) ?? 'application/octet-stream';
    $conn->prepare("INSERT INTO re_documents
                      (company_id, document_type_id, document_name, document_number, document_type, related_type, related_id,
                       file_name, file_path, file_size, mime_type, issue_date, expiry_date, is_expired, notes, uploaded_by)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
         ->execute([$cid, $typeId, $docName, $number ?: null, $legacy, $for, $targetId,
                    mb_substr($orig, 0, 255), $rel, $size, $mime, $issued, $expiry,
                    ($expiry && $expiry < date('Y-m-d')) ? 1 : 0, $notes ?: null, $uid ?: null]);
    $id = (int)$conn->lastInsertId();
    try {
        require_once $root . '/includes/audit_bridge.php';
        if (function_exists('audit_bridge_re_ops')) {
            audit_bridge_re_ops($conn, $cid, 'document_uploaded', 're_documents', $id, $orig,
                'Uploaded document ' . $orig . ' for ' . $for . ' #' . $targetId . ' from Documents', null,
                ['related_type' => $for, 'related_id' => $targetId, 'document_type' => $legacy], $uid);
        }
    } catch (Throwable $e) { error_log('docs_save audit: ' . $e->getMessage()); }
    return ['ok' => true, 'error' => '', 'src' => 're', 'id' => $id];
}

function docs_audit_hr(string $action, string $table, int $id, string $text, int $companyId, int $uid): void
{
    try {
        require_once dirname(__DIR__, 3) . '/includes/audit_bridge.php';
        if (function_exists('audit_bridge_hr_ops')) {
            audit_bridge_hr_ops($action, $table, $id, $text, $companyId, ['source' => 'documents_module'], $table . ' #' . $id, $uid ?: null);
        }
    } catch (Throwable $e) { error_log('docs audit: ' . $e->getMessage()); }
}
