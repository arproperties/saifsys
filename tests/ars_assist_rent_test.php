<?php
// php tests/ars_assist_rent_test.php  -  the negotiation rules (pure, no database).
require __DIR__ . '/../modules/ars/includes/ars_assist_rent.php';
$fail = 0;
$t = function (string $name, $got, $want) use (&$fail) {
    $ok = $got === $want; if (!$ok) $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : ' got ' . json_encode($got) . ' want ' . json_encode($want)) . "\n";
};
$u = ars_rent_unit('balcony');
$p12 = ars_rent_prices($u, 12); $p6 = ars_rent_prices($u, 6);
$b = $u['asking'];
$t('12 months: opens at the rent, -100, then -50 more (final)', $p12, ['asking' => $b, 'normal' => $b - 100, 'floor' => $b - 150]);
$t('under 12 months dearer, same steps', $p6['asking'] > $p12['asking'] && $p6['asking'] - $p6['normal'] === 100 && $p6['normal'] - $p6['floor'] === 50, true);
$t('offer at the opening price pays it', ars_rent_offer($p12, $p12['asking'], 0), ['result' => 'accepted', 'price' => $p12['asking']]);
$t('offer above the opening price pays the opening price', ars_rent_offer($p12, $p12['asking'] + 900, 0), ['result' => 'accepted', 'price' => $p12['asking']]);
$t('first low offer: counter -100', ars_rent_offer($p12, 1000, 0), ['result' => 'counter', 'price' => $b - 100, 'final' => false]);
$t('second low offer: final -150', ars_rent_offer($p12, 1000, 1), ['result' => 'counter', 'price' => $b - 150, 'final' => true]);
$t('later low offers stay at the final price', ars_rent_offer($p12, 1000, 5), ['result' => 'counter', 'price' => $b - 150, 'final' => true]);
$t('offer at the first counter in round 0 pays it', ars_rent_offer($p12, $b - 100, 0), ['result' => 'accepted', 'price' => $b - 100]);
$t('offer just under the first counter gets the first counter', ars_rent_offer($p12, $b - 101, 0)['price'], $b - 100);
$t('offer at the final price in round 1 pays the final price', ars_rent_offer($p12, $b - 150, 1), ['result' => 'accepted', 'price' => $b - 150]);
$t('a high offer in round 1 pays the final price (never more than needed)', ars_rent_offer($p12, $b - 120, 1)['price'], $b - 150);
// by the night: the nightly rate, -50, then -20 more
$n = ars_rent_night_prices(250);
$t('night prices 250 / 200 / 180', $n, ['asking' => 250, 'normal' => 200, 'floor' => 180]);
$t('night: low offer -> 200', ars_rent_offer($n, 100, 0)['price'], 200);
$t('night: low offer again -> 180 final', ars_rent_offer($n, 100, 1), ['result' => 'counter', 'price' => 180, 'final' => true]);
$t('night: offer 250 pays 250', ars_rent_offer($n, 250, 0), ['result' => 'accepted', 'price' => 250]);
$t('unknown unit', ars_rent_unit('nope'), null);
echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
