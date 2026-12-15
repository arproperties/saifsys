<?php
// cron/ars_renewal_report.php
// ARS renewal by Gmail: the 5 pm report to the ARS inbox for tomorrow's 09:00 run: what will be sent (so it can be stopped),
// replies that will be read, what today's run did, and what needs a person. It says so when nothing is to be sent.
// Sent from the live site only (a copy on a PC never sends it), and only while Automatic is ON.
// Hostinger cron (daily, 5 pm Dubai = 13:00 server time, which is UTC):
//   0 13 * * * /usr/bin/php /home/<user>/public_html/cron/ars_renewal_report.php >/dev/null 2>&1
// php cron/ars_renewal_report.php --print   shows the report in the terminal and sends nothing.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../modules/ars/includes/ars_helpers.php';
require_once __DIR__ . '/../modules/ars/includes/ars_gmail.php';
require_once __DIR__ . '/../modules/ars/includes/ars_renewal_flow.php';

$companyId = getArsCompanyId($conn);
if ($companyId <= 0) {
    fwrite(STDERR, "ARS company not found\n");
    exit(1);
}
if (arf_setting($conn, $companyId, 'auto_on') !== '1') {
    echo "Automatic is off: no report.\n";
    exit(0);
}
[$subject, $html] = arf_report_build($conn, $companyId);
if (in_array('--print', $argv ?? [], true)) {
    echo "Subject: {$subject}\n\n" . trim(html_entity_decode(strip_tags(preg_replace(['~</(tr|p|h3|div)>~i', '~</td>~i'], ["\n", ' | '], $html)))) . "\n";
    exit(0);
}
if (!arf_report_live()) {
    echo "Report not sent: this is not the live site.\n";
    exit(0);
}
try {
    $id = agm_send(AGM_FROM, $subject, $html);
    agm_log($conn, $companyId, null, 'report', AGM_FROM, $subject, null, $id, null, null);
    echo date('Y-m-d H:i:s') . " Report sent: {$subject}\n";
} catch (Throwable $e) {
    agm_log($conn, $companyId, null, 'report', AGM_FROM, $subject, null, null, $e->getMessage(), null);
    fwrite(STDERR, 'Report not sent: ' . $e->getMessage() . "\n");
    exit(1);
}
