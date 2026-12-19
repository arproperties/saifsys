<?php
/**
 * ARS Assist - the rent chat's conversation, one step at a time. Used by the web page (assist_rent.php) and by the
 * WhatsApp number (whatsapp_rent_webhook.php), so both talk exactly the same way and the floor price is held in one place.
 *
 * ars_rent_flow($conn, $st, $body) takes the conversation state (kept by the caller: a PHP session on the web, a table row
 * on WhatsApp) and one action, and returns the reply:
 *   ['messages' => [text...], 'choices' => [['label','short','action','value']...], 'input' => null|'offer'|'lead'|'night'|'night_offer'|'night_lead', 'cards' => [...]]
 * 'short' is the label for a WhatsApp button (20 characters at most).
 */

declare(strict_types=1);

require_once __DIR__ . '/ars_assist_rent.php';

function arr_aed(int $n): string
{
    return 'AED ' . number_format($n);
}

function arr_new_state(): array
{
    return ['nt' => null, 'ty' => null, 'unit' => null, 'months' => null, 'round' => 0, 'quote' => null, 'agreed' => null, 'saved' => false];
}

function arr_flow_reply(array $messages, array $choices = [], ?string $input = null, array $cards = []): array
{
    foreach ($choices as &$c) {
        $c['short'] = $c['short'] ?? mb_substr($c['label'], 0, 20);
    }
    // One reply is one message: every WhatsApp message is counted, so the lines are joined, not sent apart.
    $messages = $messages ? [implode("\n\n", array_map('strval', $messages))] : [];
    return ['messages' => $messages, 'choices' => array_values($choices), 'input' => $input, 'cards' => $cards];
}

/**
 * @param array $st   conversation state, changed in place
 * @param array $body action, value and (for 'lead') name, phone, emirates_id, move_in, note, website
 * @param string $ip  caller address, saved with a lead
 */
