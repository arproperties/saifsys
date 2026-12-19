<?php
/**
 * ARS: New booking from a WhatsApp "NEW BOOKING:" message.
 * Paste the message -> a preview of what was read and what is wrong -> "Continue" opens the New reservation
 * form already filled in. The booking itself is saved from that form, as always. The only thing saved here is
 * a new guest, when no guest has this phone or email, and only when Continue is pressed.
 */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_availability.php';
require_once __DIR__ . '/includes/ars_permissions.php';
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_whatsapp_booking.php';

$arsCompanyId = arsPageAuth($conn);
$userId = current_user_id();

$text = '';
$parsed = $guest = $units = $conf = null;
$unit = null;
$blocking = [];
$notes = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $text = (string)($_POST['message'] ?? '');
    $action = (string)($_POST['action'] ?? 'preview');
    $parsed = ars_wa_booking_parse($text);
    $f = $parsed['fields'];
    $blocking = $parsed['errors'];

    if ($f['unit'] !== '') {
        $units = ars_wa_booking_find_units($conn, $arsCompanyId, $f['unit']);
        if (count($units) === 0) {
            $blocking[] = 'No short-term unit with the number "' . $f['unit'] . '".';
        } elseif (count($units) > 1) {
            $blocking[] = 'Unit "' . $f['unit'] . '" is in more than one building (' . implode(', ', array_column($units, 'building_name')) . ').';
        } else {
            $unit = $units[0];
        }
    }
    if ($f['phone'] !== '' || $f['email'] !== '') {
        $guest = ars_wa_booking_find_guest($conn, $arsCompanyId, $f['phone'], $f['email']);
    }
    if ($unit && $f['check_in'] && $f['check_out'] && $f['nights'] > 0) {
        $conf = ars_wa_booking_conflicts($conn, (int)$unit['id'], $f['check_in'], $f['check_out'], $f['internal_notes']);
        if ($conf['unavailable']) $notes[] = ['danger', 'Unit ' . $f['unit'] . ' is not free for these nights: ' . implode(', ', $conf['unavailable'])];
        if ($conf['same_code']) $notes[] = ['danger', 'A booking with this Airbnb code already exists: ' . implode(', ', $conf['same_code'])];
    }
    if ($unit && empty($unit['nightly_rate']) && $f['pricing_mode'] === 'nightly' && $f['rate_override'] === null) {
        $blocking[] = 'The unit has no default nightly rate and the message gives none.';
    }
    if ($f['pricing_mode'] === 'nightly' && $f['rate_override'] !== null && $f['nights'] > 0) {
        $notes[] = ['info', 'Nightly rate AED ' . number_format($f['rate_override'], 2) . ' x ' . $f['nights'] . ' nights = AED '
            . number_format($f['rate_override'] * $f['nights'], 2) . ' before VAT and discounts. Check this is the amount you expect.'];
    }

    if ($action === 'continue' && !$blocking && empty($conf['unavailable']) && empty($conf['same_code'])) {
        try {
            if (!$guest) {
                [$fn, $ln] = ars_wa_booking_split_name($f['guest_name']);
                $conn->prepare('INSERT INTO ars_guests (company_id, first_name, last_name, email, phone) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$arsCompanyId, mb_substr($fn, 0, 100), mb_substr($ln, 0, 100), $f['email'] !== '' ? $f['email'] : null, $f['phone'] !== '' ? $f['phone'] : null]);
                $guestId = (int)$conn->lastInsertId();
            } else {
                $guestId = (int)$guest['id'];
                if (empty($guest['is_active'])) {
                    $conn->prepare('UPDATE ars_guests SET is_active = 1 WHERE id = ? AND company_id = ?')->execute([$guestId, $arsCompanyId]);
                }
            }
            $q = [
                'wa' => 1, 'unit_id' => (int)$unit['id'], 'guest_id' => $guestId,
                'check_in' => $f['check_in'], 'check_out' => $f['check_out'],
                'num_guests' => $f['guests'], 'booking_source' => $f['booking_source'],
                'pricing_mode' => $f['pricing_mode'], 'vat_mode' => $f['vat_mode'],
                'deposit_amount' => $f['deposit_amount'], 'deposit_currency' => $f['deposit_currency'],
                'special_requests' => $f['special_requests'], 'internal_notes' => $f['internal_notes'],
            ];
            if ($f['pricing_mode'] === 'nightly' && $f['rate_override'] !== null) $q['rate_override'] = $f['rate_override'];
            if ($f['pricing_mode'] !== 'nightly' && $f['manual_total_amount'] !== null) $q['manual_total_amount'] = $f['manual_total_amount'];
            if ($f['deposit_fx_rate'] !== null) $q['deposit_fx_rate'] = $f['deposit_fx_rate'];
            if ($f['discount_type'] !== '') { $q['manual_discount_type'] = $f['discount_type']; $q['manual_discount_value'] = $f['discount_value']; }
            header('Location: booking_add.php?' . http_build_query($q));
            exit;
        } catch (Throwable $e) {
            error_log('ARS WhatsApp booking: ' . $e->getMessage());
            $blocking[] = 'Could not add the guest: ' . $e->getMessage();
        }
    }
}

