<?php
/**
 * Reservations list — Flagship Visual Redesign
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_ds.php';
require_once __DIR__ . '/includes/ars_payment_plan.php';
require_once __DIR__ . '/includes/ars_booking_balance.php';
require_once __DIR__ . '/../../includes/table_sort.php';

$arsCompanyId = arsPageAuth($conn);
$brand = getBrandSettings($conn);
expirePendingBookings($conn, $arsCompanyId);

$statusFilter = $_GET['status'] ?? '';
$view = $_GET['view'] ?? '';
$search = trim($_GET['q'] ?? '');
$dateFrom = $_GET['from'] ?? '';
$dateTo = $_GET['to'] ?? '';
$sourceFilter = $_GET['source'] ?? '';
if (!in_array($sourceFilter, ['direct', 'airbnb'], true)) {
    $sourceFilter = '';
}
$today = date('Y-m-d');
$allowedViews = ['', 'arrivals', 'departures', 'inhouse', 'outstanding'];
if (!in_array($view, $allowedViews, true)) {
    $view = '';
}

if ($view === 'arrivals') {
    $dateFrom = $dateFrom ?: $today;
    $dateTo = $dateTo ?: $today;
}
// Outstanding view owns its own status set — ignore conflicting status filter.
if ($view === 'outstanding') {
    $statusFilter = '';
}

$sql = "
    SELECT b.*, g.first_name, g.last_name, g.phone AS guest_phone, g.email AS guest_email,
           u.unit_number, bl.name AS building_name
    FROM ars_bookings b
    LEFT JOIN ars_guests g ON g.id = b.guest_id
    LEFT JOIN re_units u ON u.id = b.unit_id
    LEFT JOIN re_buildings bl ON bl.id = u.building_id
    WHERE b.company_id = ?
";
$params = [$arsCompanyId];

if ($statusFilter) {
    $sql .= " AND b.status = ?";
    $params[] = $statusFilter;
}
if ($sourceFilter === 'airbnb') {
    $sql .= " AND b.booking_source = 'airbnb'";
} elseif ($sourceFilter === 'direct') {
    $sql .= " AND COALESCE(b.booking_source, 'direct') <> 'airbnb'";
}
if ($search) {
    $sql .= " AND (b.booking_number LIKE ? OR g.first_name LIKE ? OR g.last_name LIKE ? OR u.unit_number LIKE ?)";
    $like = '%' . $search . '%';
    $params = array_merge($params, [$like, $like, $like, $like]);
}
if ($dateFrom && $view !== 'outstanding') {
    $sql .= " AND b.check_in >= ?";
    $params[] = $dateFrom;
}
if ($dateTo && $view !== 'outstanding') {
    $sql .= " AND b.check_out <= ?";
    $params[] = $dateTo;
}
if ($view === 'arrivals') {
    $sql .= " AND b.check_in = ? AND b.status IN ('confirmed','checked_in','pending')";
    $params[] = $today;
} elseif ($view === 'departures') {
    $sql .= " AND b.check_out = ? AND b.status IN ('checked_in','checked_out','confirmed')";
    $params[] = $today;
} elseif ($view === 'inhouse') {
    $sql .= " AND b.status = 'checked_in'";
} elseif ($view === 'outstanding') {
    // Same definition as Command Center payment follow-up. Every active
    // booking is fetched: the saved balance_due misses extension invoices and
    // typed totals, so the balance is worked out below and filtered in PHP.
    $sql .= " AND b.status IN ('confirmed','checked_in')";
}

$sql .= $view === 'outstanding'
    ? " ORDER BY b.check_in ASC"
    : " ORDER BY b.created_at DESC";
$exportCsv = ($_GET['export'] ?? '') === 'csv';
// The screen caps at 200 rows; the export returns every matching reservation.
// Outstanding is not capped, since the cap would land before the filter.
if (!$exportCsv && $view !== 'outstanding') {
    $sql .= " LIMIT 200";
}
$stmt = $conn->prepare($sql);
$stmt->execute($params);
$bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Balances as the booking page shows them. Outstanding means due now: on a
// monthly plan a month still to come is owed but not due, so the row shows
// (and is kept for) only what is due today.
$bookings = ars_booking_rows_apply_balances($conn, $arsCompanyId, $bookings, $view === 'outstanding');
if ($view === 'outstanding') {
    $bookings = array_values(array_filter($bookings, static fn($b) => (float)$b['balance_due'] > 0.009));
    usort($bookings, static fn($a, $b) => [(float)$b['balance_due'], $a['check_in']] <=> [(float)$a['balance_due'], $b['check_in']]);
}

$exportQuery = $_GET;
$exportQuery['export'] = 'csv';
$exportUrl = 'bookings.php?' . http_build_query($exportQuery);

if ($exportCsv) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ars-reservations-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Booking #', 'Source', 'Guest', 'Phone', 'Email', 'Unit', 'Building', 'Check-in', 'Check-out', 'Nights', 'Days Left', 'Rate Type', 'Rate', 'Total', 'Paid', 'Balance', 'Status']);
    foreach ($bookings as $b) {
        $checkIn = !empty($b['check_in']) ? substr((string)$b['check_in'], 0, 10) : '';
        $checkOut = !empty($b['check_out']) ? substr((string)$b['check_out'], 0, 10) : '';
        $nights = ($checkIn !== '' && $checkOut !== '')
            ? (int)(new DateTime($checkIn))->diff(new DateTime($checkOut))->format('%r%a')
            : '';
        $daysLeft = '';
        if ($checkOut !== '' && !in_array($b['status'], ['checked_out', 'completed', 'cancelled', 'expired'], true)) {
            $daysLeft = (int)(new DateTime($today))->diff(new DateTime($checkOut))->format('%r%a');
        }
        fputcsv($out, [
            $b['booking_number'],
            ars_ui_booking_source_label($b['booking_source'] ?? null),
            trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? '')),
            $b['guest_phone'] ?? '',
            $b['guest_email'] ?? '',
            $b['unit_number'] ?? '',
            $b['building_name'] ?? '',
            $checkIn,
            $checkOut,
            $nights,
            $daysLeft,
            !empty($b['display_rate_type']) ? ucfirst($b['display_rate_type']) : '',
            isset($b['display_rate']) ? number_format((float)$b['display_rate'], 2, '.', '') : '',
            number_format((float)($b['total_amount'] ?? 0), 2, '.', ''),
            number_format((float)($b['paid_amount'] ?? 0), 2, '.', ''),
            number_format(max(0, (float)($b['balance_due'] ?? 0)), 2, '.', ''),
            ucfirst(str_replace('_', ' ', (string)$b['status'])),
        ]);
    }
    fclose($out);
    exit;
}

$subtitle = count($bookings) . ' shown · max 200';
if ($view === 'outstanding') {
    $subtitle = count($bookings) . ' with balance due · confirmed & in-house';
}

$pageTitle = 'Reservations';
ars_shell_begin([
    'title' => 'Reservations',
    'subtitle' => $subtitle,
    'breadcrumbs' => [
        ['label' => 'ARS', 'href' => 'index.php'],
        ['label' => 'Reservations'],
    ],
    'actions_html' => ars_ui_button('Export CSV', ['href' => $exportUrl, 'variant' => 'secondary', 'icon' => 'download', 'class' => 'ars-btn-press'])
        . ars_ui_button('New reservation', ['href' => 'booking_add.php', 'icon' => 'plus', 'class' => 'ars-btn-press']),
    'toolbar_html' => ars_ds_segment([
        ['id' => 'all', 'label' => 'All', 'icon' => 'list', 'href' => 'bookings.php', 'active' => $view === '' && $statusFilter === ''],
        ['id' => 'arrivals', 'label' => 'Arrivals', 'icon' => 'log-in', 'href' => 'bookings.php?view=arrivals', 'active' => $view === 'arrivals'],
        ['id' => 'departures', 'label' => 'Departures', 'icon' => 'log-out', 'href' => 'bookings.php?view=departures', 'active' => $view === 'departures'],
        ['id' => 'inhouse', 'label' => 'In-house', 'icon' => 'home', 'href' => 'bookings.php?view=inhouse', 'active' => $view === 'inhouse'],
        ['id' => 'outstanding', 'label' => 'Balances due', 'icon' => 'banknote', 'href' => 'bookings.php?view=outstanding', 'active' => $view === 'outstanding'],
        ['id' => 'pending', 'label' => 'Pending', 'icon' => 'clock', 'href' => 'bookings.php?status=pending', 'active' => $statusFilter === 'pending' && $view === ''],
    ]),
]);
?>

<?php ob_start(); ?>
<form method="get" class="flex flex-wrap items-end gap-3" role="search">
  <div class="min-w-[14rem] flex-1">
    <label class="mb-1.5 block text-ars-xs font-medium text-ars-muted" for="q">Search</label>
    <div class="relative">
      <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-ars-muted"><?= ars_ui_icon('search', ['class' => 'h-4 w-4']) ?></span>
      <input id="q" name="q" value="<?= h($search) ?>" class="w-full min-h-ars-touch rounded-ars-md border border-ars-border bg-ars-bg pl-9 pr-3 text-ars-sm focus:border-ars-ink" placeholder="Booking, guest, unit…">
    </div>
  </div>
  <div>
    <label class="mb-1.5 block text-ars-xs font-medium text-ars-muted" for="status">Status</label>
    <select id="status" name="status" class="min-h-ars-touch rounded-ars-md border border-ars-border bg-ars-bg px-3 text-ars-sm">
      <option value="">All</option>
      <?php foreach (['pending','confirmed','checked_in','checked_out','completed','cancelled','expired'] as $s): ?>
        <option value="<?= h($s) ?>" <?= $statusFilter === $s ? 'selected' : '' ?>><?= h(ucfirst(str_replace('_', ' ', $s))) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label class="mb-1.5 block text-ars-xs font-medium text-ars-muted" for="source">Source</label>
    <select id="source" name="source" class="min-h-ars-touch rounded-ars-md border border-ars-border bg-ars-bg px-3 text-ars-sm">
      <option value="">All</option>
      <option value="direct" <?= $sourceFilter === 'direct' ? 'selected' : '' ?>>ARS</option>
      <option value="airbnb" <?= $sourceFilter === 'airbnb' ? 'selected' : '' ?>>AIR-BNB</option>
    </select>
  </div>
  <div>
    <label class="mb-1.5 block text-ars-xs font-medium text-ars-muted" for="from">From</label>
    <input type="date" id="from" name="from" value="<?= h($dateFrom) ?>" class="min-h-ars-touch rounded-ars-md border border-ars-border bg-ars-bg px-3 text-ars-sm">
  </div>
  <div>
    <label class="mb-1.5 block text-ars-xs font-medium text-ars-muted" for="to">To</label>
    <input type="date" id="to" name="to" value="<?= h($dateTo) ?>" class="min-h-ars-touch rounded-ars-md border border-ars-border bg-ars-bg px-3 text-ars-sm">
  </div>
  <?php if ($view): ?><input type="hidden" name="view" value="<?= h($view) ?>"><?php endif; ?>
  <?= ars_ui_button('Filter', ['type' => 'submit', 'variant' => 'secondary', 'icon' => 'search', 'class' => 'ars-btn-press']) ?>
  <a class="no-underline text-ars-sm font-medium text-ars-ink min-h-ars-touch inline-flex items-center gap-1" href="bookings.php"><?= ars_ui_icon('x', ['class' => 'h-3.5 w-3.5']) ?> Clear</a>
</form>
<?php echo ars_ds_filter_card(ob_get_clean()); ?>

<?php if (!$bookings): ?>
  <?= ars_ui_empty_state('No reservations found', 'Try clearing filters or create a new reservation.', [
      'action_html' => ars_ui_button('New reservation', ['href' => 'booking_add.php', 'icon' => 'plus']),
  ]) ?>
<?php else: ?>
  <?= table_sort_assets() ?>
  <div class="hidden overflow-hidden rounded-ars-lg border border-ars-border bg-ars-surface shadow-ars-sm md:block">
    <div class="overflow-x-auto">
    <table class="ars-data-table min-w-full text-left" data-sortable>
      <caption class="sr-only">Reservations</caption>
      <thead>
        <tr>
          <th>Guest / booking</th>
          <th>Unit</th>
          <th data-sort="date">Stay</th>
          <th class="text-right" data-sort="number">Days left</th>
          <th>Rate type</th>
          <th class="text-right" data-sort="number">Rate</th>
          <th class="text-right" data-sort="number">Total</th>
          <?php if ($view === 'outstanding'): ?><th class="text-right" data-sort="number">Balance</th><?php endif; ?>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($bookings as $b):
            $gName = trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? '')) ?: 'Guest';
            $phone = trim((string)($b['guest_phone'] ?? ''));
            $href = 'booking_view.php?id=' . (int)$b['id'];
            $bal = max(0, (float)($b['balance_due'] ?? 0));
            // Days until planned check-out; stays that have ended show a dash.
            $daysLeft = null;
            if (!empty($b['check_out']) && !in_array($b['status'], ['checked_out', 'completed', 'cancelled', 'expired'], true)) {
                $daysLeft = (int)(new DateTime($today))->diff(new DateTime(substr((string)$b['check_out'], 0, 10)))->format('%r%a');
            }
        ?>
          <tr class="ars-row-clickable" onclick="location.href='<?= h($href) ?>'">
            <td data-sort-value="<?= h($gName) ?>">
              <div class="flex items-center gap-3">
                <?= ars_ds_avatar(ars_ds_guest_initials($b['first_name'] ?? '', $b['last_name'] ?? '')) ?>
                <div class="min-w-0">
                  <div class="truncate font-semibold text-ars-text"><?= h($gName) ?></div>
                  <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-ars-xs text-ars-muted">
                    <span class="font-medium text-ars-ink"><?= h($b['booking_number']) ?></span>
                    <?php if (($b['booking_source'] ?? 'direct') === 'airbnb'): ?><?= ars_ui_airbnb_tag() ?><?php endif; ?>
                    <?php if ($phone !== ''): ?><span><?= h($phone) ?></span><?php endif; ?>
                  </div>
                </div>
              </div>
            </td>
            <td data-sort-value="<?= h($b['unit_number'] ?? '') ?>">
              <div class="font-medium text-ars-text"><?= h($b['unit_number'] ?? '—') ?></div>
              <?php if (!empty($b['building_name'])): ?>
                <div class="mt-0.5 text-ars-xs text-ars-muted"><?= h($b['building_name']) ?></div>
              <?php endif; ?>
            </td>
            <td class="text-ars-muted whitespace-nowrap" data-sort-value="<?= h(substr((string)($b['check_in'] ?? ''), 0, 10)) ?>"><?= h(ars_ds_format_stay($b['check_in'] ?? '', $b['check_out'] ?? '')) ?></td>
            <td class="text-right ars-tabular whitespace-nowrap" data-sort-value="<?= $daysLeft === null ? '' : (int)$daysLeft ?>">
              <?php
              if ($daysLeft === null): ?>—<?php
              elseif ($daysLeft < 0): ?><span class="text-ars-danger font-semibold">Overdue <?= abs($daysLeft) ?>d</span><?php
              elseif ($daysLeft === 0): ?><span class="font-semibold">Today</span><?php
              else: ?><?= $daysLeft ?> <?= $daysLeft === 1 ? 'day' : 'days' ?><?php
              endif; ?>
            </td>
            <?php // Display-only rate from the booking wizard; not part of the total. ?>
            <td class="text-ars-muted whitespace-nowrap" data-sort-value="<?= h($b['display_rate_type'] ?? '') ?>"><?= !empty($b['display_rate_type']) ? h(ucfirst($b['display_rate_type'])) : '—' ?></td>
            <td class="text-right ars-tabular whitespace-nowrap" data-sort-value="<?= isset($b['display_rate']) ? h((string)(float)$b['display_rate']) : '' ?>"><?= isset($b['display_rate']) ? formatArsAmount($b['display_rate']) : '—' ?></td>
            <td class="text-right ars-tabular font-semibold whitespace-nowrap" data-sort-value="<?= h((string)(float)($b['total_amount'] ?? 0)) ?>"><?= formatArsAmount($b['total_amount']) ?></td>
            <?php if ($view === 'outstanding'): ?>
            <td class="text-right ars-tabular font-semibold whitespace-nowrap text-ars-danger" data-sort-value="<?= h((string)$bal) ?>"><?= formatArsAmount($bal) ?></td>
            <?php endif; ?>
            <td data-sort-value="<?= h(ucfirst(str_replace('_', ' ', (string)$b['status']))) ?>">
              <?= ars_ui_status_badge('booking', $b['status']) ?>
              <?php if ($b['status'] !== 'cancelled'): ?>
                <div class="mt-2"><a href="rental_contract.php?action=create_from_booking&amp;booking_id=<?= (int)$b['id'] ?>" class="btn btn-sm" style="background:#c4b5fd;color:#4c1d95;border:none;padding:.3rem .75rem;white-space:nowrap;font-weight:600;" title="Create a rental contract draft from this reservation" onclick="event.stopPropagation()"><i class="bi bi-file-earmark-text me-1"></i>Create Rental Contract</a>
                    <a href="rental_contract.php?action=create_from_booking&amp;booking_id=<?= (int)$b['id'] ?>&amp;template=night_stay" class="btn btn-sm" style="background:#bae6fd;color:#075985;border:none;padding:.3rem .75rem;white-space:nowrap;font-weight:600;" title="Create a night stay contract draft from this reservation" onclick="event.stopPropagation()"><i class="bi bi-moon-stars me-1"></i>Night Stay Contract</a></div>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>

  <div class="space-y-2 md:hidden">
    <?php foreach ($bookings as $b):
        $gName = trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? '')) ?: 'Guest';
    ?>
      <a href="booking_view.php?id=<?= (int)$b['id'] ?>" class="ars-interactive block rounded-ars-lg border border-ars-border bg-ars-surface p-4 no-underline text-inherit shadow-ars-sm">
        <div class="flex items-start gap-3">
          <?= ars_ds_avatar(ars_ds_guest_initials($b['first_name'] ?? '', $b['last_name'] ?? '')) ?>
          <div class="min-w-0 flex-1">
            <div class="flex justify-between gap-2">
              <span class="font-semibold text-ars-text"><?= h($gName) ?></span>
              <?= ars_ui_status_badge('booking', $b['status']) ?>
            </div>
            <div class="mt-1 flex items-center gap-2 text-ars-xs font-medium text-ars-ink"><?= h($b['booking_number']) ?><?php if (($b['booking_source'] ?? 'direct') === 'airbnb'): ?><?= ars_ui_airbnb_tag() ?><?php endif; ?></div>
            <div class="mt-1.5 text-ars-sm text-ars-muted"><?= h($b['unit_number'] ?? '') ?><?= !empty($b['building_name']) ? ' · ' . h($b['building_name']) : '' ?></div>
            <div class="mt-0.5 flex flex-wrap justify-between gap-2 text-ars-xs text-ars-muted">
              <span><?= h(ars_ds_format_stay($b['check_in'] ?? '', $b['check_out'] ?? '')) ?></span>
              <span class="ars-tabular font-semibold text-ars-text"><?= formatArsAmount($b['total_amount']) ?></span>
            </div>
            <?php if ($view === 'outstanding' && (float)($b['balance_due'] ?? 0) > 0.009): ?>
            <div class="mt-1 text-ars-xs font-semibold text-ars-danger">Balance <?= formatArsAmount($b['balance_due']) ?></div>
            <?php endif; ?>
          </div>
        </div>
      </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php ars_shell_end(); ?>