function ars_rent_flow(PDO $conn, array &$st, array $body, string $ip = ''): array
{
    ars_rent_load_units($conn); // the apartments picked on the leads page
    $cfg = ars_rent_config();
    $assistant = (string)$cfg['assistant_name'];
    $action = (string)($body['action'] ?? '');
    $unit = $st['unit'] ? ars_rent_unit((string)$st['unit']) : null;
    $prices = ($unit && $st['months']) ? ars_rent_prices($unit, (int)$st['months']) : null;
    $restart = [['label' => 'Start', 'short' => 'Start', 'action' => 'restart']];

    // The apartments of the chosen type (all of them when only one type is on offer).
    $cardsOf = static function (?string $type) use ($conn): array {
        $all = ars_rent_cards($conn);
        return $type === null ? $all : array_values(array_filter($all, static fn(array $c): bool => $c['type'] === $type));
    };
    $types = static function () use ($conn): array {
        return array_values(array_unique(array_map(static fn(array $c): string => $c['type'], ars_rent_cards($conn))));
    };
    $pickChoices = static function (?string $type) use ($cardsOf): array {
        return array_map(static fn(array $c): array => [
            'label' => 'Choose: ' . $c['label'], 'short' => $c['short'],
            'action' => 'pick', 'value' => $c['key'],
        ], $cardsOf($type));
    };

    switch ($action) {
        case 'start':
        case 'restart':
            $st = arr_new_state();
            if (!ars_rent_cards($conn)) {
                return arr_flow_reply(["Hello! I'm $assistant, the virtual assistant of ARS. We have no apartment open right now. Please message us again soon. " . ars_rent_reception_line($conn)]);
            }
            if (count($types()) > 1) {
                return arr_flow_reply(
                    ["Hello! I'm $assistant, the virtual assistant of ARS. Which kind of apartment are you looking for?"],
                    array_map(static fn(string $t): array => ['label' => ars_rent_type_label($t), 'short' => ars_rent_type_label($t), 'action' => 'type', 'value' => $t], $types())
                );
            }
            $count = count(ars_rent_cards($conn));
            return arr_flow_reply(
                ["Hello! I'm $assistant, the virtual assistant of ARS. I have " . ($count === 1 ? 'one apartment' : 'two apartments') . ' available. ' . ($count === 1 ? 'Would you like to hear about it?' : 'Which one would you like to hear about?')],
                $pickChoices(null), null, ars_rent_cards($conn)
            );

        case 'type':
            $t = (string)($body['value'] ?? '');
            if (!in_array($t, $types(), true)) {
                return arr_flow_reply(['Please choose one of the options.'], array_map(static fn(string $x): array => ['label' => ars_rent_type_label($x), 'short' => ars_rent_type_label($x), 'action' => 'type', 'value' => $x], $types()));
            }
            $st = arr_new_state();
            $st['ty'] = $t;
            $list = $cardsOf($t);
            $n = count($list);
            return arr_flow_reply(
                [$n === 1 ? 'I have one ' . strtolower(ars_rent_type_label($t)) . ' apartment available. Would you like to hear about it?' : 'Here are the ' . strtolower(ars_rent_type_label($t)) . ' apartments available. Which one would you like to hear about?'],
                $pickChoices($t), null, $list
            );

        case 'pick':
            $u = ars_rent_unit((string)($body['value'] ?? ''));
            if (!$u) {
                return arr_flow_reply(['Please choose one of the apartments.'], $pickChoices($st['ty'] ?? null));
            }
            $st = arr_new_state();
            $st['ty'] = count($types()) > 1 ? $u['type'] : null;
            $st['unit'] = $u['key'];
            return arr_flow_reply(
                ['Good choice: the ' . $u['label'] . '. Would you like to stay by the night, or rent by the month?'],
                [['label' => 'By the night', 'short' => 'By the night', 'action' => 'mode', 'value' => 'night'],
                 ['label' => 'By the month', 'short' => 'By the month', 'action' => 'mode', 'value' => 'month'],
                 ['label' => 'See the other apartment', 'short' => 'Other apartment', 'action' => $st['ty'] ? 'type' : 'restart', 'value' => $st['ty']]]
            );

        case 'mode':
            if (!$unit) {
                return arr_flow_reply(['Let us start again.'], $restart);
            }
            $st['months'] = null;
            $st['round'] = 0;
            $st['quote'] = null;
            $st['agreed'] = null;
            if (($body['value'] ?? '') === 'night') {
                $st['mode'] = 'night';
                return arr_flow_reply(
                    ['Lovely! Please tell me your check-in date, your check-out date and how many guests.'],
                    [], 'night'
                );
            }
            $st['mode'] = 'month';
            return arr_flow_reply(
                ['For how many months would you like to rent it? Choose from 1 to 12.'],
                array_map(static fn(int $n): array => ['label' => $n . ($n === 1 ? ' month' : ' months'), 'action' => 'term', 'value' => $n], range(1, 12))
            );

        case 'term':
            if (!$unit) {
                return arr_flow_reply(['Let us start again.'], $restart);
            }
            $months = max(1, min(12, (int)($body['value'] ?? 12)));
            $p = ars_rent_prices($unit, $months);
            $st['months'] = $months;
            $st['round'] = 0;
            $st['quote'] = $p['asking'];
            $st['agreed'] = null;
            return arr_flow_reply(
                ['For ' . $months . ' months, the ' . $unit['label'] . ' is ' . arr_aed($p['asking']) . ' per month.'
                    . ($months === 12 ? ' A 12-month contract gives you the best price.' : ''),
                 'Would you like to take it, or make me an offer?'],
                [['label' => 'Accept ' . arr_aed($p['asking']), 'action' => 'accept'],
                 ['label' => 'Change the length', 'short' => 'Change length', 'action' => 'mode', 'value' => 'month']],
                'offer'
            );

        case 'offer':
            if (!$unit || !$prices) {
                return arr_flow_reply(['Let us start again.'], $restart);
            }
            $raw = preg_replace('/[^\d.]/', '', str_replace(',', '', (string)($body['value'] ?? '')));
            $offer = is_numeric($raw) ? (float)$raw : 0.0;
            if ($offer < 1000 || $offer > 100000) {
                return arr_flow_reply(['Please type the monthly rent you have in mind, in AED, as a number.'], [], 'offer');
            }
            $r = ars_rent_offer($prices, $offer, (int)$st['round']);
            if ($r['result'] === 'accepted') {
                $st['agreed'] = $r['price'];
                $st['quote'] = $r['price'];
                return arr_flow_reply(
                    ['Deal! ' . arr_aed($r['price']) . ' per month for ' . $st['months'] . ' months.'],
                    [['label' => 'Yes, reserve it', 'action' => 'accept']]
                );
            }
            $st['round']++;
            $st['quote'] = $r['price'];
            if ($r['final']) {
                return arr_flow_reply(
                    ['I understand. The best I can do is ' . arr_aed($r['price']) . ' per month for ' . $st['months'] . ' months. That is my final price.'],
                    [['label' => 'Accept ' . arr_aed($r['price']), 'action' => 'accept'], ['label' => 'No, thank you', 'action' => 'decline']],
                    'offer'
                );
            }
            return arr_flow_reply(
                ['Thank you for your offer. I can come down to ' . arr_aed($r['price']) . ' per month for ' . $st['months'] . ' months. What do you think?'],
                [['label' => 'Accept ' . arr_aed($r['price']), 'action' => 'accept']],
                'offer'
            );

        case 'accept':
            if (!$unit || !$prices || !$st['quote']) {
                return arr_flow_reply(['Let us start again.'], $restart);
            }
            $st['agreed'] = (int)$st['quote'];
            return arr_flow_reply(
                ['Wonderful! The ' . $unit['label'] . ' for ' . arr_aed($st['agreed']) . ' per month, ' . $st['months'] . ' months.',
                 'To reserve it, please leave your name, phone number and Emirates ID. Our team will contact you to arrange a viewing and the contract.'],
                [], 'lead'
            );

        case 'decline':
            return arr_flow_reply(['No problem, thank you for your time. If you change your mind, I am here.'], [['label' => 'Start again', 'short' => 'Start again', 'action' => 'restart']]);

        case 'night':
            // The dates and the number of guests; then the nightly price is quoted (or reception confirms it).
            if (!$unit) {
                return arr_flow_reply(['Let us start again.'], $restart);
            }
            $ci = trim((string)($body['checkin'] ?? ''));
            $co = trim((string)($body['checkout'] ?? ''));
            $gs = (int)($body['guests'] ?? 0);
            $okDate = static fn(string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && strtotime($d) !== false;
            if (!$okDate($ci) || !$okDate($co) || $ci < date('Y-m-d') || $co <= $ci || strtotime($co) - strtotime($ci) > 90 * 86400) {
                return arr_flow_reply(['Please give a check-in date from today, and a check-out date after it (up to 90 nights).'], [], 'night');
            }
            if ($gs < 1 || $gs > 20) {
                return arr_flow_reply(['Please tell me how many guests (1 to 20).'], [], 'night');
            }
            $nights = (int)round((strtotime($co) - strtotime($ci)) / 86400);
            $rate = (int)($unit['nightly'] ?? 0);
            $st['nt'] = ['checkin' => $ci, 'checkout' => $co, 'guests' => $gs, 'nights' => $nights, 'rate' => $rate, 'round' => 0, 'quote' => $rate, 'agreed' => null];
            if ($rate <= 0) { // no nightly rate on the unit: reception gives the price
                return arr_flow_reply(
                    ['Thank you. Our reception team will confirm the price for your dates. To note your request, please leave your name, phone number and Emirates ID.'],
                    [], 'night_lead'
                );
            }
            return arr_flow_reply(
                ['For ' . $nights . ' night' . ($nights === 1 ? '' : 's') . ' (' . date('d M', strtotime($ci)) . ' to ' . date('d M', strtotime($co)) . '), the ' . $unit['label'] . ' is '
                    . arr_aed($rate) . ' per night, ' . arr_aed($rate * $nights) . ' in total.',
                 'Would you like to take it, or make me an offer?'],
                [['label' => 'Accept ' . arr_aed($rate), 'action' => 'night_accept'],
                 ['label' => 'Change the dates', 'short' => 'Change dates', 'action' => 'mode', 'value' => 'night']],
                'night_offer'
            );

        case 'night_offer':
            $nt = $st['nt'] ?? null;
            if (!$unit || !$nt || (int)$nt['rate'] <= 0) {
                return arr_flow_reply(['Let us start again.'], $restart);
            }
            $np = ars_rent_night_prices((int)$nt['rate']);
            $raw = preg_replace('/[^\d.]/', '', str_replace(',', '', (string)($body['value'] ?? '')));
            $offer = is_numeric($raw) ? (float)$raw : 0.0;
            if ($offer < 20 || $offer > 20000) {
                return arr_flow_reply(['Please type the price per night you have in mind, in AED, as a number.'], [], 'night_offer');
            }
            $r = ars_rent_offer($np, $offer, (int)$nt['round']);
            $tot = static fn(int $perNight): string => arr_aed($perNight) . ' per night, ' . arr_aed($perNight * (int)$nt['nights']) . ' in total';
            if ($r['result'] === 'accepted') {
                $st['nt']['agreed'] = $r['price'];
                $st['nt']['quote'] = $r['price'];
                return arr_flow_reply(['Deal! ' . $tot($r['price']) . ' for ' . $nt['nights'] . ' night' . ($nt['nights'] === 1 ? '' : 's') . '.'],
                    [['label' => 'Yes, reserve it', 'action' => 'night_accept']]);
            }
            $st['nt']['round']++;
            $st['nt']['quote'] = $r['price'];
            if ($r['final']) {
                return arr_flow_reply(['I understand. The best I can do is ' . $tot($r['price']) . '. That is my final price.'],
                    [['label' => 'Accept ' . arr_aed($r['price']), 'action' => 'night_accept'], ['label' => 'No, thank you', 'action' => 'decline']], 'night_offer');
            }
            return arr_flow_reply(['Thank you for your offer. I can come down to ' . $tot($r['price']) . '. What do you think?'],
                [['label' => 'Accept ' . arr_aed($r['price']), 'action' => 'night_accept']], 'night_offer');

        case 'night_accept':
            $nt = $st['nt'] ?? null;
            if (!$unit || !$nt || (int)$nt['rate'] <= 0 || !$nt['quote']) {
                return arr_flow_reply(['Let us start again.'], $restart);
            }
            $st['nt']['agreed'] = (int)$nt['quote'];
            return arr_flow_reply(
                ['Wonderful! The ' . $unit['label'] . ' for ' . arr_aed((int)$nt['quote']) . ' per night, ' . arr_aed((int)$nt['quote'] * (int)$nt['nights']) . ' in total for ' . $nt['nights'] . ' night' . ($nt['nights'] === 1 ? '' : 's') . '.',
                 'To reserve it, please leave your name, phone number and Emirates ID. Our reception team will contact you to confirm your booking.'],
                [], 'night_lead'
            );

        case 'night_lead':
            $nt = $st['nt'] ?? null;
            if (!$unit || !$nt) {
                return arr_flow_reply(['Let us start again.'], $restart);
            }
            if ($st['saved']) {
                return arr_flow_reply(['Your details are already with our team.'], $restart);
            }
            if (trim((string)($body['website'] ?? '')) !== '') {
                return arr_flow_reply(['Thank you.']);
            }
            $nm = trim(preg_replace('/\s+/', ' ', (string)($body['name'] ?? '')));
            $ph = preg_replace('/[^\d+]/', '', (string)($body['phone'] ?? ''));
            $eid = preg_replace('/\D/', '', (string)($body['emirates_id'] ?? ''));
            $note = mb_substr(trim((string)($body['note'] ?? '')), 0, 200);
            if (mb_strlen($nm) < 2 || mb_strlen($nm) > 100) {
                return arr_flow_reply(['Please type your name.'], [], 'night_lead');
            }
            if (strlen(preg_replace('/\D/', '', $ph)) < 7 || strlen($ph) > 20) {
                return arr_flow_reply(['Please type a phone number we can call or WhatsApp.'], [], 'night_lead');
            }
            if (strlen($eid) !== 15 || strpos($eid, '784') !== 0) {
                return arr_flow_reply(['Please type your Emirates ID number: 15 digits, starting with 784 (for example 784-1990-1234567-1).'], [], 'night_lead');
            }
            $agreed = (int)($nt['agreed'] ?? 0);
            $label = $unit['label'] . ' - by the night: ' . $nt['nights'] . ' night' . ($nt['nights'] === 1 ? '' : 's') . ', ' . $nt['guests'] . ' guest' . ($nt['guests'] === 1 ? '' : 's')
                . ', out ' . $nt['checkout'] . ($agreed > 0 ? ', AED ' . $agreed . '/night, AED ' . ($agreed * (int)$nt['nights']) . ' total' : ', price to confirm');
            ars_rent_ensure_table($conn);
            $conn->prepare("INSERT INTO ars_rent_leads (unit_number, unit_label, months, asking_price, agreed_price, name, phone, emirates_id, move_in, note, ip) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$unit['unit'], mb_substr($label, 0, 100), 0, (int)$nt['rate'], $agreed, $nm, $ph,
                    substr($eid, 0, 3) . '-' . substr($eid, 3, 4) . '-' . substr($eid, 7, 7) . '-' . substr($eid, 14, 1),
                    $nt['checkin'], $note !== '' ? $note : null, substr($ip, 0, 45)]);
            $st['saved'] = true;
            return arr_flow_reply(['Thank you, ' . explode(' ', $nm)[0] . '! Our reception team will contact you very soon' . ($agreed > 0 ? ' to confirm your booking.' : ' to confirm the price and your booking.')]);

        case 'lead':
            if (!$unit || !$st['agreed'] || $st['saved']) {
                return arr_flow_reply($st['saved'] ? ['Your details are already with our team.'] : ['Let us start again.'], $restart);
            }
            if (trim((string)($body['website'] ?? '')) !== '') { // hidden field: only a script fills it
                return arr_flow_reply(['Thank you.']);
            }
            $nm = trim(preg_replace('/\s+/', ' ', (string)($body['name'] ?? '')));
            $ph = preg_replace('/[^\d+]/', '', (string)($body['phone'] ?? ''));
            $eid = preg_replace('/\D/', '', (string)($body['emirates_id'] ?? ''));
            $mi = trim((string)($body['move_in'] ?? ''));
            $nt = mb_substr(trim((string)($body['note'] ?? '')), 0, 300);
            if (mb_strlen($nm) < 2 || mb_strlen($nm) > 100) {
                return arr_flow_reply(['Please type your name.'], [], 'lead');
            }
            if (strlen(preg_replace('/\D/', '', $ph)) < 7 || strlen($ph) > 20) {
                return arr_flow_reply(['Please type a phone number we can call or WhatsApp.'], [], 'lead');
            }
            if (strlen($eid) !== 15 || strpos($eid, '784') !== 0) {
                return arr_flow_reply(['Please type your Emirates ID number: 15 digits, starting with 784 (for example 784-1990-1234567-1).'], [], 'lead');
            }
            $miDate = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $mi) && strtotime($mi) !== false) ? $mi : null;
            ars_rent_ensure_table($conn);
            $conn->prepare("INSERT INTO ars_rent_leads (unit_number, unit_label, months, asking_price, agreed_price, name, phone, emirates_id, move_in, note, ip) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$unit['unit'], $unit['label'], (int)$st['months'], $prices['asking'], (int)$st['agreed'], $nm, $ph,
                    substr($eid, 0, 3) . '-' . substr($eid, 3, 4) . '-' . substr($eid, 7, 7) . '-' . substr($eid, 14, 1),
                    $miDate, $nt !== '' ? $nt : null, substr($ip, 0, 45)]);
            $st['saved'] = true;
            return arr_flow_reply(['Thank you, ' . explode(' ', $nm)[0] . '! Our team will contact you very soon.']);
    }
    return arr_flow_reply(['Sorry, I did not understand. ' . ars_rent_reception_line($conn)], [['label' => 'Start again', 'short' => 'Start again', 'action' => 'restart']]);
}