ars_shell_begin([
    'title' => 'New booking from WhatsApp',
    'breadcrumbs' => [
        ['label' => 'ARS', 'href' => 'index.php'],
        ['label' => 'Bookings', 'href' => 'bookings.php'],
        ['label' => 'From WhatsApp'],
    ],
    'legacy_bootstrap' => true,
]);
$row = static fn(string $k, string $v, string $cls = ''): string =>
    '<tr><th class="text-muted fw-normal" style="width:34%">' . h($k) . '</th><td class="' . $cls . '">' . $v . '</td></tr>';
?>
<div class="row g-4">
  <div class="col-lg-5">
    <form method="POST" class="ars-card p-3">
      <?php csrf_field(); ?>
      <input type="hidden" name="action" value="preview">
      <label class="form-label fw-semibold" for="waMsg">Paste the NEW BOOKING message</label>
      <textarea name="message" id="waMsg" class="form-control" rows="16" placeholder="NEW BOOKING:&#10;Guest Name: &#10;Guest Phone: &#10;Guest Email (if any): &#10;Unit No.: &#10;Check-in (date &amp; time): &#10;Check-out (date &amp; time): &#10;Rate Type: Nightly&#10;Rate (AED): &#10;No. of Guests: &#10;Security Deposit (AED): &#10;Source: &#10;Notes: "><?= h($text) ?></textarea>
      <button class="btn btn-primary mt-3">Read message</button>
      <p class="small text-muted mt-2 mb-0">Nothing is saved by reading. You see what was understood first.</p>
    </form>
  </div>

  <div class="col-lg-7">
  <?php if ($parsed): $f = $parsed['fields']; ?>
    <div class="ars-card p-3">
      <h2 class="h6 mb-3">What was read</h2>
      <?php foreach ($blocking as $e): ?><div class="alert alert-danger py-2 mb-2"><?= h($e) ?></div><?php endforeach; ?>
      <?php foreach ($parsed['warnings'] as $w): ?><div class="alert alert-warning py-2 mb-2"><?= h($w) ?></div><?php endforeach; ?>
      <?php foreach ($notes as [$kind, $msg]): ?><div class="alert alert-<?= h($kind) ?> py-2 mb-2"><?= h($msg) ?></div><?php endforeach; ?>
      <table class="table table-sm mb-3"><tbody>
        <?= $row('Unit', $unit ? h($unit['unit_number'] . ($unit['building_name'] ? ' · ' . $unit['building_name'] : '')) : '<span class="text-danger">not found</span>') ?>
        <?= $row('Guest', h($f['guest_name']) . ' · ' . h($f['phone']) . ($f['email'] !== '' ? ' · ' . h($f['email']) : '')) ?>
        <?= $row('Guest record', $guest ? 'Existing guest: ' . h(trim($guest['first_name'] . ' ' . $guest['last_name'])) . ' (' . h((string)$guest['phone']) . ')' : 'New guest, added when you press Continue') ?>
        <?= $row('Stay', $f['check_in'] && $f['check_out'] ? h($f['check_in'] . ' → ' . $f['check_out']) . ($f['nights'] ? ' · ' . (int)$f['nights'] . ' nights' : '') : '<span class="text-danger">unclear</span>') ?>
        <?= $row('Times in message', h(($f['check_in_time'] ?: '-') . ' / ' . ($f['check_out_time'] ?: '-')) . ' <span class="text-muted small">(not stored on the booking)</span>') ?>
        <?= $row('Guests', (int)$f['guests']) ?>
        <?= $row('Price', $f['pricing_mode'] === 'nightly'
            ? ($f['rate_override'] !== null ? 'AED ' . number_format($f['rate_override'], 2) . ' per night' : 'unit default nightly rate')
            : h($f['pricing_mode'] === 'monthly_package' ? 'Monthly package' : 'Manual total') . ': AED ' . number_format((float)$f['manual_total_amount'], 2)) ?>
        <?= $row('VAT', h($f['vat_mode'])) ?>
        <?= $row('Source', $f['booking_source'] === 'airbnb' ? 'Airbnb' : 'Direct (ARS)') ?>
        <?= $row('Security deposit', $f['deposit_amount'] > 0 ? h(number_format($f['deposit_amount'], 2) . ' ' . $f['deposit_currency']) : 'none') ?>
        <?= $row('Discount', $f['discount_type'] !== '' ? h($f['discount_value'] . ($f['discount_type'] === 'percentage' ? '%' : ' AED')) : 'none') ?>
        <?= $row('Internal notes', h($f['internal_notes'])) ?>
        <?= $row('Special requests', h($f['special_requests'])) ?>
      </tbody></table>

      <?php $canContinue = !$blocking && empty($conf['unavailable']) && empty($conf['same_code']); ?>
      <form method="POST">
        <?php csrf_field(); ?>
        <input type="hidden" name="action" value="continue">
        <input type="hidden" name="message" value="<?= h($text) ?>">
        <button class="btn btn-success" <?= $canContinue ? '' : 'disabled' ?>>Continue: open the New reservation form</button>
        <span class="small text-muted ms-2">The booking is saved from that form, after you check it.</span>
      </form>
    </div>
  <?php endif; ?>
  </div>
</div>
<?php ars_shell_end();
