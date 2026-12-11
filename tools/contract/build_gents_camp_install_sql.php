<?php
/**
 * phpMyAdmin install file for ONE camp labour contract (default Gents Camp; pass tenancy_contract_lc_lab_v2 for Ladies Camp):
 *   php tools/contract/build_gents_camp_install_sql.php > live_hotfix/2026-12-11_gents_camp_contract_install.sql
 * Adds the columns, then one template row (not default) for the company that owns "2026 Tanacey Contract".
 * Re-running adds nothing; to refresh the HTML later use the UPDATE at the end.
 */
$root = dirname(__DIR__, 2);
$code = $argv[1] ?? 'tenancy_contract_gc_lab_v2';
$isLadies = $code === 'tenancy_contract_lc_lab_v2';
$tplName = $isLadies ? 'Ladies Camp Labour Contract' : 'Gents Camp Labour Contract';
$html = file_get_contents($root . "/modules/realestate/contract_templates/$code.html");
if ($html === false || strpos($html, 'template_code: ' . $code) === false || strpos($html, 'Identification of the Leased Premises') === false) {
    fwrite(STDERR, "Gents Camp v2.2 template file missing\n");
    exit(1);
}
$q = fn(string $s): string => "'" . strtr($s, ["\\" => "\\\\", "'" => "''", "\0" => "\\0", "\r" => "\\r", "\n" => "\\n", "\x1a" => "\\Z"]) . "'";
echo "-- " . $tplName . " install (generated " . date('Y-m-d') . "). Only this one contract.\n";
echo "-- 1) columns (already there if the Gents Camp install ran; nothing changes), 2) template row '" . $tplName . "' (not default), 3) check.\n\n";
echo file_get_contents($root . '/migrations/re_camp_contract_gents.sql'), "\n";
echo "SET NAMES utf8mb4;\n\n";
$hq = $q($html);
echo "INSERT INTO re_contract_templates\n";
echo "  (company_id, template_name, template_type, description, template_content, template_html, template_format, is_active, is_default, template_code, created_at, updated_at)\n";
echo "SELECT src.company_id, " . $q($tplName) . ", 'standard',\n";
echo "  " . $q('Labour accommodation (' . ($isLadies ? 'Ladies Camp, female workers only' : 'Gents Camp') . ') v2.2 - company renting camp rooms; Annex E rooms, Annex F fines and DEWA allowance (AED 295 per room default). Arabic drafted 11 Dec 2026, Legal to review.') . ",\n";
echo "  $hq,\n  $hq,\n";
echo "  'html', 1, 0, " . $q($code) . ", NOW(), NOW()\n";
echo "FROM re_contract_templates src\n";
echo "WHERE src.template_name = '2026 Tanacey Contract'\n";
echo "  AND NOT EXISTS (SELECT 1 FROM re_contract_templates x WHERE x.company_id = src.company_id AND x.template_code = " . $q($code) . ")\n";
echo "ORDER BY src.id LIMIT 1;\n\n";
echo "-- Check: one row, is_default = 0\n";
echo "SELECT id, company_id, template_name, template_code, is_default, is_active, LENGTH(template_html) AS html_bytes FROM re_contract_templates WHERE template_code IS NOT NULL;\n";
