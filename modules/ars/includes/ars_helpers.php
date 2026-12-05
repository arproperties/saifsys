<?php
/**
 * ARS Home Rentals — Shared Helpers
 */

if (!function_exists('h')) {
    /** HTML-escape helper used across ARS pages (shell + legacy layouts). */
    function h($s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('getBrandSettings')) {
    require_once dirname(__DIR__, 3) . '/includes/branding.php';
}
require_once __DIR__ . '/ars_guest_notifications.php';
require_once __DIR__ . '/ars_financial_core_version.php';

function getArsCompanyId(PDO $conn): int {
    static $id = null;
    if ($id !== null) return $id;
    $stmt = $conn->prepare("SELECT id FROM companies WHERE code = 'ARS' AND is_active = 1 LIMIT 1");
    $stmt->execute();
    $id = (int) ($stmt->fetchColumn() ?: 0);
    return $id;
}

function getArsSettings(PDO $conn, ?int $companyId = null): array {
    arsEnsureBookingNotificationSettings($conn);
    $cid = $companyId ?: getArsCompanyId($conn);
    $stmt = $conn->prepare("SELECT * FROM ars_company_settings WHERE company_id = ? LIMIT 1");
    $stmt->execute([$cid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return [
            'company_id' => $cid,
            'pending_expiry_hours' => 24,
            'default_vat_rate' => 5.00,
            'default_check_in_time' => '15:00:00',
            'default_check_out_time' => '12:00:00',
            'cleaning_company_id' => null,
            'default_cleaning_fee' => 0.00,
            'default_worker_id' => null,
            'default_driver_id' => null,
            'currency' => 'AED',
            'booking_notification_emails' => '',
            'stripe_enabled' => 0,
            'stripe_mode' => 'test',
            'stripe_publishable_key_test' => '',
            'stripe_secret_key_test_enc' => '',
            'stripe_webhook_secret_test_enc' => '',
            'stripe_publishable_key_live' => '',
            'stripe_secret_key_live_enc' => '',
            'stripe_webhook_secret_live_enc' => '',
            'stripe_default_currency' => 'AED',
            'stripe_payment_policy' => 'full',
            'stripe_deposit_percentage' => 20.00,
            'stripe_auto_confirm' => 0,
            'stripe_success_url' => '',
            'stripe_failed_url' => '',
        ];
    }
    return $row;
}

function arsEnsureBookingNotificationSettings(PDO $conn): void {
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        $stmt = $conn->query("SHOW COLUMNS FROM ars_company_settings LIKE 'booking_notification_emails'");
        if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
            $conn->exec("ALTER TABLE ars_company_settings ADD COLUMN booking_notification_emails TEXT NULL AFTER currency");
        }
    } catch (Throwable $e) {
        error_log('ARS settings migration failed: ' . $e->getMessage());
    }

    arsEnsureDocumentBrandingSettings($conn);
}

/** Additive columns for PDF document branding (Wave A). */
function arsEnsureDocumentBrandingSettings(PDO $conn): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $cols = [
        'doc_brand_name' => "VARCHAR(160) NULL",
        'doc_brand_address' => "TEXT NULL",
        'doc_brand_email' => "VARCHAR(160) NULL",
        'doc_brand_phone' => "VARCHAR(60) NULL",
        'doc_brand_trn' => "VARCHAR(60) NULL",
        'doc_brand_logo_path' => "VARCHAR(500) NULL",
        'doc_brand_primary_color' => "VARCHAR(7) NULL",
        'doc_brand_accent_color' => "VARCHAR(7) NULL",
    ];
    foreach ($cols as $name => $def) {
        try {
            $stmt = $conn->query("SHOW COLUMNS FROM ars_company_settings LIKE " . $conn->quote($name));
            if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
                $conn->exec("ALTER TABLE ars_company_settings ADD COLUMN {$name} {$def}");
            }
        } catch (Throwable $e) {
            error_log('ARS doc branding column ' . $name . ': ' . $e->getMessage());
        }
    }
}

/**
 * Next free booking number for this year (ARS-YY-NNNNN).
 * Uses the highest number already issued, not a row count: uq_booking_number is
 * global across companies, and a count goes backwards when a booking is deleted,
 * re-issuing a number that is still in use.
 */
