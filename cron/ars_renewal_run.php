<?php
// cron/ars_renewal_run.php
// ARS renewal by Gmail: the daily run (1st email 10 days before check-out, one reminder after 5 days).
// Acts only on the tenants ticked in ARS > Renewals by Gmail, and only when Automatic is ON (off by default). These are real emails to the tenants.
// Hostinger cron (daily, 9:00):
//   0 9 * * * /usr/bin/php /home/<user>/public_html/cron/ars_renewal_run.php >/dev/null 2>&1

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../modules/ars/includes/ars_helpers.php';
require_once __DIR__ . '/../modules/ars/includes/ars_renewal_flow.php';

$companyId = getArsCompanyId($conn);
if ($companyId <= 0) {
    fwrite(STDERR, "ARS company not found\n");
    exit(1);
}
foreach (arf_run($conn, $companyId, false, null) as $line) {
    echo date('Y-m-d H:i:s') . ' ' . $line . "\n";
}
