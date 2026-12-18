<?php
/**
 * ARS Assist - rent a 1 bedroom by the month. A public, scripted chat (no AI, no sign-in) that offers the two
 * units in includes/ars_assist_rent_config.php and negotiates the monthly rent inside the limits set there.
 * The visitor's name and phone are saved as a lead (ars_rent_leads) only when a price has been agreed.
 */
declare(strict_types=1);

session_name('ars_rent_chat');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_assist_rent_flow.php';

/** JSON reply of the chat. */
function arr_send(array $reply): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($reply, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $_SESSION['n'] = ($_SESSION['n'] ?? 0) + 1;
    if ($_SESSION['n'] > (int)ars_rent_config()['max_actions_per_session']) {
        arr_send(arr_flow_reply(['We have chatted a lot. ' . ars_rent_reception_line($conn)]));
    }
    $body = json_decode((string)file_get_contents('php://input'), true);
    $_SESSION['rent'] = $_SESSION['rent'] ?? arr_new_state();
    arr_send(ars_rent_flow($conn, $_SESSION['rent'], is_array($body) ? $body : [], (string)($_SERVER['REMOTE_ADDR'] ?? '')));
}

$assistant = (string)ars_rent_config()['assistant_name'];
header('Cache-Control: no-store');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Rent an apartment - ARS</title>
<style>
  :root { --navy:#0F2540; --gold:#C6A15E; --cream:#F7F3EA; --text:#1F2937; }
  * { box-sizing: border-box; }
  body { margin:0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background: var(--cream); color: var(--text); }
  header { background: var(--navy); color:#fff; padding:14px 16px; display:flex; align-items:center; gap:10px; position:sticky; top:0; }
  header .dot { width:36px; height:36px; border-radius:50%; background: var(--gold); color:var(--navy); display:grid; place-items:center; font-weight:700; }
  header small { display:block; opacity:.75; }
  main { max-width: 560px; margin: 0 auto; padding: 14px 12px 40px; }
  .msg { max-width: 86%; padding: 10px 14px; border-radius: 16px; margin: 8px 0; line-height:1.4; white-space: pre-wrap; }
  .bot { background:#fff; border: 1px solid #E5E0D2; border-top-left-radius: 4px; }
  .me { background: var(--navy); color:#fff; margin-left:auto; border-top-right-radius: 4px; }
  .cards { display:grid; gap:10px; margin: 10px 0; }
  .card { background:#fff; border:1px solid #E5E0D2; border-radius:14px; padding:14px; }
  .card h3 { margin:0 0 4px; font-size:17px; }
  .card .price { font-size:20px; font-weight:700; color: var(--navy); }
  .tag { display:inline-block; font-size:12px; padding:2px 8px; border-radius:20px; background:#EEF2F7; margin-right:4px; }
  .choices { display:flex; flex-wrap:wrap; gap:8px; margin:10px 0; }
  button { font: inherit; cursor:pointer; }
  .choice { background:#fff; border:1.5px solid var(--gold); color: var(--navy); border-radius: 22px; padding: 9px 16px; }
  .choice:active { background: var(--gold); }
  .row { display:flex; gap:8px; margin-top:10px; }
  input, textarea { font: inherit; width:100%; padding:11px 12px; border:1.5px solid #D9D2BF; border-radius:12px; background:#fff; }
  .send { background: var(--navy); color:#fff; border:0; border-radius:12px; padding: 0 18px; }
  form.lead { display:grid; gap:8px; margin-top:10px; }
  .hp { position:absolute; left:-9999px; }
  .note { font-size:12px; color:#6B7280; text-align:center; margin-top:18px; }
</style>
</head>
<body>
<header><span class="dot">A</span><div><strong><?= htmlspecialchars($assistant) ?></strong><small>Virtual assistant · ARS</small></div></header>
<main id="chat"></main>
<script>
(function () {
  var chat = document.getElementById('chat');
  var live = null;                       // the interactive tail (choices / input) of the last reply
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; }
  function scroll() { window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' }); }
  function bubble(text, me) { chat.appendChild(el('div', 'msg ' + (me ? 'me' : 'bot'), text)); }
  function money(n) { return 'AED ' + Number(n).toLocaleString('en-US'); }

  function send(payload, shown) {
    if (live) { live.remove(); live = null; }
    if (shown) bubble(shown, true);
    fetch(location.pathname, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
      .then(function (r) { return r.json(); })
      .then(show)
      .catch(function () { bubble('Sorry, something went wrong. Please try again.'); scroll(); });
  }

  function show(r) {
    r.messages.forEach(function (m) { bubble(m, false); });
    live = el('div');
    if (r.cards && r.cards.length) {
      var cards = el('div', 'cards');
      r.cards.forEach(function (c) {
        var d = el('div', 'card');
        d.appendChild(el('h3', '', c.label));
        var tags = el('div');
        tags.appendChild(el('span', 'tag', c.balcony ? 'With balcony' : 'No balcony'));
        if (c.building) tags.appendChild(el('span', 'tag', c.building));
        if (c.size) tags.appendChild(el('span', 'tag', c.size + ' sq ft'));
        d.appendChild(tags);
        d.appendChild(el('div', 'price', money(c.asking) + ' / month'));
        d.appendChild(el('small', '', 'for a 12-month contract'));
        cards.appendChild(d);
      });
      live.appendChild(cards);
    }
    if (r.choices && r.choices.length) {
      var ch = el('div', 'choices');
      r.choices.forEach(function (c) {
        var b = el('button', 'choice', c.label); b.type = 'button';
        b.onclick = function () { send({ action: c.action, value: c.value }, c.label); };
        ch.appendChild(b);
      });
      live.appendChild(ch);
    }
    if (r.input === 'offer') {
      var row = el('div', 'row');
      var inp = el('input'); inp.type = 'number'; inp.inputMode = 'numeric'; inp.placeholder = 'Your monthly offer in AED'; inp.min = '1000';
      var go = el('button', 'send', 'Send'); go.type = 'button';
      var fire = function () { if (inp.value) send({ action: 'offer', value: inp.value }, 'My offer: ' + money(inp.value) + ' per month'); };
      go.onclick = fire; inp.onkeydown = function (e) { if (e.key === 'Enter') fire(); };
      row.appendChild(inp); row.appendChild(go); live.appendChild(row);
    }
    if (r.input === 'lead') {
      var f = el('form', 'lead');
      f.innerHTML = '<input name="name" placeholder="Your name" maxlength="100" required autocomplete="name">' +
        '<input name="phone" type="tel" placeholder="Phone / WhatsApp number" maxlength="20" required autocomplete="tel">' +
        '<input name="emirates_id" placeholder="Emirates ID (784-xxxx-xxxxxxx-x)" maxlength="20" required inputmode="numeric" autocomplete="off">' +
        '<label style="font-size:13px;color:#6B7280">Move-in date (optional)<input name="move_in" type="date"></label>' +
        '<textarea name="note" rows="2" maxlength="300" placeholder="Anything we should know? (optional)"></textarea>' +
        '<input class="hp" name="website" tabindex="-1" autocomplete="off">' +
        '<button class="send" style="padding:12px" type="submit">Reserve it</button>';
      f.onsubmit = function (e) {
        e.preventDefault();
        var d = Object.fromEntries(new FormData(f).entries()); d.action = 'lead';
        send(d, d.name + ' · ' + d.phone);
      };
      live.appendChild(f);
    }
    if (r.input === 'night') {
      var nf = el('form', 'lead');
      var today = new Date().toISOString().slice(0, 10);
      nf.innerHTML = '<label style="font-size:13px;color:#6B7280">Check-in date<input name="checkin" type="date" min="' + today + '" required></label>' +
        '<label style="font-size:13px;color:#6B7280">Check-out date<input name="checkout" type="date" min="' + today + '" required></label>' +
        '<input name="guests" type="number" min="1" max="20" placeholder="Number of guests" required>' +
        '<button class="send" style="padding:12px" type="submit">See the price</button>';
      nf.onsubmit = function (e) {
        e.preventDefault();
        var d = Object.fromEntries(new FormData(nf).entries()); d.action = 'night';
        send(d, d.checkin + ' to ' + d.checkout + ', ' + d.guests + ' guest(s)');
      };
      live.appendChild(nf);
    }
    if (r.input === 'night_offer') {
      var nrow = el('div', 'row');
      var ninp = el('input'); ninp.type = 'number'; ninp.inputMode = 'numeric'; ninp.placeholder = 'Your offer per night in AED'; ninp.min = '20';
      var ngo = el('button', 'send', 'Send'); ngo.type = 'button';
      var nfire = function () { if (ninp.value) send({ action: 'night_offer', value: ninp.value }, 'My offer: ' + money(ninp.value) + ' per night'); };
      ngo.onclick = nfire; ninp.onkeydown = function (e) { if (e.key === 'Enter') nfire(); };
      nrow.appendChild(ninp); nrow.appendChild(ngo); live.appendChild(nrow);
    }
    if (r.input === 'night_lead') {
      var lf = el('form', 'lead');
      lf.innerHTML = '<input name="name" placeholder="Your name" maxlength="100" required autocomplete="name">' +
        '<input name="phone" type="tel" placeholder="Phone / WhatsApp number" maxlength="20" required autocomplete="tel">' +
        '<input name="emirates_id" placeholder="Emirates ID (784-xxxx-xxxxxxx-x)" maxlength="20" required inputmode="numeric" autocomplete="off">' +
        '<textarea name="note" rows="2" maxlength="200" placeholder="Anything we should know? (optional)"></textarea>' +
        '<input class="hp" name="website" tabindex="-1" autocomplete="off">' +
        '<button class="send" style="padding:12px" type="submit">Reserve it</button>';
      lf.onsubmit = function (e) {
        e.preventDefault();
        var d = Object.fromEntries(new FormData(lf).entries()); d.action = 'night_lead';
        send(d, d.name + ' · ' + d.phone);
      };
      live.appendChild(lf);
    }
    chat.appendChild(live);
    scroll();
  }

  chat.appendChild(el('div', 'note', 'This is an automatic assistant, not a person.'));
  send({ action: 'start' });
})();
</script>
</body>
</html>
