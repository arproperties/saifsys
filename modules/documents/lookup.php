<?php
/**
 * Documents — the "who is it for" search on Add, and the types for what was picked.
 * GET for=employee|building|unit|lease|tenant&q=...   → {items:[{id,label,sub,company_id}]}
 * GET types=1&for=...&company_id=N                    → {types:{id:label}}
 */
require_once __DIR__ . '/includes/docs_helper.php';
docs_require_access($conn);
header('Content-Type: application/json; charset=utf-8');

$for = (string)($_GET['for'] ?? '');
try {
    if (!empty($_GET['types'])) {
        $cid = (int)($_GET['company_id'] ?? 0);
        if ($cid > 0 && !docs_can_see_company($conn, $cid)) $cid = 0;
        echo json_encode(['types' => (object)docs_types($conn, $for, $cid)]);
        exit;
    }
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
    echo json_encode(['items' => docs_lookup($conn, $for, $q, (int)($_GET['company_id'] ?? 0))]);
} catch (Throwable $e) {
    error_log('documents lookup: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Search failed']);
}
