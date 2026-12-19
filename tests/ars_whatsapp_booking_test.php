<?php
/** php tests/ars_whatsapp_booking_test.php  — pure parser, no database. */
declare(strict_types=1);
require_once __DIR__ . '/../modules/ars/includes/ars_whatsapp_booking.php';
$f = 0;
function check(bool $c, string $l): void { global $f; echo ($c ? 'PASS: ' : 'FAIL: ') . $l . "\n"; if (!$c) $f++; }

$msg = "NEW BOOKING:\nGuest Name: Roberto\nGuest Phone: +39 352 054 7547\nGuest Email (if any): \nUnit No.: 303\nCheck-in (date & time): 16 Dec 2026, 3:00 PM\nCheck-out (date & time): 10 Jan 2027, 11:00 AM\nRate Type: Nightly\nRate (AED): 5500.75\nNo. of Guests: 2\nSecurity Deposit (AED): N/A (not collected separately on Airbnb)\nSource: Airbnb\nNotes: Lives in Italy confirmation code : HMY5RWJB4H";
$r = ars_wa_booking_parse($msg); $x = $r['fields'];
check($r['errors'] === [], 'real message: no errors');
check($x['guest_name'] === 'Roberto' && $x['phone'] === '+393520547547' && $x['unit'] === '303', 'guest, phone, unit');
check($x['check_in'] === '2026-12-16' && $x['check_out'] === '2027-01-10' && $x['nights'] === 25, 'dates and 25 nights');
check($x['check_in_time'] === '15:00' && $x['check_out_time'] === '11:00', 'times');
check($x['pricing_mode'] === 'nightly' && $x['rate_override'] === 5500.75, 'nightly rate');
check($x['guests'] === 2 && $x['booking_source'] === 'airbnb' && $x['deposit_amount'] === 0.0, 'guests, airbnb, deposit N/A = 0');
check(str_contains($x['internal_notes'], 'HMY5RWJB4H'), 'notes keep the code');
check($x['email'] === '', 'empty email');

$r = ars_wa_booking_parse(str_replace('10 Jan 2027', '10 Jan 2026', $msg));
check(count($r['errors']) === 1 && str_contains($r['errors'][0], 'not after'), 'check-out before check-in is an error');
$r = ars_wa_booking_parse(str_replace('10 Jan 2027', '10 Jan', $msg));
check(str_contains(implode('|', $r['errors']), 'no year'), 'date without a year is an error');
$r = ars_wa_booking_parse("NEW BOOKING:\nUnit: 1204\nGuest: John Smith\nPhone: 0501234567\nCheck-in: 2026-12-20\nCheck-out: 25/12/2026\nTotal: 2250\nDeposit: 200 USD @ 3.67\nDiscount: 10%\nVAT: inclusive");
$x = $r['fields'];
check($r['errors'] === [] && $x['pricing_mode'] === 'manual_total' && $x['manual_total_amount'] === 2250.0, 'Total line = manual total');
check($x['deposit_currency'] === 'USD' && $x['deposit_fx_rate'] === 3.67 && $x['deposit_amount'] === 200.0, 'USD deposit with rate');
check($x['discount_type'] === 'percentage' && $x['vat_mode'] === 'inclusive' && $x['nights'] === 5 && $x['booking_source'] === 'direct', 'discount, vat, nights, default source');
$r = ars_wa_booking_parse("NEW BOOKING:\nUnit: 5");
check(count($r['errors']) === 4, 'missing required lines are listed');
check(ars_wa_booking_split_name('Roberto') === ['Roberto', '-'] && ars_wa_booking_split_name('John Van Dyke') === ['John', 'Van Dyke'], 'name split');
echo $f ? "\n$f FAILED\n" : "\nAll passed\n"; exit($f ? 1 : 0);
