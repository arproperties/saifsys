<?php
/**
 * ARS Assist on WhatsApp: the same fixed script as the web chat (ars_assist_rent_flow.php), spoken through the ARS number.
 * No AI. A message that has nothing to do with renting is left alone (handled = false).
 *
 * ars_rent_wa_handle() takes one message from one phone and returns the replies; ars_rent_wa_send() puts them on WhatsApp
 * (Meta Cloud API) or, while sending is off, only writes them to ars_rent_wa_log so they can be read and tested.
 * Reem, which holds the access token, normally does the sending: the door (assist_rent_wa.php) returns the replies to it.
 *
 * Settings (config or environment, never in code):
 *   ARS_RENT_WA_SECRET        shared secret the forwarder sends in X-Rent-Secret
 *   ARS_RENT_WA_SEND          true to send from saifsys itself; anything else = replies are only returned and logged
 *   WHATSAPP_ACCESS_TOKEN     (only for sending from saifsys) permanent token of the Meta system user
 *   WHATSAPP_PHONE_NUMBER_ID  (only for sending from saifsys) the number's id in Meta
 *   WHATSAPP_API_VERSION      default v25.0
 */

declare(strict_types=1);

require_once __DIR__ . '/ars_assist_rent_flow.php';
require_once __DIR__ . '/ars_wa_booking_auto.php';

function arw_setting(string $name, string $default = ''): string
{
    if (defined($name)) {
        return (string)constant($name);
    }
    $env = getenv($name);
    return $env !== false && $env !== '' ? (string)$env : $default;
}

