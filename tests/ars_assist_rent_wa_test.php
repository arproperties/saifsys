<?php
/** php tests/ars_assist_rent_wa_test.php - the WhatsApp rent chat, start to finish, nothing sent. Uses the local database and removes its own rows. */
declare(strict_types=1);
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db_connect.php';
require __DIR__ . '/../modules/ars/includes/ars_assist_rent_wa.php';

$fail = 0;
$check = static function (string $name, bool $ok, string $extra = '') use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : '  ' . $extra) . "\n";
    if (!$ok) { $fail++; }
};
$phone = '971500000199';
arw_ensure_tables($conn);
// The chat offers the apartments picked on the leads page: pick two for this test, put the real picks back at the end.
$realPicks = ars_rent_saved_picks($conn);
$ids = $conn->query("SELECT id FROM re_units WHERE rental_mode = 'both' AND unit_type = '1br' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
$conn->exec("DELETE FROM ars_rent_chat_units");
foreach ($ids as $i => $id) {
    $conn->prepare("INSERT INTO ars_rent_chat_units (slot, unit_id, asking, floor_price) VALUES (?,?,5500,5350)")->execute([$i + 1, $id]);
}
register_shutdown_function(static function () use ($conn, $realPicks): void {
    $conn->exec("DELETE FROM ars_rent_chat_units");
    foreach ($realPicks as $slot => $p) {
        $conn->prepare("INSERT INTO ars_rent_chat_units (slot, unit_id, asking, floor_price) VALUES (?,?,?,?)")->execute([$slot, $p['unit_id'], $p['asking'], $p['floor']]);
    }
});
$clean = static function () use ($conn, $phone): void {
    $conn->prepare("DELETE FROM ars_rent_wa_sessions WHERE phone = ?")->execute([$phone]);
    $conn->prepare("DELETE FROM ars_rent_wa_log WHERE phone = ?")->execute([$phone]);
    $conn->prepare("DELETE FROM ars_rent_leads WHERE name IN ('ZZTEST Whatsapp','ZZTEST Whatsapp Night')")->execute();
};
$clean();
$say = static function (string $t, string $id = '') use ($conn, $phone): array { return ars_rent_wa_handle($conn, $phone, $t, $id); };
$words = static fn(array $r): string => json_encode($r['out']);

$r = $say('hello, how are you');
$check('an unrelated message is left alone', $r['handled'] === false && !$r['out']);
$r = $say('Hi, I want to rent an apartment');
$check('a rent word starts the chat with the apartments', $r['handled'] === true && str_contains($words($r), 'per month') && str_contains($words($r), 'apartments'), $words($r));
$check('start offers both apartments as buttons', count(end($r['out'])['buttons'] ?? []) === 2);
$r = $say('x', 'c0');
$check('the apartment is picked, then night or month is asked', str_contains($words($r), 'by the night') && count(end($r['out'])['buttons'] ?? []) === 3, $words($r));

// By the night: dates, guests, name, Emirates ID, saved as a lead for reception.
$r = $say('x', 'c0');
$check('By the night asks for the check-in date', str_contains($words($r), 'check-in date'), $words($r));
$r = $say('01/01/2020');
$check('a past date is refused', str_contains($words($r), 'check-in date'));
$in = date('d/m/Y', strtotime('+10 days')); $out = date('d/m/Y', strtotime('+13 days'));
$r = $say($in);
$check('a good check-in asks for check-out', str_contains($words($r), 'check-out'));
$r = $say($in);
$check('check-out must be after check-in', str_contains($words($r), 'after your check-in'));
$r = $say($out);
$check('a good check-out asks for guests', str_contains($words($r), 'guests'));
$r = $say('many');
$check('guests must be a number', str_contains($words($r), 'number of guests'));
$r = $say('2');
$check('the nightly price is quoted (3 nights)', str_contains($words($r), '3 nights') && str_contains($words($r), 'per night') && str_contains($words($r), 'in total'), $words($r));
$r = $say('20');
$check('night: a low offer gets the first counter, 50 less', str_contains($words($r), 'come down'), $words($r));
$r = $say('20');
$check('night: a low offer again gets the final price, 20 less', str_contains($words($r), 'final'), $words($r));
$r = $say('x', 'c0');
$check('accepting asks for the name', str_contains($words($r), 'name'), $words($r));
$r = $say('ZZTEST Whatsapp Night');
$check('the name asks for the Emirates ID', str_contains($words($r), 'Emirates ID'));
$r = $say('784-1990-1234567-1');
$check('the night lead is saved and reception will confirm', str_contains($words($r), 'reception'), $words($r));
$nl = $conn->query("SELECT * FROM ars_rent_leads WHERE name = 'ZZTEST Whatsapp Night'")->fetch(PDO::FETCH_ASSOC);
$check('the night lead has the unit, dates, guests and the agreed nightly price', $nl && $nl['move_in'] === date('Y-m-d', strtotime('+10 days')) && $nl['unit_number'] !== '-' && str_contains($nl['unit_label'], '3 nights') && str_contains($nl['unit_label'], '2 guests') && (int)$nl['agreed_price'] > 0 && (int)$nl['agreed_price'] < (int)$nl['asking_price'], json_encode($nl));
$conn->exec("DELETE FROM ars_rent_leads WHERE name = 'ZZTEST Whatsapp Night'");

// By the month.
$r = $say('rent');
$r = $say('x', 'c0');
$r = $say('x', 'c1');
$check('By the month asks for 1 to 12 months', str_contains($words($r), 'how many months') && str_contains($words($r), '12. 12 months'), $words($r));
$r = $say('12 months');
$check('typing the option words works, opening price 5,500', str_contains($words($r), 'AED 5,500 per month') && str_contains($words($r), 'offer'), $words($r));
$r = $say('3000');
$check('first low offer: 100 less (5,400)', str_contains($words($r), 'AED 5,400 per month'), $words($r));
$r = $say('3000');
$check('second low offer: 50 less again (5,350), said to be final', str_contains($words($r), 'AED 5,350') && str_contains($words($r), 'final'), $words($r));
$r = $say('nonsense words here');
$check('typing words while an offer is open asks for a number', $r['handled'] && str_contains($words($r), 'monthly rent'));
$r = $say('99999');
$check('an offer above the price is accepted', str_contains($words($r), 'Deal') || str_contains($words($r), 'reserve'));
$r = $say('x', 'c0');
$check('accepting asks for the name', str_contains($words($r), 'name'));
$r = $say('Z');
$check('a too-short name is refused', str_contains($words($r), 'name'));
$r = $say('ZZTEST Whatsapp');
$check('the name is kept and the Emirates ID asked', str_contains($words($r), 'Emirates ID'));
$r = $say('123');
$check('a wrong Emirates ID is refused', str_contains($words($r), 'Emirates ID'));
$r = $say('784-1990-1234567-1');
$check('a right Emirates ID saves the lead', str_contains($words($r), 'contact you'));
$lead = $conn->query("SELECT * FROM ars_rent_leads WHERE name = 'ZZTEST Whatsapp'")->fetch(PDO::FETCH_ASSOC);
$check('the lead is in saifsys with the WhatsApp number', $lead && $lead['phone'] === '+' . $phone && $lead['emirates_id'] === '784-1990-1234567-1', json_encode($lead));
$check('the chat is closed after the lead', !$conn->query("SELECT 1 FROM ars_rent_wa_sessions WHERE phone = '$phone'")->fetch());
$say('rent');
$r = $say('stop');
$check('stop ends the chat', str_contains($words($r), 'ended'));
$sent = [];
$n = ars_rent_wa_send($conn, $phone, [['text' => 'hello'], ['body' => 'pick', 'buttons' => [['id' => 'c0', 'title' => 'One']]]], static function (array $p) use (&$sent): bool { $sent[] = $p; return true; });
$check('send hands each message to the transport', $n === 2 && $sent[0]['type'] === 'text' && $sent[1]['type'] === 'interactive' && $sent[1]['to'] === $phone);
$n = ars_rent_wa_send($conn, $phone, [['text' => 'dry']]);
$st = $conn->query("SELECT status FROM ars_rent_wa_log WHERE phone = '$phone' AND body = 'dry'")->fetchColumn();
$check('with sending off the reply is only logged', $st === 'dry_run', (string)$st);
$clean();
echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