function generateBookingNumber(PDO $conn, int $companyId): string {
    $prefix = 'ARS-' . date('y') . '-';
    $stmt = $conn->prepare("
        SELECT COALESCE(MAX(CAST(SUBSTRING(booking_number, ?) AS UNSIGNED)), 0)
        FROM ars_bookings
        WHERE booking_number LIKE ?
          AND booking_number REGEXP ?
    ");
    $stmt->execute([strlen($prefix) + 1, $prefix . '%', '^' . $prefix . '[0-9]+$']);
    $seq = (int) $stmt->fetchColumn() + 1;

    // Belt and braces: step past any number already taken (e.g. a concurrent save).
    $exists = $conn->prepare("SELECT 1 FROM ars_bookings WHERE booking_number = ? LIMIT 1");
    for ($i = 0; $i < 50; $i++, $seq++) {
        $candidate = $prefix . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
        $exists->execute([$candidate]);
        if (!$exists->fetchColumn()) {
            return $candidate;
        }
    }
    return $prefix . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
}

function formatArsAmount($amount, string $currency = 'AED'): string {
    return $currency . ' ' . number_format((float) $amount, 2);
}

/**
 * Expire pending bookings past their expires_at.
 * Called on page load of booking-related pages (no cron needed).
 */
function expirePendingBookings(PDO $conn, int $companyId): int {
    ars_guest_notifications_ensure_schema($conn);
    $expiredRows = [];
    $pick = $conn->prepare("
        SELECT id, guest_id, booking_number
        FROM ars_bookings
        WHERE company_id = ?
          AND status = 'pending'
          AND expires_at IS NOT NULL
          AND expires_at < NOW()
          AND COALESCE(is_historical, 0) = 0
    ");
    $pick->execute([$companyId]);
    $expiredRows = $pick->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $stmt = $conn->prepare("
        UPDATE ars_bookings
        SET status = 'expired', updated_at = NOW()
        WHERE company_id = ?
          AND status = 'pending'
          AND expires_at IS NOT NULL
          AND expires_at < NOW()
          AND COALESCE(is_historical, 0) = 0
    ");
    $stmt->execute([$companyId]);
    $affected = $stmt->rowCount();

    if ($affected > 0 && $expiredRows) {
        foreach ($expiredRows as $row) {
            $bookingId = (int)($row['id'] ?? 0);
            $guestId = (int)($row['guest_id'] ?? 0);
            if ($bookingId <= 0 || $guestId <= 0) {
                continue;
            }
            ars_guest_notification_create($conn, [
                'company_id' => $companyId,
                'guest_id' => $guestId,
                'booking_id' => $bookingId,
                'event_type' => 'booking_expired',
                'title' => 'Booking request expired',
                'message' => 'Booking ' . (string)($row['booking_number'] ?? ('#' . $bookingId)) . ' expired before payment/confirmation.',
                'cta_route' => '/guest/bookings/' . $bookingId,
            ]);
        }
    }

    return $affected;
}

/**
 * Whether a unit is occupied/unavailable *today* — a booking (confirmed,
 * checked-in, or pending) covering today, or a manual/maintenance block
 * covering today. This is the single source of truth for locking the
 * unit's "Listed on Portal" flag.
 *
 * @return array{occupied: bool, reason: string}
 */
function ars_unit_occupancy_lock(PDO $conn, int $unitId, int $companyId): array {
    $stmt = $conn->prepare("
        SELECT status
        FROM ars_bookings
        WHERE unit_id = ? AND company_id = ?
          AND status IN ('confirmed','checked_in','pending')
          AND check_in <= CURDATE() AND COALESCE(actual_check_out, check_out) > CURDATE()
        ORDER BY FIELD(status, 'checked_in','confirmed','pending')
        LIMIT 1
    ");
    $stmt->execute([$unitId, $companyId]);
    $bookingStatus = $stmt->fetchColumn();

    $stmt = $conn->prepare("
        SELECT reason FROM ars_blocked_dates
        WHERE unit_id = ? AND company_id = ?
          AND start_date <= CURDATE() AND end_date >= CURDATE()
        LIMIT 1
    ");
    $stmt->execute([$unitId, $companyId]);
    $blockedReason = $stmt->fetchColumn();

    if ($blockedReason !== false) {
        return ['occupied' => true, 'reason' => 'Blocked' . ($blockedReason ? ' — ' . $blockedReason : '')];
    }
    if ($bookingStatus !== false) {
        $reason = match ($bookingStatus) {
            'checked_in' => 'Guest currently checked in',
            'confirmed'  => 'Reserved for today\'s arrival',
            'pending'    => 'Pending booking holds today',
            default      => 'Unit currently unavailable',
        };
        return ['occupied' => true, 'reason' => $reason];
    }
    return ['occupied' => false, 'reason' => ''];
}

/**
 * If the unit is currently occupied/blocked and still flagged as listed,
 * flip is_listed off so it drops off the public portal immediately —
 * called whenever occupancy can newly start (check-in, booking confirm/
 * create, block creation) as well as when the edit page loads.
 */
function ars_unit_enforce_portal_lock(PDO $conn, int $unitId, int $companyId): bool {
    $lock = ars_unit_occupancy_lock($conn, $unitId, $companyId);
    if (!$lock['occupied']) {
        return false;
    }
    // Matched by id only: re_units.company_id can be the real-estate company
    // that owns shared inventory, which differs from the ARS company id used
    // to scope ars_bookings/ars_blocked_dates above (see ars_short_term_units_where).
    $stmt = $conn->prepare("UPDATE re_units SET is_listed = 0 WHERE id = ? AND is_listed = 1");
    $stmt->execute([$unitId]);
    return $stmt->rowCount() > 0;
}

function arsBookingStatusBadge(string $status): string {
    $map = [
        'pending'     => '<span class="ars-badge pending"><i class="bi bi-clock-fill"></i> Pending</span>',
        'confirmed'   => '<span class="ars-badge confirmed"><i class="bi bi-check-circle-fill"></i> Confirmed</span>',
        'checked_in'  => '<span class="ars-badge check-in"><i class="bi bi-box-arrow-in-right"></i> Checked In</span>',
        'checked_out' => '<span class="ars-badge check-out"><i class="bi bi-box-arrow-right"></i> Checked Out</span>',
        'completed'   => '<span class="ars-badge booked"><i class="bi bi-check2-all"></i> Completed</span>',
        'cancelled'   => '<span class="ars-badge cancelled"><i class="bi bi-x-circle-fill"></i> Cancelled</span>',
        'expired'     => '<span class="ars-badge expired"><i class="bi bi-hourglass-bottom"></i> Expired</span>',
    ];
    return $map[$status] ?? '<span class="ars-badge">' . htmlspecialchars($status) . '</span>';
}

function arsPaymentStatusBadge(string $status): string {
    $map = [
        'unpaid'   => '<span class="badge bg-danger">Unpaid</span>',
        'partial'  => '<span class="badge bg-warning text-dark">Partial</span>',
        'paid'     => '<span class="badge bg-success">Paid</span>',
        'refunded' => '<span class="badge bg-secondary">Refunded</span>',
        'failed'   => '<span class="badge bg-danger">Failed</span>',
    ];
    return $map[$status] ?? '<span class="badge bg-secondary">' . htmlspecialchars($status) . '</span>';
}

/**
 * Fetch all journal entries related to a booking (revenue, payments, deposits, reversals).
 * Returns structured array for the Accounting Trail display.
 */
function ars_get_booking_journals(PDO $conn, int $bookingId, array $paymentIds = []): array {
    $journals = [];

    $refPairs = [['ars_booking', $bookingId]];
    foreach ($paymentIds as $pid) {
        $refPairs[] = ['ars_payment', (int)$pid];
    }
    $refPairs[] = ['ars_deposit', $bookingId];
    $refPairs[] = ['ars_deposit_refund', $bookingId];
    $refPairs[] = ['ars_deposit_settlement', $bookingId];

    // Phase 2B adapter: revenue/payment/deposit journals reference Option B documents, not ars_booking.
    $extraJournalIds = [];
    try {
        $chk = $conn->query("SHOW TABLES LIKE 'ars_financial_documents'");
        if ($chk && $chk->fetchColumn()) {
            $ds = $conn->prepare("
                SELECT id, journal_id, reversal_journal_id
                FROM ars_financial_documents
                WHERE booking_id = ?
            ");
            $ds->execute([$bookingId]);
            foreach ($ds->fetchAll(PDO::FETCH_ASSOC) as $doc) {
                $refPairs[] = ['ars_financial_document', (int)$doc['id']];
                if (!empty($doc['journal_id'])) {
                    $extraJournalIds[] = (int)$doc['journal_id'];
                }
                if (!empty($doc['reversal_journal_id'])) {
                    $extraJournalIds[] = (int)$doc['reversal_journal_id'];
                }
            }
        }
    } catch (Throwable $e) {
        // Tables may be absent when adapter is not installed.
    }

    // Also include journals linked directly on the booking row (legacy + adapter).
    try {
        $bs = $conn->prepare("
            SELECT journal_id, deposit_journal_id, deposit_refund_journal_id, deposit_settlement_journal_id
            FROM ars_bookings WHERE id = ? LIMIT 1
        ");
        $bs->execute([$bookingId]);
        $bRow = $bs->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (['journal_id', 'deposit_journal_id', 'deposit_refund_journal_id', 'deposit_settlement_journal_id'] as $col) {
            if (!empty($bRow[$col])) {
                $extraJournalIds[] = (int)$bRow[$col];
            }
        }
    } catch (Throwable $e) {
        // Older schemas may lack settlement column.
    }

    $orClauses = [];
    $params = [];
    foreach ($refPairs as [$rType, $rId]) {
        $orClauses[] = "(h.reference_type = ? AND h.reference_id = ?)";
        $params[] = $rType;
        $params[] = $rId;
    }

    $extraJournalIds = array_values(array_unique(array_filter($extraJournalIds)));
    if ($extraJournalIds) {
        $placeholders = implode(',', array_fill(0, count($extraJournalIds), '?'));
        $orClauses[] = "h.id IN ($placeholders)";
        foreach ($extraJournalIds as $jid) {
            $params[] = $jid;
        }
    }

    if (empty($orClauses)) return [];

    $sql = "SELECT h.* FROM re_journal_headers h WHERE (" . implode(' OR ', $orClauses) . ") ORDER BY h.journal_date, h.id";
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $headers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $reversalIds = array_filter(array_column($headers, 'reversal_journal_id'));
    if ($reversalIds) {
        $placeholders = implode(',', array_fill(0, count($reversalIds), '?'));
        $stmt = $conn->prepare("SELECT * FROM re_journal_headers WHERE id IN ($placeholders) ORDER BY journal_date, id");
        $stmt->execute(array_values($reversalIds));
        $reversals = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $headers = array_merge($headers, $reversals);
    }

    $seen = [];
    foreach ($headers as $h) {
        if (isset($seen[$h['id']])) continue;
        $seen[$h['id']] = true;

        $lines = $conn->prepare("
            SELECT l.*, a.account_code, a.account_name
            FROM re_journal_lines l
            LEFT JOIN re_chart_of_accounts a ON a.id = l.account_id
            WHERE l.journal_id = ?
            ORDER BY l.id
        ");
        $lines->execute([$h['id']]);

        $typeLabel = 'Journal';
        $refType = (string)($h['reference_type'] ?? '');
        $jType = (string)($h['journal_type'] ?? '');
        if ($refType === 'ars_booking') $typeLabel = 'Revenue';
        elseif ($refType === 'ars_payment') $typeLabel = 'Payment';
        elseif ($refType === 'ars_deposit') $typeLabel = 'Deposit Received';
        elseif ($refType === 'ars_deposit_refund') $typeLabel = 'Deposit Refund';
        elseif ($refType === 'ars_deposit_settlement') $typeLabel = 'Deposit Settlement';
        elseif ($refType === 'ars_financial_document') {
            if ($jType === 'invoice' || $jType === 'revenue') $typeLabel = 'Invoice / Revenue';
            elseif ($jType === 'payment') $typeLabel = 'Payment';
            elseif ($jType === 'deposit') $typeLabel = 'Deposit';
            elseif ($jType === 'refund') $typeLabel = 'Refund';
            else $typeLabel = 'Financial Document';
        }
        elseif ($jType === 'reversal') $typeLabel = 'Reversal';

        $status = 'Draft';
        if (!empty($h['is_reversed'])) $status = 'Reversed';
        elseif (!empty($h['is_posted'])) $status = 'Posted';

        $journals[] = [
            'id' => (int)$h['id'],
            'journal_number' => $h['journal_number'] ?? '',
            'type_label' => $typeLabel,
            'journal_type' => $h['journal_type'] ?? '',
            'reference_type' => $h['reference_type'] ?? '',
            'date' => $h['journal_date'] ?? '',
            'status' => $status,
            'is_posted' => !empty($h['is_posted']),
            'is_reversed' => !empty($h['is_reversed']),
            'total_debit' => (float)($h['total_debit'] ?? 0),
            'description' => $h['description'] ?? '',
            'lines' => $lines->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    usort($journals, fn($a, $b) => $a['id'] <=> $b['id']);
    return $journals;
}

function arsPricingRuleTypeBadge(string $type): string {
    $map = [
        'seasonal'        => '<span class="badge bg-primary"><i class="bi bi-sun me-1"></i>Seasonal</span>',
        'weekend'         => '<span class="badge bg-warning text-dark"><i class="bi bi-calendar-week me-1"></i>Weekend</span>',
        'length_discount' => '<span class="badge bg-success"><i class="bi bi-percent me-1"></i>Length Discount</span>',
        'minimum_stay'    => '<span class="badge bg-danger"><i class="bi bi-calendar-minus me-1"></i>Min Stay</span>',
    ];
    return $map[$type] ?? '<span class="badge bg-secondary">' . htmlspecialchars($type) . '</span>';
}

function arsFormatRuleValue(array $rule): string {
    $type = $rule['rule_type'] ?? '';
    if ($type === 'seasonal' || $type === 'weekend') {
        if ($rule['rate_amount'] !== null && (float)$rule['rate_amount'] > 0) {
            return 'AED ' . number_format((float)$rule['rate_amount'], 2) . '/night';
        }
        if ($rule['rate_modifier'] !== null) {
            $mod = (float)$rule['rate_modifier'];
            return ($mod >= 0 ? '+' : '') . number_format($mod, 1) . '%';
        }
        return '—';
    }
    if ($type === 'length_discount') {
        $pct = (float)($rule['discount_percent'] ?? 0);
        $min = (int)($rule['min_nights'] ?? 0);
        return $min . '+ nights → ' . number_format($pct, 1) . '% off';
    }
    if ($type === 'minimum_stay') {
        return (int)($rule['min_nights'] ?? 0) . ' nights min';
    }
    return '—';
}

function arsMaintenancePriorityBadge(string $priority): string {
    $map = [
        'low'    => '<span class="badge bg-secondary">Low</span>',
        'medium' => '<span class="badge bg-info text-dark">Medium</span>',
        'high'   => '<span class="badge bg-warning text-dark">High</span>',
        'urgent' => '<span class="badge bg-danger">Urgent</span>',
    ];
    return $map[$priority] ?? '<span class="badge bg-secondary">' . htmlspecialchars($priority) . '</span>';
}

function arsMaintenanceStatusBadge(string $status): string {
    $map = [
        'pending'     => '<span class="badge bg-warning text-dark"><i class="bi bi-clock me-1"></i>Pending</span>',
        'in_progress' => '<span class="badge bg-primary"><i class="bi bi-gear me-1"></i>In Progress</span>',
        'completed'   => '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Completed</span>',
        'cancelled'   => '<span class="badge bg-secondary"><i class="bi bi-x-circle me-1"></i>Cancelled</span>',
    ];
    return $map[$status] ?? '<span class="badge bg-secondary">' . htmlspecialchars($status) . '</span>';
}

function arsBlockTypeBadge(string $type): string {
    if ($type === 'maintenance') {
        return '<span class="badge bg-danger"><i class="bi bi-wrench me-1"></i>Maintenance</span>';
    }
    return '<span class="badge bg-secondary"><i class="bi bi-calendar-x me-1"></i>Manual</span>';
}

function arsDepositStatusBadge(string $status): string {
    $map = [
        'none'                 => '<span class="badge bg-secondary">None</span>',
        'pending'              => '<span class="badge bg-warning text-dark">Pending</span>',
        'received'             => '<span class="badge bg-success">Received</span>',
        'partially_refunded'   => '<span class="badge bg-info">Partially Refunded</span>',
        'refunded'             => '<span class="badge bg-secondary">Refunded</span>',
        'forfeited'            => '<span class="badge bg-dark">Forfeited</span>',
    ];
    return $map[$status] ?? '<span class="badge bg-secondary">' . htmlspecialchars($status) . '</span>';
}

/** Standard ARS page auth boilerplate — returns company ID */
function arsPageAuth(PDO $conn): int {
    require_once dirname(__DIR__, 3) . '/includes/module_access.php';
    require_once dirname(__DIR__, 3) . '/includes/rbac_department.php';
    require_login();
    $hasArsCore = has_department_access(MODULE_ARS, DEPT_ARS_CORE, $conn);
    $hasArsOps  = has_department_access(MODULE_ARS, DEPT_ARS_OPERATIONS, $conn);
    if (!$hasArsCore && !$hasArsOps) {
        require_module_access($conn, MODULE_ARS);
    }
    return getArsCompanyId($conn);
}

/**
 * Manually entered "Total amount" on a stay payment.
 *
 * The Payments table derives its Total amount from the AR documents. This
 * column lets the office type the figure instead, per payment, for bookings
 * where the ledger total is not the number they want shown. NULL means
 * "use the invoiced total", which is the default for every existing row.
 */
function ars_ensure_payment_total_column(PDO $conn): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $chk = $conn->query("SHOW COLUMNS FROM ars_booking_payments LIKE 'total_amount'");
        if (!$chk || !$chk->fetch(PDO::FETCH_ASSOC)) {
            $conn->exec("ALTER TABLE ars_booking_payments ADD COLUMN total_amount DECIMAL(12,2) NULL DEFAULT NULL AFTER amount");
        }
    } catch (Throwable $e) {
        error_log('ARS total_amount on payments: ' . $e->getMessage());
    }
}

/**
 * Standalone extension log for the booking workspace's Extend tab.
 *
 * The office records the periods a stay was extended by, each with the price
 * agreed for those nights. Recording is still separate from billing: an entry
 * carries a rate and an amount from the moment it is saved, but no money moves
 * until someone bills it, and document_id is what says that happened.
 */
function ars_ensure_extension_log_table(PDO $conn): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $conn->exec("
            CREATE TABLE IF NOT EXISTS ars_booking_extension_log (
                id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                booking_id    INT NOT NULL,
                company_id    INT NOT NULL,
                extended_from DATE NOT NULL,
                extended_to   DATE NOT NULL,
                nights        INT NOT NULL DEFAULT 0,
                rate_per_night DECIMAL(12,2) NULL DEFAULT NULL,
                amount        DECIMAL(12,2) NULL DEFAULT NULL,
                document_id   INT NULL DEFAULT NULL,
                note          VARCHAR(255) NULL DEFAULT NULL,
                created_by    INT NULL DEFAULT NULL,
                created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_ext_log_booking (booking_id, company_id),
                KEY idx_ext_log_dates (extended_from, extended_to)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Throwable $e) {
        error_log('ARS extension log table: ' . $e->getMessage());
    }

    // Pricing arrived after the table did, so older installs are missing these
    // three columns. Added here as well as in the migration so a site that has
    // the files but not the SQL still works instead of erroring on every save.
    $add = [
        'rate_per_night' => "ALTER TABLE ars_booking_extension_log ADD COLUMN rate_per_night DECIMAL(12,2) NULL DEFAULT NULL AFTER nights",
        'amount'         => "ALTER TABLE ars_booking_extension_log ADD COLUMN amount DECIMAL(12,2) NULL DEFAULT NULL AFTER rate_per_night",
        'document_id'    => "ALTER TABLE ars_booking_extension_log ADD COLUMN document_id INT NULL DEFAULT NULL AFTER amount",
    ];
    foreach ($add as $col => $sql) {
        try {
            $chk = $conn->query("SHOW COLUMNS FROM ars_booking_extension_log LIKE '" . $col . "'");
            if (!$chk || !$chk->fetch(PDO::FETCH_ASSOC)) {
                $conn->exec($sql);
            }
        } catch (Throwable $e) {
            error_log('ARS extension log column ' . $col . ': ' . $e->getMessage());
        }
    }
}

/**
 * Read one Extend-tab period out of a form post: the dates, and the price
 * agreed for them. Shared by adding an entry and editing one, so both price a
 * period the same way.
 *
 * Price is optional: an entry with no rate is a dates-only record. A typed
 * Total wins over price x nights — the office agrees a figure for the period
 * (4,000 for 30 nights) that no 2-decimal nightly rate multiplies back to, so
 * the rate is then derived from it.
 *
 * @return array{error:?string,from:string,to:string,nights:int,rate:?float,amount:?float,note:?string}
 */
function ars_extension_entry_from_post(array $post): array {
    $from = trim((string)($post['extended_from'] ?? ''));
    $to   = trim((string)($post['extended_to'] ?? ''));
    $note = trim((string)($post['note'] ?? ''));
    $out = ['error' => null, 'from' => $from, 'to' => $to, 'nights' => 0, 'rate' => null, 'amount' => null,
            'note' => $note !== '' ? $note : null];
    $dFrom = DateTime::createFromFormat('Y-m-d', $from);
    $dTo   = DateTime::createFromFormat('Y-m-d', $to);
    if (!$dFrom || $dFrom->format('Y-m-d') !== $from || !$dTo || $dTo->format('Y-m-d') !== $to) {
        $out['error'] = 'Choose both dates.';
        return $out;
    }
    if ($to <= $from) {
        $out['error'] = 'Extended to must be after Extended from.';
        return $out;
    }
    $nights = (int)$dFrom->diff($dTo)->days;
    $rateRaw = trim((string)($post['rate_per_night'] ?? ''));
    $rate = $rateRaw === '' ? null : round((float)$rateRaw, 2);
    if ($rate !== null && $rate < 0) {
        $out['error'] = 'Price per night cannot be negative.';
        return $out;
    }
    $amount = $rate === null ? null : round($rate * $nights, 2);
    $totalRaw = trim((string)($post['amount'] ?? ''));
    if ($totalRaw !== '') {
        $typedTotal = round((float)$totalRaw, 2);
        if ($typedTotal < 0) {
            $out['error'] = 'Total cannot be negative.';
            return $out;
        }
        if ($typedTotal > 0) {
            $amount = $typedTotal;
            $rate = round($typedTotal / $nights, 2);
        }
    }
    $out['nights'] = $nights;
    $out['rate'] = $rate;
    $out['amount'] = $amount;
    return $out;
}

/**
 * What the original stay is invoiced at, in the figure the office types: the
 * net for a VAT-exclusive booking, the gross for a VAT-inclusive one — the
 * same figure ars_adapter_vat_split() takes. It is the original invoice plus
 * any rate adjustments, less any credit notes, so it follows every correction
 * made since the booking was confirmed.
 *
 * 'total' is the same thing as the guest is charged it, VAT included.
 *
 * @return array{amount:float,total:float,document:array<string,mixed>}|null null when the stay has no live original invoice
 */
function ars_original_stay_invoiced(PDO $conn, int $companyId, array $booking): ?array {
    try {
        $st = $conn->prepare("
            SELECT id, document_type, document_number, status, subtotal, total_amount, balance_due
            FROM ars_financial_documents
            WHERE booking_id = ? AND company_id = ?
              AND document_type IN ('original_invoice', 'adjustment_invoice', 'credit_note')
              AND status NOT IN ('draft', 'voided', 'reversed')
              -- A price correction of a paid extension period (Extend tab) belongs to that period, whose row
              -- already shows the corrected price: it is not part of the original stay.
              AND COALESCE(idempotency_key, '') NOT LIKE 'extfix:%'
            ORDER BY id
        ");
        $st->execute([(int)$booking['id'], $companyId]);
        $docs = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;
    }
    $col = strtolower((string)($booking['vat_mode'] ?? 'exclusive')) === 'inclusive' ? 'total_amount' : 'subtotal';
    $original = null;
    $amount = 0.0;
    $total = 0.0;
    foreach ($docs as $doc) {
        if ($doc['document_type'] === 'credit_note') {
            $amount -= (float)$doc[$col];
            $total -= (float)$doc['total_amount'];
            continue;
        }
        $amount += (float)$doc[$col];
        $total += (float)$doc['total_amount'];
        if ($doc['document_type'] === 'original_invoice' && $original === null) {
            $original = $doc;
        }
    }
    return $original === null ? null : ['amount' => round($amount, 2), 'total' => round($total, 2), 'document' => $original];
}

/**
 * Move a booking's check-out to the latest date in its extension log.
 *
 * The Extend tab is the record of how long the guest actually stayed, so the
 * booking follows it. Availability is rechecked first: if the unit has been
 * let to someone else for those nights the log entry still stands, but the
 * booking's dates are left alone and the caller is handed a warning to show.
 *
 * With an empty log the check-out is left untouched — the original date is not
 * stored anywhere, so there is nothing safe to roll back to. The one caller
 * that does know it is the delete of the last entry: the original stay ended
 * where that entry began, and it passes that date as $emptyLogCheckOut.
 *
 * @return array{check_out:?string,warning:?string,moved:bool}
 */
function ars_sync_checkout_to_extension_log(PDO $conn, array $booking, int $companyId, ?int $userId = null, ?string $emptyLogCheckOut = null): array {
    $bookingId = (int)$booking['id'];
    $out = ['check_out' => (string)($booking['check_out'] ?? ''), 'warning' => null, 'moved' => false];

    try {
        $st = $conn->prepare("SELECT MAX(extended_to) FROM ars_booking_extension_log WHERE booking_id = ? AND company_id = ?");
        $st->execute([$bookingId, $companyId]);
        $latest = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {
        return $out;
    }
    if ($latest === '') {
        $latest = (string)$emptyLogCheckOut;
        if ($latest === '' || $latest <= (string)($booking['check_in'] ?? '')) {
            return $out;
        }
    }

    $current = (string)($booking['check_out'] ?? '');
    if ($latest === $current) {
        return $out;
    }

    // Only an extension needs the unit to be free; pulling the date back never can.
    if ($latest > $current) {
        require_once __DIR__ . '/ars_availability.php';
        $avail = ars_check_availability($conn, (int)$booking['unit_id'], $current, $latest, $bookingId);
        if (empty($avail['available'])) {
            $labels = array_map(static fn($c) => $c['label'] ?? 'conflict', $avail['conflicts'] ?? []);
            $out['warning'] = 'Entry saved, but check-out stayed at ' . $current
                . ' — the unit is not free until ' . $latest . ': ' . implode(', ', $labels);
            return $out;
        }
    }

    $checkIn = (string)($booking['check_in'] ?? '');
    $nights = 0;
    if ($checkIn !== '') {
        $nights = (int)max(0, (strtotime($latest) - strtotime($checkIn)) / 86400);
    }
    $conn->prepare('UPDATE ars_bookings SET check_out = ?, nights = ?, updated_at = NOW() WHERE id = ? AND company_id = ?')
        ->execute([$latest, $nights, $bookingId, $companyId]);

    if (function_exists('ars_booking_activity_log')) {
        ars_booking_activity_log($conn, [
            'company_id' => $companyId,
            'booking_id' => $bookingId,
            'booking_number' => $booking['booking_number'] ?? null,
            'event_category' => 'booking',
            'event_type' => 'dates_changed',
            'title' => 'Check-out moved by extension log',
            'old_value' => $current,
            'new_value' => $latest,
            'created_by' => $userId,
        ]);
    }

    $out['check_out'] = $latest;
    $out['moved'] = true;
    return $out;
}

/**
 * Read a free-text stay period out of a payment's Reference field.
 *
 * The office types periods like "04 Aug to 23 Aug" — no year, and spellings
 * vary ("Sept", "AUg"). The year is taken from $baseDate and rolled forward
 * when a period would otherwise land before the stay began. Returns null when
 * the text is not a period, so callers can show nothing rather than a wrong date.
 *
 * @return array{from:int,to:int,nights:int}|null
 */
function ars_parse_reference_period(?string $reference, string $baseDate): ?array {
    $ref = trim((string)$reference);
    if ($ref === '') {
        return null;
    }
    $halves = preg_split('/\s+(?:to|until|till|-|–|—)\s+/i', $ref);
    if (!is_array($halves) || count($halves) !== 2) {
        return null;
    }
    $baseTs = strtotime($baseDate);
    if (!$baseTs) {
        return null;
    }
    $year = (int)date('Y', $baseTs);
    $from = strtotime(trim($halves[0]) . ' ' . $year);
    $to   = strtotime(trim($halves[1]) . ' ' . $year);
    if (!$from || !$to) {
        return null;
    }
    if ($from < $baseTs) {
        $from = strtotime('+1 year', $from);
        $to   = strtotime('+1 year', $to);
    }
    if ($to < $from) {
        $to = strtotime('+1 year', $to);
    }
    $nights = (int)round(($to - $from) / 86400);
    if ($nights <= 0) {
        return null;
    }
    return ['from' => $from, 'to' => $to, 'nights' => $nights];
}