function arw_ensure_tables(PDO $conn): void
{
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_rent_wa_sessions (
        phone VARCHAR(30) NOT NULL PRIMARY KEY,
        state TEXT NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_rent_wa_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        phone VARCHAR(30) NOT NULL,
        direction VARCHAR(3) NOT NULL,
        wa_id VARCHAR(120) NULL,
        body TEXT NULL,
        status VARCHAR(20) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_wa (direction, wa_id),
        KEY idx_phone (phone, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Does this text open the rent chat? */
function arw_is_trigger(string $text): bool
{
    return (bool)preg_match('/\b(rent|rental|rents|1\s?-?\s?br|1\s?bed(room)?s?|one\s+bedroom|studio|studios|apartment|flat|monthly|ayla)\b/i', $text);
}

/** The chat's words for one reply: numbered options when there are more than three. */
/** A date typed as 25/12/2026, 25-12-2026, 2026-12-25 or "25 Dec 2026" as Y-m-d, or null. */
function arw_date(string $t): ?string
{
    $t = trim($t);
    if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $t, $m)) {
        return checkdate((int)$m[2], (int)$m[1], (int)$m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : null;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) {
        return strtotime($t) !== false ? $t : null;
    }
    if (preg_match('/^\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4}$/', $t) && ($ts = strtotime($t)) !== false) {
        return date('Y-m-d', $ts);
    }
    return null;
}

function arw_render(array $reply, array $cards, bool $first): array
{
    $messages = $reply['messages'];
    if ($first && $cards) {
        $lines = [];
        foreach ($cards as $c) {
            $lines[] = '- ' . $c['label'] . ($c['building'] !== '' ? ', ' . $c['building'] : '') . ($c['size'] > 0 ? ', ' . $c['size'] . ' sq ft' : '')
                . ': ' . arr_aed((int)$c['asking']) . ' per month (12 months)';
        }
        $lastKey = $messages ? array_key_last($messages) : null;
        $list = implode("\n", $lines);
        if ($lastKey === null) {
            $messages[] = $list;
        } else {
            $messages[$lastKey] .= "\n\n" . $list;
        }
    }
    $choices = $reply['choices'];
    $out = ['texts' => [], 'buttons' => []];
    if (!$choices) {
        $out['texts'] = $messages;
        return $out;
    }
    $last = array_pop($messages);
    $out['texts'] = $messages;
    if (count($choices) <= 3) {
        $out['body'] = (string)$last;
        foreach ($choices as $i => $c) {
            $out['buttons'][] = ['id' => 'c' . $i, 'title' => mb_substr((string)$c['short'], 0, 20)];
        }
    } else {
        $n = [];
        foreach ($choices as $i => $c) {
            $n[] = ($i + 1) . '. ' . $c['label'];
        }
        $out['texts'][] = (string)$last . "\n" . implode("\n", $n) . "\nReply with the number.";
    }
    $hint = '';
    if ($reply['input'] === 'offer') {
        $hint = 'You can also type the monthly rent you have in mind, in AED.';
    } elseif ($reply['input'] === 'night_offer') {
        $hint = 'You can also type the price per night you have in mind, in AED.';
    }
    // The hint rides in the same message, never as one of its own.
    if ($hint !== '') {
        if (isset($out['body'])) {
            $out['body'] .= "\n\n" . $hint;
        } elseif ($out['texts']) {
            $out['texts'][array_key_last($out['texts'])] .= "\n\n" . $hint;
        } else {
            $out['texts'][] = $hint;
        }
    }
    return $out;
}

/**
 * One message in. Returns ['handled' => bool, 'out' => [ ['text'=>..] | ['body'=>..,'buttons'=>[..]] ... ]].
 *
 * @param string $phone digits of the sender
 * @param string $text  what they typed, or the title of the button they pressed
 * @param string $replyId id of the button pressed ('c0'...), or ''
 */
function ars_rent_wa_handle(PDO $conn, string $phone, string $text, string $replyId = ''): array
{
    arw_ensure_tables($conn);
    $phone = preg_replace('/\D/', '', $phone);
    $text = trim($text);
    $row = $conn->prepare("SELECT state, updated_at FROM ars_rent_wa_sessions WHERE phone = ?");
    $row->execute([$phone]);
    $s = $row->fetch(PDO::FETCH_ASSOC);
    $sess = null;
    if ($s && strtotime((string)$s['updated_at']) > time() - 6 * 3600) {
        $sess = json_decode((string)$s['state'], true);
    }
    $lower = mb_strtolower($text);

    // A "NEW BOOKING:" message from a staff number books it; from any other number it is ignored.
    if (ars_wa_booking_is_message($text)) {
        $staff = ars_wa_staff_find($conn, $phone);
        if (!$staff) {
            return ['handled' => false, 'out' => []];
        }
        return ['handled' => true, 'out' => [['text' => ars_wa_booking_book($conn, $staff, $text)]]];
    }

    $save = static function (?array $st) use ($conn, $phone): void {
        if ($st === null) {
            $conn->prepare("DELETE FROM ars_rent_wa_sessions WHERE phone = ?")->execute([$phone]);
            return;
        }
        $conn->prepare("INSERT INTO ars_rent_wa_sessions (phone, state, updated_at) VALUES (?, ?, NOW())
                        ON DUPLICATE KEY UPDATE state = VALUES(state), updated_at = NOW()")->execute([$phone, json_encode($st)]);
    };
    $pack = static function (array $reply, array $st, bool $first) use ($conn): array {
        $r = arw_render($reply, $reply['cards'], !empty($reply['cards']));
        $out = [];
        foreach ($r['texts'] as $t) {
            $out[] = ['text' => (string)$t];
        }
        if (!empty($r['buttons'])) {
            $out[] = ['body' => $r['body'], 'buttons' => $r['buttons']];
        }
        if (!empty($r['hint'])) {
            $out[] = ['text' => $r['hint']];
        }
        return $out;
    };

    if (in_array($lower, ['stop', 'cancel', 'end', 'quit'], true) && $sess) {
        $save(null);
        return ['handled' => true, 'out' => [['text' => 'Okay, I have ended our chat. Message "rent" any time to start again.']]];
    }

    // Not in a chat yet: only a rent word opens one.
    if (!$sess) {
        if (!arw_is_trigger($text)) {
            return ['handled' => false, 'out' => []];
        }
        $st = ['flow' => arr_new_state(), 'choices' => [], 'input' => null, 'lead' => []];
        $reply = ars_rent_flow($conn, $st['flow'], ['action' => 'start'], 'whatsapp');
        $st['choices'] = $reply['choices'];
        $st['input'] = $reply['input'];
        $save($st);
        return ['handled' => true, 'out' => $pack($reply, $st, true)];
    }

    $st = $sess;
    $body = null;

    // Asking for a person: give the reception contact and keep the chat where it is.
    if (preg_match('/\b(reception|receptionist|human|real person|speak to|talk to|someone|call me|agent)\b/i', $text)) {
        return ['handled' => true, 'out' => [['text' => ars_rent_reception_line($conn)]]];
    }

    // A button, a number, or the words of an option.
    $pick = null;
    if ($replyId !== '' && preg_match('/^c(\d+)$/', $replyId, $m) && isset($st['choices'][(int)$m[1]])) {
        $pick = (int)$m[1];
    } elseif ($st['choices'] && preg_match('/^\d{1,2}$/', $lower) && $st['input'] !== 'offer' && isset($st['choices'][(int)$lower - 1])) {
        $pick = (int)$lower - 1;
    } else {
        foreach ($st['choices'] as $i => $c) {
            if ($lower !== '' && ($lower === mb_strtolower((string)$c['label']) || $lower === mb_strtolower((string)$c['short']))) {
                $pick = $i;
                break;
            }
        }
    }

    if ($pick !== null) {
        $c = $st['choices'][$pick];
        $body = ['action' => (string)$c['action'], 'value' => $c['value'] ?? null];
    } elseif ($st['input'] === 'offer' || $st['input'] === 'night_offer') {
        $body = ['action' => $st['input'], 'value' => $text];
    } elseif ($st['input'] === 'night') {
        $n = $st['night'] ?? [];
        if (empty($n['checkin'])) {
            $d = arw_date($text);
            if ($d === null || $d < date('Y-m-d')) {
                return ['handled' => true, 'out' => [['text' => 'What is your check-in date? Please type it like 25/12/2026.']]];
            }
            $st['night'] = ['checkin' => $d];
            $save($st);
            return ['handled' => true, 'out' => [['text' => 'Check-in ' . date('d M Y', strtotime($d)) . '. And your check-out date? (for example 28/12/2026)']]];
        }
        if (empty($n['checkout'])) {
            $d = arw_date($text);
            if ($d === null || $d <= $n['checkin']) {
                return ['handled' => true, 'out' => [['text' => 'Please type a check-out date after your check-in, like 28/12/2026.']]];
            }
            $st['night']['checkout'] = $d;
            $save($st);
            return ['handled' => true, 'out' => [['text' => 'Check-out ' . date('d M Y', strtotime($d)) . '. How many guests?']]];
        }
        if (empty($n['guests'])) {
            $g = preg_match('/^\d{1,2}$/', $lower) ? (int)$lower : 0;
            if ($g < 1 || $g > 20) {
                return ['handled' => true, 'out' => [['text' => 'Please type the number of guests, for example 2.']]];
            }
            $st['night']['guests'] = $g;
        }
        $n = $st['night'];
        $body = ['action' => 'night', 'checkin' => $n['checkin'], 'checkout' => $n['checkout'], 'guests' => $n['guests']];
    } elseif ($st['input'] === 'lead' || $st['input'] === 'night_lead') {
        $lead = $st['lead'];
        if (empty($lead['name'])) {
            $nm = trim(preg_replace('/\s+/', ' ', $text));
            if (mb_strlen($nm) < 2 || mb_strlen($nm) > 100) {
                return ['handled' => true, 'out' => [['text' => 'Please type your name.']]];
            }
            $st['lead']['name'] = $nm;
            $save($st);
            return ['handled' => true, 'out' => [['text' => 'Thank you, ' . explode(' ', $nm)[0] . '. Now please type your Emirates ID number (15 digits, starting with 784).']]];
        }
        $body = ['action' => $st['input'], 'name' => $lead['name'], 'phone' => '+' . $phone, 'emirates_id' => $text];
    } else {
        $reply = arr_flow_reply(['Please choose one of the options. ' . ars_rent_reception_line($conn)], $st['choices']);
        return ['handled' => true, 'out' => $pack($reply, $st, false)];
    }

    $reply = ars_rent_flow($conn, $st['flow'], $body, 'whatsapp');
    $first = false;
    $st['choices'] = $reply['choices'];
    $st['input'] = $reply['input'];
    if (in_array($body['action'], ['restart', 'type', 'pick', 'mode'], true)) {
        $st['lead'] = [];
        $st['night'] = [];
    }
    $done = in_array($body['action'], ['lead', 'night_lead'], true) && !empty($st['flow']['saved']);
    $save($done ? null : $st);
    $out = $pack($reply, $st, $first);
    if ($reply['input'] === 'night' && $body['action'] === 'mode') {
        $out[] = ['text' => 'What is your check-in date? Please type it like 25/12/2026.'];
    }
    return ['handled' => true, 'out' => $out];
}

/** Put the replies on WhatsApp from saifsys, or only in the log while sending is off. Returns the number of messages handled. */
function ars_rent_wa_send(PDO $conn, string $phone, array $out, ?callable $transport = null): int
{
    arw_ensure_tables($conn);
    $live = strtolower(arw_setting('ARS_RENT_WA_SEND')) === 'true'
        && arw_setting('WHATSAPP_ACCESS_TOKEN') !== '' && arw_setting('WHATSAPP_PHONE_NUMBER_ID') !== '';
    $n = 0;
    foreach ($out as $m) {
        $payload = ['messaging_product' => 'whatsapp', 'to' => $phone];
        if (isset($m['buttons'])) {
            $payload['type'] = 'interactive';
            $payload['interactive'] = ['type' => 'button', 'body' => ['text' => $m['body']],
                'action' => ['buttons' => array_map(static fn(array $b): array => ['type' => 'reply', 'reply' => ['id' => $b['id'], 'title' => $b['title']]], $m['buttons'])]];
            $words = $m['body'] . ' [' . implode(' | ', array_column($m['buttons'], 'title')) . ']';
        } else {
            $payload['type'] = 'text';
            $payload['text'] = ['body' => $m['text']];
            $words = $m['text'];
        }
        $status = 'dry_run';
        if ($transport !== null) {
            $status = $transport($payload) ? 'sent' : 'failed';
        } elseif ($live) {
            $status = arw_post_graph($payload) ? 'sent' : 'failed';
        }
        $conn->prepare("INSERT INTO ars_rent_wa_log (phone, direction, body, status) VALUES (?, 'out', ?, ?)")->execute([$phone, mb_substr($words, 0, 4000), $status]);
        $n++;
    }
    return $n;
}

function arw_post_graph(array $payload): bool
{
    $url = 'https://graph.facebook.com/' . arw_setting('WHATSAPP_API_VERSION', 'v25.0') . '/' . arw_setting('WHATSAPP_PHONE_NUMBER_ID') . '/messages';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . arw_setting('WHATSAPP_ACCESS_TOKEN'), 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code >= 200 && $code < 300;
}
