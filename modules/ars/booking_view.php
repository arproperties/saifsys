<?php
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_pricing.php';
require_once __DIR__ . '/includes/ars_stripe.php';
require_once __DIR__ . '/includes/ars_booking_requests.php';
require_once __DIR__ . '/includes/ars_deposit.php';
require_once __DIR__ . '/includes/ars_financial_lock.php';
require_once __DIR__ . '/includes/ars_activity.php';
require_once __DIR__ . '/includes/ars_early_checkout.php';
require_once __DIR__ . '/includes/ars_payment_plan.php';
require_once __DIR__ . '/includes/ars_calendar_settings.php';
require_once __DIR__ . '/includes/ars_unit_moves.php';
require_once __DIR__ . '/includes/ars_booking_balance.php';
require_once __DIR__ . '/includes/ars_permissions.php';
require_once __DIR__ . '/includes/ars_booking_status.php';
require_once __DIR__ . '/includes/ars_money_story.php';
require_once __DIR__ . '/includes/ars_calendar_info.php';
ars_deposit_ensure_schema($conn);
ars_early_checkout_ensure_schema($conn);

$arsCompanyId = arsPageAuth($conn);
ars_stripe_ensure_schema($conn);
require_once __DIR__ . '/../../includes/permissions.php';
require_once __DIR__ . '/../../includes/inventory/inv_request_links.php';
require_once __DIR__ . '/../../includes/inventory/inv_material_requests_for_modules.php';
$brand = getBrandSettings($conn);
$settings = getArsSettings($conn, $arsCompanyId);
$bookingId = (int)($_GET['id'] ?? 0);
if (!$bookingId) { header('Location: bookings.php'); exit; }

expirePendingBookings($conn, $arsCompanyId);

$stmt = $conn->prepare("
    SELECT b.*, g.first_name, g.last_name, g.email AS guest_email, g.phone AS guest_phone,
           u.unit_number, u.building_id AS re_building_id, u.listing_title, bl.name AS building_name
    FROM ars_bookings b
    LEFT JOIN ars_guests g ON g.id = b.guest_id
    LEFT JOIN re_units u ON u.id = b.unit_id
    LEFT JOIN re_buildings bl ON bl.id = u.building_id
    WHERE b.id = ? AND b.company_id = ?
");
$stmt->execute([$bookingId, $arsCompanyId]);
$booking = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$booking) { header('Location: bookings.php'); exit; }

$matReqForBooking = inv_material_requests_fetch_for_booking($conn, $arsCompanyId, $bookingId);

$charges = $conn->prepare("SELECT * FROM ars_booking_charges WHERE booking_id = ? ORDER BY charge_date, id");
$charges->execute([$bookingId]);
$charges = $charges->fetchAll(PDO::FETCH_ASSOC);

ars_ensure_payment_total_column($conn);
$payments = $conn->prepare("SELECT * FROM ars_booking_payments WHERE booking_id = ? ORDER BY payment_date, id");
$payments->execute([$bookingId]);
$payments = $payments->fetchAll(PDO::FETCH_ASSOC);
// Default for the Record Payment GL picker: whatever this booking used last.
$lastReceiptAccount = '';
foreach ($payments as $pmSeed) {
    if (!empty($pmSeed['receipt_account_code'])) {
        $lastReceiptAccount = (string)$pmSeed['receipt_account_code'];
    }
}

$stripeEvents = $conn->prepare("SELECT * FROM ars_stripe_events WHERE booking_id = ? ORDER BY created_at DESC, id DESC LIMIT 20");
$stripeEvents->execute([$bookingId]);
$stripeEvents = $stripeEvents->fetchAll(PDO::FETCH_ASSOC);

$lifecycleRequests = ars_booking_requests_for_booking($conn, $arsCompanyId, $bookingId);

$paymentIds = array_column($payments, 'id');
$journals = ars_get_booking_journals($conn, $bookingId, $paymentIds);

require_once __DIR__ . '/includes/ars_account_roles.php';
ars_ensure_receipt_account_columns($conn);
$arsGlCompanyId = ars_financial_gl_company_id($conn, $arsCompanyId);
$arsReceiptCashOptions = ars_receipt_account_options($conn, $arsGlCompanyId, 'cash');
$arsReceiptBankOptions = ars_receipt_account_options($conn, $arsGlCompanyId, 'bank_transfer');

// Account names for the Payments table "GL account" column.
$paymentAccountNames = [];
$paymentAccountCodes = array_values(array_unique(array_filter(array_column($payments, 'receipt_account_code'))));
if ($paymentAccountCodes) {
    $ph = implode(',', array_fill(0, count($paymentAccountCodes), '?'));
    $stmt = $conn->prepare("SELECT account_code, account_name FROM re_chart_of_accounts WHERE company_id = ? AND account_code IN ($ph)");
    $stmt->execute(array_merge([$arsGlCompanyId], $paymentAccountCodes));
    $paymentAccountNames = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}
$arsReceiptOptionsJson = htmlspecialchars(json_encode([
    'cash' => $arsReceiptCashOptions,
    'bank_transfer' => $arsReceiptBankOptions,
    'gl_company_id' => $arsGlCompanyId,
], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');

require_once __DIR__ . '/includes/ars_financial_reports.php';
$financialDocs = ars_report_financial_documents($conn, $arsCompanyId, ['booking_id' => $bookingId]);

// Keep booking balance in sync with extras / amendment charges (service invoices insert charge rows).
require_once __DIR__ . '/includes/ars_pricing.php';
try {
    ars_recalc_booking_totals($conn, $bookingId);
    $stmt->execute([$bookingId, $arsCompanyId]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC) ?: $booking;
    $charges = $conn->prepare("SELECT * FROM ars_booking_charges WHERE booking_id = ? ORDER BY charge_date, id");
    $charges->execute([$bookingId]);
    $charges = $charges->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ignored) {
}

// Extension history — the in/out dates each extension invoice covers. Stored by
// ars_adapter_create_extension_invoice_impl(); nothing on the page read it until now.
$extensionDocs = [];
try {
    $extStmt = $conn->prepare("
        SELECT d.id, d.document_number, d.document_date, d.status,
               d.subtotal, d.vat_amount, d.total_amount, d.balance_due,
               e.prior_check_out, e.new_check_out, e.added_nights, e.rate_basis
        FROM ars_extension_documents e
        INNER JOIN ars_financial_documents d ON d.id = e.document_id
        WHERE d.booking_id = ? AND d.company_id = ?
        ORDER BY e.new_check_out, d.id
    ");
    $extStmt->execute([$bookingId, $arsCompanyId]);
    $extensionDocs = $extStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ignored) {
}

require_once __DIR__ . '/includes/ars_booking_unified_docs.php';
$unifiedDocs = ars_booking_unified_documents($conn, $booking, $arsCompanyId, $financialDocs);
$unifiedDocsFlat = ars_booking_unified_documents_flat($unifiedDocs);
$unifiedDocsTotal = ars_udoc_total($unifiedDocs);
$docCategories = ars_booking_doc_categories();

// Evidence files (bank slip, receipt photo) per payment, for the paperclip on
// each Payments row.
$paymentEvidence = [];
try {
    foreach (ars_booking_attachments_list($conn, $arsCompanyId, $bookingId) as $evRow) {
        if (!empty($evRow['payment_id'])) {
            $paymentEvidence[(int)$evRow['payment_id']][] = [
                'id' => (int)$evRow['id'],
                'name' => (string)$evRow['original_name'],
                'url' => 'document_download.php?booking_id=' . $bookingId . '&attachment_id=' . (int)$evRow['id'],
            ];
        }
    }
} catch (Throwable $ignored) {
}

// AR ledger roll-up. ars_bookings.total_amount only ever holds the original
// stay plus non-room charges — ars_recalc_booking_totals() reads
// ars_booking_charges, and extension / service / adjustment invoices never land
// there. So a booking that was extended shows a total that is short by every
// extension, while paid_amount counts the money that paid thFem, and balance_due
// goes negative. When financial documents exist they are the source of truth.
// The roll-up lives in ars_booking_balance.php so the calendar, dashboard and
// lists use the same figures as this page.
$docsRollup = ars_booking_docs_rollup($financialDocs);
$docsInvoiced = $docsRollup['invoiced'];         // invoices raised, excluding credit notes
$docsCredited = $docsRollup['credited'];         // credit notes raised
$docsNetInvoiced = $docsRollup['net_invoiced'];
$docsOpenBalance = $docsRollup['open_balance'];  // net still owed by the guest
$docsInvoiceCount = $docsRollup['invoice_count'];
$docsByType = $docsRollup['by_type'];
$docsExtensionCount = $docsRollup['extension_count'];
// Only let the ledger drive the summary when it actually holds invoices. A
// booking carrying nothing but a credit note has no invoiced total to show, so
// it keeps the ars_bookings figures it has always used.
$hasFinancialDocs = $docsInvoiceCount > 0;

// Overpayment is not a mistake here: ars_adapter_record_payment() reclasses any
// unallocated excess into ars_guest_credits (policy overpay_to_guest_credit),
// so it leaves AR and becomes a liability the guest can spend or be refunded.
$guestCreditOpen = 0.0;
try {
    $gcStmt = $conn->prepare("
        SELECT COALESCE(SUM(balance), 0)
        FROM ars_guest_credits
        WHERE booking_id = ? AND company_id = ? AND status = 'open'
    ");
    $gcStmt->execute([$bookingId, $arsCompanyId]);
    $guestCreditOpen = round((float)$gcStmt->fetchColumn(), 2);
} catch (Throwable $ignored) {
}

// Kept for the callers that want "what is still open on invoices"; the old
// version summed max(0, balance_due) and so counted credit notes as guest debt.
$openDocsBalance = max(0.0, $docsOpenBalance);

$revenueJournal = null;
foreach ($journals as $j) {
    if ($j['journal_type'] === 'reversal') {
        continue;
    }
    if ($j['reference_type'] === 'ars_booking'
        || ($j['reference_type'] === 'ars_financial_document' && in_array((string)($j['journal_type'] ?? ''), ['invoice', 'revenue'], true))
        || (($j['type_label'] ?? '') === 'Invoice / Revenue')
    ) {
        $revenueJournal = $j;
        break;
    }
}

$depositAmount = (float)($booking['deposit_amount'] ?? 0);
$depositStatus = $booking['deposit_status'] ?? 'none';
// A deposit can be paid in parts (e.g. 500 cash + 1,500 cheque): what is in, and what is still due
ars_deposit_ensure_schema($conn);
$depositReceivedSoFar = ars_deposit_received_so_far($booking);
// A deposit taken in USD / EUR: amounts stay in AED, with the value in its own currency beside them
$depositCurrency = ars_deposit_currency($booking);
$depositFxRate = ars_deposit_fx_rate($booking);
$depositFxRateText = rtrim(rtrim(number_format($depositFxRate, 6, '.', ''), '0'), '.');
$depFx = static fn(float $aed): string => ($t = ars_deposit_in_currency($booking, $aed)) !== ''
    ? ' <span class="text-muted small fw-normal">(' . h($t) . ')</span>' : '';
$depositStillDue = ars_deposit_still_due($booking);
$depositPartReceived = ars_deposit_is_part_received($booking);
$depositReceipts = ars_deposit_receipts($conn, (int)$booking['company_id'], (int)$booking['id']);
$depositBadge = $depositPartReceived ? '<span class="badge bg-warning text-dark">Part received</span>' : arsDepositStatusBadge((string)$depositStatus);

$created = isset($_GET['created']);
$flash = (string)($_GET['flash'] ?? '');
$flashMessages = [
    'plan_saved' => 'Monthly payment plan saved. Only months whose date has come now count as due.',
    'plan_cleared' => 'Switched to full payment. The whole open balance is due again.',
    'payment_recorded' => 'Stay payment recorded. Cash/bank journal posted and AR cleared for this amount.',
    'payment_evidence_failed' => 'Payment recorded, but the evidence file did not upload. Use the paperclip on the payment row to attach it again.',
    'deposit_received' => 'Security deposit received. Liability journal posted (not stay revenue).',
    'deposit_part_received' => 'Deposit payment recorded. The rest of the deposit is still due (see Payments on the Deposit tab).',
    'deposit_settled' => 'Security deposit settled. Liability released to cash refund and/or deductions (no VAT on deductions).',
    'booking_confirmed' => 'Booking confirmed. Stay revenue journal posted.',
    'stay_dates_updated' => 'Stay dates updated. Nights and totals recalculated. Confirm when ready.',
    'checked_out' => 'Guest checked out. Cleaning was scheduled for the check-out date.',
    'early_checkout' => 'Early check-out recorded. No stay refund for unused nights. Cleaning scheduled for today (actual departure).',
];
$flashText = $flashMessages[$flash] ?? '';

$finLocked = ars_booking_is_financially_locked($conn, $booking);
$finStatus = (string)($booking['financial_status'] ?? ($finLocked ? 'invoice_created' : 'draft'));

$pageTitle = 'Booking ' . $booking['booking_number'];
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_ds.php';
$guestLabel = trim(($booking['first_name'] ?? '') . ' ' . ($booking['last_name'] ?? ''));
$shellActionsHtml = '';
if (has_permission('inventory_requests.create', MODULE_INVENTORY, $conn) && inv_user_can_access_material_request_create($conn, 'ars')) {
    $materialRequestUrl = inv_request_material_create_url($conn, [
        'source_module' => 'ars',
        'source_table' => 'ars_bookings',
        'source_id' => $bookingId,
        'context_booking_id' => $bookingId,
        'context_unit_id' => (int)($booking['unit_id'] ?? 0),
        'context_building_id' => (int)($booking['re_building_id'] ?? 0),
        'notes_hint' => 'ARS booking ' . ($booking['booking_number'] ?? ''),
    ]);
    $shellActionsHtml .= '<a class="btn btn-ars-outline btn-sm" href="' . h($materialRequestUrl) . '">Request inventory materials</a>';
}
$shellActionsHtml .= '<a class="btn btn-ars-outline btn-sm" href="bookings.php">Back</a>';
ars_shell_begin([
    'title' => $booking['booking_number'],
    'subtitle' => $guestLabel . ' · Unit ' . ($booking['unit_number'] ?? '—') . ' · ' . ars_ds_format_stay($booking['check_in'] ?? '', $booking['check_out'] ?? ''),
    'breadcrumbs' => [
        ['label' => 'ARS', 'href' => 'index.php'],
        ['label' => 'Reservations', 'href' => 'bookings.php'],
        ['label' => $booking['booking_number']],
    ],
    'actions_html' => $shellActionsHtml,
    'legacy_bootstrap' => true,
]);

$stayLabel = ars_ds_format_stay($booking['check_in'] ?? '', $booking['check_out'] ?? '');
$unitLabel = trim(($booking['unit_number'] ?? '—') . (!empty($booking['building_name']) ? ' · ' . $booking['building_name'] : ''));
// Booking-table figures, kept for the "original stay" line and as the fallback
// when the financial adapter is off and no documents exist.
$bookingTotal = (float)($booking['total_amount'] ?? 0);
$bookingBalance = (float)($booking['balance_due'] ?? 0);
// What the guest was actually invoiced, and what is actually still owed.
$stayTotal = $hasFinancialDocs ? $docsNetInvoiced : $bookingTotal;
$balanceDue = $hasFinancialDocs ? $docsOpenBalance : $bookingBalance;

// A credit note raised on an invoice the guest had already paid in full leaves
// part of that payment unspent. The office collects the open invoices in full
// and settles that part with the guest separately, so it is not counted as
// Paid and is not taken off the balance: Total amount - Paid = Balance due.
// A rate adjustment still owed on the same stay uses that part up first — the
// price went down and back up, so nothing is left unspent.
$creditCarried = 0.0;
if ($hasFinancialDocs) {
    try {
        $ccStmt = $conn->prepare("
            SELECT COALESCE(SUM(cn.balance_due), 0)
            FROM ars_financial_documents cn
            INNER JOIN ars_credit_notes link ON link.document_id = cn.id
            INNER JOIN ars_financial_documents parent ON parent.id = link.applies_to_document_id
            WHERE cn.booking_id = ? AND cn.company_id = ? AND cn.document_type = 'credit_note'
              AND cn.status NOT IN ('draft', 'voided', 'reversed')
              AND parent.status NOT IN ('draft', 'voided', 'reversed')
              AND parent.balance_due < 0.01
        ");
        $ccStmt->execute([$bookingId, $arsCompanyId]);
        $creditCarried = (float)$ccStmt->fetchColumn();
        foreach ($financialDocs as $fd) {
            if (($fd['document_type'] ?? '') === 'adjustment_invoice'
                && !in_array(strtolower((string)($fd['status'] ?? '')), ['draft', 'voided', 'reversed'], true)) {
                $creditCarried -= (float)($fd['balance_due'] ?? 0);
            }
        }
        $creditCarried = round(max(0.0, min($creditCarried, (float)($booking['paid_amount'] ?? 0))), 2);
    } catch (Throwable $ignored) {
    }
    $balanceDue = round($balanceDue + $creditCarried, 2);
}

// Outstanding per payment row: see ars_payment_rows_walk() for the two shapes
// (typed total carries down; no total means instalments against one figure).
// A billed extension gets a line of its own among them, so the invoice it
// raised shows as outstanding instead of being hidden behind the typed totals.
$extensionLines = [];
foreach ($extensionDocs as $extDoc) {
    if (in_array(strtolower((string)($extDoc['status'] ?? '')), ['draft', 'voided', 'reversed'], true)) {
        continue;
    }
    $extensionLines[] = [
        'id' => (int)$extDoc['id'],
        'date' => (string)($extDoc['prior_check_out'] ?: $extDoc['document_date']),
        'total' => (float)$extDoc['total_amount'],
        'open' => (float)$extDoc['balance_due'],
        'from' => (string)$extDoc['prior_check_out'],
        'to' => (string)$extDoc['new_check_out'],
        'nights' => (int)$extDoc['added_nights'],
    ];
}
$paymentRows = $hasFinancialDocs
    ? ars_payment_rows_add_billed_extensions($payments, $extensionLines, $docsNetInvoiced, ars_price_correction_docs($financialDocs))
    : $payments;
$paymentWalk = ars_payment_rows_walk($paymentRows, $stayTotal);
$paymentBalanceAfter = $paymentWalk['balance_after'];
$paymentCreditFrom = $paymentWalk['credit_from'];
$paymentRowTotal = $paymentWalk['row_total'];

// Once a Total amount has been typed on any row, the Payments table is the
// office's own statement and the Pricing Summary has to agree with it — two
// different "balance due" figures on one screen is the confusion this is meant
// to remove. Total = Received + Outstanding by construction, so the summary
// can never disagree with the column it sits beside. Bookings with no typed
// totals keep the AR-document figures exactly as before.
$tableReceived = $paymentWalk['received'];
$tableHasManualTotal = $paymentWalk['has_manual_total'];
$tableOutstanding = $paymentWalk['outstanding'];
$docsStayTotal = $stayTotal;   // kept for the "per invoices" reference line
$docsBalanceDue = $balanceDue;
if ($tableHasManualTotal) {
    $stayTotal  = round($tableReceived + $tableOutstanding, 2);
    $balanceDue = round($tableOutstanding, 2);
}
// Cancelled before check-in: the guest owes nothing. (The recalc above
// rebuilds balance_due from the nightly charges, so it can't be trusted here.)
$isCancelled = in_array($booking['status'], ['cancelled', 'expired'], true);
if ($isCancelled) {
    $stayTotal = 0.0;
    $balanceDue = 0.0;
}

// Monthly plan: the guest still owes the whole balance, but only months whose
// date has come are due. $balanceDue stays the real open balance; $dueNow is
// what the page asks the office to collect today.
$paymentPlan = ars_payment_plan_get($conn, $arsCompanyId, $bookingId);
// Once the stay has been extended, the plan needs to know where the original
// stay ended and what it cost, so its months are not cut at the plan amount
// agreed for the extension. (A typed Total on the Payments table is the
// office's own statement and is scheduled as one figure, as before.)
$originalStayInvoiced = ars_original_stay_invoiced($conn, $arsCompanyId, $booking);
$planOriginalStay = null;
if ($paymentPlan && $originalStayInvoiced && !$tableHasManualTotal) {
    ars_ensure_extension_log_table($conn);
    try {
        $firstExt = $conn->prepare("SELECT MIN(extended_from) FROM ars_booking_extension_log WHERE booking_id = ? AND company_id = ?");
        $firstExt->execute([$bookingId, $arsCompanyId]);
        $firstExtFrom = (string)($firstExt->fetchColumn() ?: '');
        if ($firstExtFrom !== '') {
            $planOriginalStay = ['end' => $firstExtFrom, 'amount' => $originalStayInvoiced['total']];
        }
    } catch (Throwable $ignored) {
    }
}
// The office's own corrections to single months (Record Payment window).
$planOverrides = $paymentPlan ? ars_payment_plan_overrides($conn, $arsCompanyId, $bookingId) : [];
$planSchedule = $paymentPlan
    ? ars_payment_plan_schedule($paymentPlan, (string)($booking['check_in'] ?? ''), (string)($booking['check_out'] ?? ''), $stayTotal, $balanceDue, null, $planOriginalStay, $planOverrides)
    : null;
// Early check-out: a bill for nights after the guest left is not a late payment. Until the office
// decides (credit note, or keep as charge) it is shown on its own and left out of Due now.
require_once __DIR__ . '/includes/ars_early_unused.php';
$earlyUnused = ars_early_unused($conn, $arsCompanyId, $booking);
$earlyUnusedPending = $isCancelled ? 0.0 : round(min($earlyUnused['pending'], max(0.0, $balanceDue)), 2);
if ($planSchedule && $earlyUnusedPending > 0.009) {
    $planSchedule = ars_early_unused_plan($planSchedule, $earlyUnusedPending);
}
// Nothing is owed: no month can be due or overdue, whatever the months fixed by hand add up to.
if ($planSchedule && $balanceDue <= 0.009) {
    foreach ($planSchedule['instalments'] as $instKey => $inst) {
        if (in_array($inst['state'], ['due', 'overdue'], true)) {
            $planSchedule['instalments'][$instKey]['state'] = 'paid';
            $planSchedule['instalments'][$instKey]['unpaid'] = 0.0;
        }
    }
    $planSchedule['due_now'] = 0.0;
    $planSchedule['overdue'] = 0.0;
}
// Method and note written against each month.
$planMeta = $paymentPlan ? ars_payment_plan_meta_get($conn, $arsCompanyId, $bookingId) : [];

// The saved plan's months for the Record Payment window, which lists them with
// an edit button each. "status" is what the month is pinned to, if anything.
$planRowsJson = '';
if ($planSchedule) {
    $planRows = [];
    foreach ($planSchedule['instalments'] as $inst) {
        $planRows[] = [
            'seq' => $inst['seq'],
            'due' => $inst['due_date'],
            'amount' => $inst['amount'],
            'unpaid' => $inst['unpaid'],
            'state' => $inst['state'],
            'edited' => $inst['edited'],
            'pinDue' => $planOverrides[$inst['seq']]['due_date'] ?? null,
            'pinAmount' => $planOverrides[$inst['seq']]['amount'] ?? null,
            'pinStatus' => $planOverrides[$inst['seq']]['status'] ?? null,
        ];
    }
    $planRowsJson = json_encode($planRows);
}
$dueNow = $planSchedule ? min(max(0.0, $balanceDue), $planSchedule['due_now']) : $balanceDue;
if ($earlyUnusedPending > 0.009) {
    $dueNow = max(0.0, min($dueNow, round($balanceDue - $earlyUnusedPending, 2)));
}
$planDefaultMonthly = $paymentPlan
    ? (float)$paymentPlan['monthly_amount']
    : ars_payment_plan_default_monthly((string)($booking['check_in'] ?? ''), (string)($booking['check_out'] ?? ''), $stayTotal);
// What the Monthly tab offers as Received: what is due now, else the next month.
$planReceivedDefault = $planSchedule
    ? ($dueNow > 0.009 ? $dueNow : (float)$planSchedule['next_due_amount'])
    : 0.0;

// Extension history is its own record: the Extend tab writes rows into
// ars_booking_extension_log and reads them back. It is deliberately not
// derived from the Payments table or from the AR documents, so editing a
// payment never rewrites the stay history, and vice versa.
ars_ensure_extension_log_table($conn);
$extensionRows = [];
try {
    $extLog = $conn->prepare("
        SELECT id, extended_from, extended_to, nights, rate_per_night, amount, document_id, note, created_at
        FROM ars_booking_extension_log
        WHERE booking_id = ? AND company_id = ?
        ORDER BY extended_from, id
    ");
    $extLog->execute([$bookingId, $arsCompanyId]);
    $extensionRows = $extLog->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ignored) {
}

// The history opens with the original stay, so the periods read as one
// unbroken run from check-in. It is derived from the booking rather than
// stored in the log, so it carries no id and cannot be deleted: it runs from
// check-in to wherever the first logged extension begins.
$extensionDisplayRows = [];
$originalFrom = (string)($booking['check_in'] ?? '');
$originalTo = $extensionRows ? (string)$extensionRows[0]['extended_from'] : (string)($booking['check_out'] ?? '');
if ($originalFrom !== '' && $originalTo !== '' && strtotime($originalTo) > strtotime($originalFrom)) {
    $extensionDisplayRows[] = [
        'id' => null,
        'created_at' => (string)($booking['created_at'] ?? $originalFrom),
        'extended_from' => $originalFrom,
        'extended_to' => $originalTo,
        'nights' => (int)round((strtotime($originalTo) - strtotime($originalFrom)) / 86400),
        'rate_per_night' => ($booking['rate_override'] ?? null) ?: ($booking['nightly_rate'] ?? null),
        // The original stay's money is the original invoice's, not the log's:
        // it shows what that invoice (with its adjustments and credit notes)
        // comes to, and has nothing of its own to bill.
        'amount' => $originalStayInvoiced['amount'] ?? null,
        'document_id' => null,
        'note' => 'Original stay',
    ];
}
foreach ($extensionRows as $extRow) {
    $extensionDisplayRows[] = $extRow;
}

// What the logged periods come to, and what of that is still unbilled. Only
// rows the log itself owns count — the original stay is already invoiced.
$extensionTotalNights = 0;
$extensionTotalAmount = 0.0;
$extensionUnbilledAmount = 0.0;
$extensionUnbilledCount = 0;
foreach ($extensionRows as $extRow) {
    $extensionTotalNights += (int)$extRow['nights'];
    $extAmt = $extRow['amount'] === null ? 0.0 : (float)$extRow['amount'];
    $extensionTotalAmount += $extAmt;
    if (empty($extRow['document_id']) && $extAmt > 0) {
        $extensionUnbilledAmount += $extAmt;
        $extensionUnbilledCount++;
    }
}
$extensionTotalAmount = round($extensionTotalAmount, 2);
$extensionUnbilledAmount = round($extensionUnbilledAmount, 2);

// The list's footer adds up every line it shows — the original stay as well
// as the extensions — so it reads as the whole stay.
$stayListNights = 0;
$stayListAmount = 0.0;
foreach ($extensionDisplayRows as $listRow) {
    $stayListNights += (int)$listRow['nights'];
    $stayListAmount += ($listRow['amount'] ?? null) === null ? 0.0 : (float)$listRow['amount'];
}
$stayListAmount = round($stayListAmount, 2);

// The nightly rate the price field opens on, and the VAT the invoice will add
// on top of it, so the Extend form can show the guest-facing figure.
// It follows the booking's Rate (Stay & guest → Rate → Edit): monthly ÷ 30, or the daily rate.
require_once __DIR__ . '/includes/ars_booking_rate.php';
$extDefaultRate = abr_next_night_price($booking);
$extVatMode = strtolower((string)($booking['vat_mode'] ?? 'exclusive'));
$extVatRate = (float)($booking['vat_rate'] ?? 5);
if ($extVatMode === 'none') {
    $extVatRate = 0.0;
}

$depositPendingCollect = ($depositAmount > 0 && in_array($depositStatus, ['pending', 'none'], true));
// A cancelled or expired booking asks for nothing.
if (in_array($booking['status'], ['cancelled', 'expired'], true)) {
    $dueNow = 0.0;
    $depositPendingCollect = false;
}
// A pending deposit asks for what is still due of it ('none' has nothing received yet)
$depositToCollect = $depositStatus === 'pending' ? $depositStillDue : $depositAmount;
$collectNow = max(0, $dueNow) + ($depositPendingCollect ? $depositToCollect : 0);
$journalViewBase = '../realestate/accounting/journal_entry_view.php?id=';
$journalCompanyQs = '&company_id=' . (int)$arsCompanyId;
$generalLedgerBase = '../realestate/accounting/general_ledger.php?account_id=';
// ARS journals post to the Real Estate company, so link with the journal's own company_id.
$depJournalQs = function (int $jid) use (&$depositJournalInfo, $journalCompanyQs): string {
    return isset($depositJournalInfo[$jid]) ? '&company_id=' . (int)$depositJournalInfo[$jid]['company_id'] : $journalCompanyQs;
};

// Deposit journals as the ledger sees them: the ledger dates a journal by the day it
// was entered, not the day the guest paid, so the card shows both plus the accounts.
$depositJournalInfo = [];
$depositJournalIds = array_values(array_unique(array_filter(array_merge(
    // every payment of the deposit has its own receipt journal
    array_map(static fn($r) => (int)($r['journal_id'] ?? 0), $depositReceipts),
    [
        (int)($booking['deposit_journal_id'] ?? 0),
        (int)($booking['deposit_settlement_journal_id'] ?? 0),
        (int)($booking['deposit_refund_journal_id'] ?? 0),
    ]
))));
if ($depositJournalIds) {
    $ph = implode(',', array_fill(0, count($depositJournalIds), '?'));
    $st = $conn->prepare("
        SELECT jh.id, jh.company_id, jh.journal_number, jh.journal_date, jh.created_at,
               COALESCE(NULLIF(u.fullname, ''), u.username) AS created_by_name
        FROM re_journal_headers jh
        LEFT JOIN user u ON u.id = jh.created_by
        WHERE jh.id IN ($ph)");
    $st->execute(array_values($depositJournalIds));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['lines'] = [];
        $depositJournalInfo[(int)$r['id']] = $r;
    }
    $st = $conn->prepare("
        SELECT jl.journal_id, jl.account_id, jl.debit_amount, jl.credit_amount,
               coa.account_code, coa.account_name
        FROM re_journal_lines jl
        JOIN re_chart_of_accounts coa ON coa.id = jl.account_id
        WHERE jl.journal_id IN ($ph)
        ORDER BY jl.journal_id, jl.line_number");
    $st->execute(array_values($depositJournalIds));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        if (isset($depositJournalInfo[(int)$l['journal_id']])) {
            $depositJournalInfo[(int)$l['journal_id']]['lines'][] = $l;
        }
    }
}

// Move-In / Move-Out process: long stays (and units set to always use it); short stays use Check In / Check Out
require_once __DIR__ . '/includes/ars_move_process.php';
$ampIn = amp_ready($conn) ? amp_record($conn, $arsCompanyId, (int)$booking['id'], 'in') : null;
$ampOut = amp_ready($conn) ? amp_record($conn, $arsCompanyId, (int)$booking['id'], 'out') : null;
$ampRuleOn = amp_ready($conn) && amp_rule($conn, $arsCompanyId, $booking)['on'];
$ampInOn = $ampRuleOn;
$ampOutOn = $ampRuleOn;
$nextStepTitle = '';
$nextStepBody = '';
$nextStepActions = '';
if ($booking['status'] === 'pending') {
    $nextStepTitle = 'Next: Confirm this reservation';
    $nextStepBody = 'Confirming locks the dates and posts the stay revenue journal (AR / Revenue / VAT). Then collect stay payment and security deposit.';
    $nextStepActions = '<button type="button" class="btn btn-ars btn-sm" data-ars-action="confirm"><i class="bi bi-check-circle me-1"></i>Confirm booking</button>'
        . (!$finLocked
            ? '<button type="button" class="btn btn-ars-outline btn-sm" data-bs-toggle="modal" data-bs-target="#editStayDatesModal"><i class="bi bi-calendar-range me-1"></i>Edit stay dates</button>'
            : '')
        . '<button type="button" class="btn btn-ars-outline btn-sm" data-bs-toggle="modal" data-bs-target="#addPaymentModal"><i class="bi bi-cash-coin me-1"></i>Record payment</button>';
} elseif (in_array($booking['status'], ['confirmed', 'checked_in'], true) && $dueNow > 0.009 && $depositPendingCollect) {
    $nextStepTitle = 'Next: Collect money from guest';
    $nextStepBody = 'Collect stay ' . ($planSchedule ? 'payment due' : 'balance') . ' AED ' . number_format($dueNow, 2) . ' + security deposit AED ' . number_format($depositToCollect, 2) . ($depositPartReceived ? ' (still due)' : '') . '. Stay payments post a cash/bank journal; deposits are recorded on the Deposit tab.';
    $nextStepActions = '<button type="button" class="btn btn-ars btn-sm" data-bs-toggle="modal" data-bs-target="#addPaymentModal"><i class="bi bi-cash-coin me-1"></i>Record stay payment</button>'
        . '<button type="button" class="btn btn-ars-outline btn-sm" onclick="openWorkspaceTab(\'deposit\', \'security-deposit\')"><i class="bi bi-shield-lock me-1"></i>Collect deposit</button>'
        . '<button type="button" class="btn btn-outline-secondary btn-sm" onclick="openWorkspaceTab(\'documents\')"><i class="bi bi-journal-check me-1"></i>Accounting trail</button>';
} elseif (in_array($booking['status'], ['confirmed', 'checked_in'], true) && $dueNow > 0.009) {
    $nextStepTitle = $planSchedule ? 'Next: Collect this month\'s payment' : 'Next: Collect outstanding balance';
    $nextStepBody = ($planSchedule ? 'Due now AED ' : 'Open balance AED ') . number_format($dueNow, 2)
        . ($openDocsBalance > 0.009
            ? ' (includes unpaid amendment invoices such as additional service / damage / extension).'
            : '.')
        . ' Record payment with the RE cash/bank COA picker — the adapter allocates to open invoices.';
    $nextStepActions = '<button type="button" class="btn btn-ars btn-sm" data-bs-toggle="modal" data-bs-target="#addPaymentModal"><i class="bi bi-cash-coin me-1"></i>Record payment</button>'
        . '<button type="button" class="btn btn-outline-secondary btn-sm" onclick="openWorkspaceTab(\'documents\')"><i class="bi bi-journal-check me-1"></i>Documents</button>';
} elseif (in_array($booking['status'], ['confirmed', 'checked_in'], true) && $depositPendingCollect) {
    $nextStepTitle = 'Next: Collect security deposit';
    $nextStepBody = 'Stay balance is settled. Collect security deposit AED ' . number_format($depositToCollect, 2)
        . ($depositPartReceived ? ' still due (AED ' . number_format($depositReceivedSoFar, 2) . ' of ' . number_format($depositAmount, 2) . ' received)' : '')
        . ' (liability hold — not stay revenue).';
    $nextStepActions = '<button type="button" class="btn btn-ars btn-sm" onclick="openWorkspaceTab(\'deposit\', \'security-deposit\')"><i class="bi bi-shield-lock me-1"></i>Collect deposit</button>'
        . '<button type="button" class="btn btn-outline-secondary btn-sm" onclick="openWorkspaceTab(\'documents\')"><i class="bi bi-journal-check me-1"></i>Accounting trail</button>';
} elseif ($booking['status'] === 'confirmed' && $dueNow <= 0.009 && !$depositPendingCollect) {
    $nextStepTitle = 'Next: Check the guest in';
    $nextStepBody = $ampInOn
        ? 'Stay balance and deposit are settled. Open the Move-In when the guest arrives: the guest is checked in at Key Handover.'
        : 'Stay balance and deposit are settled. Proceed with check-in when the guest arrives.';
    $nextStepActions = ($ampInOn
        ? '<a class="btn btn-ars btn-sm" href="move_in_view.php?booking_id=' . (int)$booking['id'] . '"><i class="bi bi-box-arrow-in-right me-1"></i>Move-In (check in)</a>'
        : '<button type="button" class="btn btn-ars btn-sm" onclick="bookingAction(\'checkin\')"><i class="bi bi-box-arrow-in-right me-1"></i>Check in</button>')
        . '<button type="button" class="btn btn-outline-secondary btn-sm" onclick="openWorkspaceTab(\'documents\')"><i class="bi bi-journal-check me-1"></i>Accounting trail</button>';
}
?>
<div class="ars-ws-identity">
  <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
    <div class="d-flex align-items-start gap-3 min-w-0">
      <?= ars_ds_avatar(ars_ds_guest_initials($booking['first_name'] ?? '', $booking['last_name'] ?? '')) ?>
      <div class="min-w-0">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <h2 class="h5 mb-0 fw-bold text-ars-text"><?= h($guestLabel ?: 'Guest') ?></h2>
          <?= ars_ui_status_badge('booking', $booking['status']) ?>
          <?php if ($finLocked): ?><?= ars_ui_lock_indicator() ?><?php endif; ?>
          <?= ars_ui_badge(ucfirst(str_replace('_', ' ', $finStatus)), ['tone' => 'info', 'icon' => 'file-text']) ?>
          <?php if (($booking['booking_source'] ?? 'direct') === 'airbnb'): ?><?= ars_ui_airbnb_tag($booking['channel_ref'] ?? null) ?><?php endif; ?>
        </div>
        <div class="ars-ws-identity-meta small text-muted">
          <span class="fw-semibold text-ars-ink"><?= h($booking['booking_number']) ?></span>
          <span class="ars-ws-meta-sep" aria-hidden="true">·</span>
          <span><?= h($unitLabel) ?></span>
          <span class="ars-ws-meta-sep" aria-hidden="true">·</span>
          <span><?= h($stayLabel) ?></span>
          <?php if (!empty($booking['guest_phone'])): ?>
            <span class="ars-ws-meta-sep" aria-hidden="true">·</span>
            <span><?= h($booking['guest_phone']) ?></span>
          <?php endif; ?>
        </div>
        <?php
        // Move-In / Move-Out process of the booking (check-in and check-out are done there)
        $ampLabel = static fn(?array $r): string => !$r ? 'Not started' : ($r['status'] === 'completed' ? 'Completed' : 'In progress');
        ?>
        <div class="small mt-1 d-flex flex-wrap gap-3">
          <?php if ($ampIn || ($ampInOn && in_array($booking['status'], ['pending', 'confirmed'], true))): ?>
            <a class="text-decoration-none" href="move_in_view.php?booking_id=<?= (int)$booking['id'] ?>"><i class="bi bi-box-arrow-in-right me-1"></i>Move-in: <span class="fw-semibold"><?= h($ampLabel($ampIn)) ?></span></a>
          <?php endif; ?>
          <?php if ($ampOut || ($ampOutOn && $booking['status'] === 'checked_in')): ?>
            <a class="text-decoration-none" href="move_out_view.php?booking_id=<?= (int)$booking['id'] ?>"><i class="bi bi-box-arrow-right me-1"></i>Move-out: <span class="fw-semibold"><?= h($ampLabel($ampOut)) ?></span></a>
            <?php if ($ampOut && $ampOut['status'] === 'completed' && empty($ampOut['settlement_completed_at'])): ?>
            <a class="text-decoration-none text-warning-emphasis" href="move_out_view.php?booking_id=<?= (int)$booking['id'] ?>#step-7"><i class="bi bi-shield-exclamation me-1"></i>Deposit settlement: <span class="fw-semibold">Pending</span></a>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php if (!in_array($booking['status'], ['completed','cancelled','expired'], true)): ?>
    <div class="d-flex flex-wrap gap-2 align-items-center">
      <?php if ($booking['status'] === 'pending'): ?>
        <button type="button" class="btn btn-ars btn-sm" data-ars-action="confirm" title="Locks dates and posts stay revenue journal"><i class="bi bi-check-circle me-1"></i>Confirm</button>
        <?php if (!$finLocked): ?>
        <button type="button" class="btn btn-ars-outline btn-sm" data-bs-toggle="modal" data-bs-target="#editStayDatesModal" title="Correct check-in / check-out before confirm"><i class="bi bi-calendar-range me-1"></i>Edit stay dates</button>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($booking['status'] === 'confirmed'): ?>
        <?php if (!$ampInOn): ?><button type="button" class="btn btn-warning btn-sm" onclick="bookingAction('checkin')"><i class="bi bi-box-arrow-in-right me-1"></i>Check In</button><?php endif; ?>
      <?php endif; ?>
      <?php if ($booking['status'] === 'checked_in'): ?>
        <?php if ($ampOutOn): ?><a class="btn btn-info btn-sm text-white" href="move_out_view.php?booking_id=<?= (int)$booking['id'] ?>"><i class="bi bi-box-arrow-right me-1"></i>Move-Out</a><?php else: ?>
        <button type="button" class="btn btn-info btn-sm text-white" data-ars-action="checkout"><i class="bi bi-box-arrow-right me-1"></i>Check Out</button><?php endif; ?>
      <?php endif; ?>
      <?php if ($booking['status'] === 'checked_out'): ?>
        <?php if ($ampOutOn && !empty($ampOut) && $ampOut['status'] !== 'completed'): ?><a class="btn btn-primary btn-sm" href="move_out_view.php?booking_id=<?= (int)$booking['id'] ?>"><i class="bi bi-box-arrow-right me-1"></i>Finish Move-Out</a><?php else: ?>
        <button type="button" class="btn btn-primary btn-sm" onclick="bookingAction('complete')"><i class="bi bi-check2-all me-1"></i>Complete</button><?php endif; ?>
      <?php endif; ?>
      <?php if (in_array($booking['status'], ['pending','confirmed'], true)): ?>
        <button type="button" class="btn btn-outline-danger btn-sm" onclick="if(confirm('Cancel this booking? If a revenue journal exists it will be reversed.')) bookingAction('cancel')"><i class="bi bi-x-circle me-1"></i>Cancel</button>
      <?php endif; ?>
      <?php if (in_array($booking['status'], ['confirmed','checked_in','checked_out'], true)): ?>
        <button type="button" class="btn btn-outline-danger btn-sm" onclick="voidBooking('<?= h((string)$booking['booking_number']) ?>')" title="Booking was entered by mistake: removes its payments, reverses its invoices and marks it cancelled"><i class="bi bi-trash me-1"></i>Void (wrong entry)</button>
      <?php endif; ?>
      <?php if (!in_array($booking['status'], ['cancelled','expired'], true) && $balanceDue > 0.009): ?>
        <button type="button" class="btn btn-ars-outline btn-sm" data-bs-toggle="modal" data-bs-target="#addPaymentModal"><i class="bi bi-cash-coin me-1"></i>Payment</button>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php if ($created): ?>
<div class="alert alert-success alert-dismissible fade show">
  <div class="fw-semibold mb-1"><i class="bi bi-check-circle me-1"></i>Booking created — status Pending</div>
  <div class="small mb-0">Recommended flow: <strong>1)</strong> Confirm (posts revenue) → <strong>2)</strong> Record stay payment → <strong>3)</strong> Collect security deposit → <strong>4)</strong> Documents tab for the contract, receipts and deposit paperwork.</div>
  <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<?php if ($nextStepTitle !== ''): ?>
<section class="ars-ws-next-step mb-4" aria-label="Next operator step">
  <div class="ars-ws-next-step-body">
    <div class="ars-ws-next-step-eyebrow">Operator guide</div>
    <h3 class="ars-ws-next-step-title"><?= h($nextStepTitle) ?></h3>
    <p class="ars-ws-next-step-text"><?= h($nextStepBody) ?></p>
    <?php if ($collectNow > 0.009 && in_array($booking['status'], ['pending', 'confirmed', 'checked_in'], true)): ?>
      <div class="ars-ws-next-step-collect">Amount to collect now: <strong>AED <?= number_format($collectNow, 2) ?></strong>
        <?php
        $collectHint = $planSchedule ? 'payment due this month' : 'stay balance';
        if ($dueNow > 0.009 && $depositPendingCollect) {
            $collectHint = ($planSchedule ? 'payment due' : 'stay balance') . ' + deposit';
        } elseif ($depositPendingCollect) {
            $collectHint = 'deposit only';
        }
        ?>
        <span class="text-muted">(<?= h($collectHint) ?>)</span>
      </div>
    <?php endif; ?>
  </div>
  <?php if ($nextStepActions !== ''): ?>
  <div class="ars-ws-next-step-actions"><?= $nextStepActions ?></div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($flashText !== ''): ?>
<div class="alert alert-success alert-dismissible fade show" id="arsFlashSuccess">
  <div class="fw-semibold mb-0"><i class="bi bi-check-circle me-1"></i><?= h($flashText) ?></div>
  <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
<div id="actionAlert"></div>
<div id="ars-booking-view-root" hidden
     data-booking-id="<?= (int)$booking['id'] ?>"
     data-planned-check-out="<?= h((string)($booking['check_out'] ?? '')) ?>"
     data-check-in="<?= h((string)($booking['check_in'] ?? '')) ?>"
     data-check-out="<?= h((string)($booking['check_out'] ?? '')) ?>"
     data-deposit-amount="<?= h(number_format((float)$depositAmount, 2, '.', '')) ?>"
     data-deposit-status="<?= h((string)$depositStatus) ?>"
     data-deposit-editable="<?= in_array($depositStatus, ['none', 'pending'], true) ? '1' : '0' ?>"
     data-booking-status="<?= h((string)($booking['status'] ?? '')) ?>"
     data-fin-locked="<?= $finLocked ? '1' : '0' ?>"
     data-open-balance="<?= h(number_format($balanceDue, 2, '.', '')) ?>"
     data-stay-total="<?= h(number_format($stayTotal, 2, '.', '')) ?>"
     data-pay-total-default="<?= h(number_format(empty($payments) ? $stayTotal : 0.0, 2, '.', '')) ?>"
     data-today="<?= h(date('Y-m-d')) ?>"
     data-last-receipt-account="<?= h((string)($lastReceiptAccount ?? '')) ?>"
     data-guest-credit="<?= h(number_format($guestCreditOpen, 2, '.', '')) ?>"
     data-guest-email="<?= h((string)($booking['guest_email'] ?? '')) ?>"
     data-receipt-accounts="<?= $arsReceiptOptionsJson ?>"></div>
<?php
$arsBvJs = __DIR__ . '/assets/js/ars-booking-view.js';
$arsBvJsV = is_file($arsBvJs) ? (string)filemtime($arsBvJs) : '1';
$arsBvJsHref = rtrim(ars_ui_asset_base(), '/') . '/js/ars-booking-view.js?v=' . rawurlencode($arsBvJsV);
?>
<style>
/* Monthly payment plan: schedule box and the Full / Monthly switch. */
.ars-plan-box { border: 1px solid var(--ars-border, #e5e2d9); border-radius: 10px; padding: 8px 12px; background: var(--ars-surface-muted, #faf8f3); }
.ars-plan-box:empty { display: none; }
.ars-pay-mode .nav-link { color: var(--ars-primary); border: 1px solid var(--ars-primary); margin: 0 4px; }
.ars-pay-mode .nav-link.active { background: var(--ars-primary); color: #fff; }
/* Unified Documents table.
   Only the Actions column gets a fixed, nowrap width; Document takes every
   remaining pixel so long names like ARS-INV-2026-00089 stay on one line. */
#ws-docs .ars-udoc-table { min-width: 520px; }
/* Payments table: keep the delete button in view; long GL names truncate. */
.ars-pay-table .ars-pay-gl { max-width: 170px; }
.ars-pay-table .ars-pay-actions { width: 1%; white-space: nowrap; padding-right: 1rem; }
/* The shell pins .btn to min-height:40px; keep the row icons compact. */
.ars-pay-table .ars-pay-actions .btn { min-height: 0; padding: .2rem .45rem; line-height: 1.2; margin-left: .25rem; }
@media (max-width: 767.98px) {
    .ars-pay-table .ars-pay-gl { max-width: none; }
    .ars-pay-table .ars-pay-actions { width: auto; text-align: left !important; }
}
#ws-docs .ars-udoc-col-doc { width: auto; min-width: 15rem; }
#ws-docs .ars-udoc-actions { width: 1%; white-space: nowrap; }

/* Source + status + note ride under the title instead of costing two columns. */
#ws-docs .ars-udoc-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: .3rem;
    margin-top: .2rem;
    font-size: .78rem;
}
#ws-docs .ars-udoc-meta .badge { font-weight: 500; }

/* One tab per document type (Contract / Receipts / Deposit / Other). */
#ws-docs .ars-udoc-tabs { flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; margin-bottom: .75rem; }
#ws-docs .ars-udoc-tabs .nav-link {
    min-height: 0;
    white-space: nowrap;
    color: var(--ars-text-muted);
    font-size: .875rem;
    padding: .5rem .85rem;
}
#ws-docs .ars-udoc-tabs .nav-link.active { color: var(--ars-text); font-weight: 600; }
#ws-docs .ars-udoc-hint { color: var(--ars-text-muted); font-size: .78rem; margin: 0 0 .6rem .1rem; }

/* The shell pins .btn to min-height:40px and .form-select to 42px, so Bootstrap's
   btn-sm/form-select-sm cannot shrink them. Override inside this table only. */
#ws-docs .ars-udoc-meta .ars-udoc-refile {
    width: auto;
    min-width: 9.5rem;
    min-height: 0;
    padding: .15rem 1.75rem .15rem .5rem;
    font-size: .78rem;
    background-position: right .4rem center;
}
#ws-docs .ars-udoc-actions-row {
    display: flex;
    flex-wrap: nowrap;
    align-items: center;
    justify-content: flex-end;
    gap: .35rem;
}
#ws-docs .ars-udoc-actions-row .btn {
    min-height: 0;
    padding: .18rem .55rem;
    font-size: .78rem;
    line-height: 1.4;
    border-width: 1px;
    white-space: nowrap;
}

/* Phones use the existing stacked-card layout; drop the desktop width rules. */
@media (max-width: 767.98px) {
    #ws-docs .ars-udoc-table { min-width: 0; }
    #ws-docs .ars-udoc-col-doc,
    #ws-docs .ars-udoc-actions { width: auto; min-width: 0; white-space: normal; }
    #ws-docs .ars-udoc-actions-row { flex-wrap: wrap; justify-content: flex-start; }
}
</style>
<script>window.ARS_BOOKING_ID = <?= (int)$booking['id'] ?>;</script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var sel = document.getElementById('arsBookingSource');
  if (!sel) return;
  sel.addEventListener('change', function () {
    var meta = document.querySelector('meta[name="ars-csrf"]');
    var token = window.ARS_CSRF || (meta ? meta.content : '');
    var fd = new FormData();
    fd.append('action', 'set_booking_source');
    fd.append('booking_id', String(window.ARS_BOOKING_ID));
    fd.append('booking_source', sel.value);
    fd.append('_csrf', token);
    sel.disabled = true;
    fetch('ajax_booking_actions.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d && d.success) { window.location.reload(); return; }
        throw new Error((d && d.error) || 'Could not change the source.');
      })
      .catch(function (e) {
        alert(e.message || 'Could not change the source.');
        sel.value = sel.getAttribute('data-current');
        sel.disabled = false;
      });
  });
});
</script>
<script src="<?= h($arsBvJsHref) ?>"></script>

<div>
<?= ars_ds_workspace_tabs([
    ['id' => 'overview', 'label' => 'Overview', 'icon' => 'layout-dashboard', 'active' => true],
    ['id' => 'money', 'label' => 'Money', 'icon' => 'wallet'],
    ['id' => 'deposit', 'label' => 'Deposit', 'icon' => 'shield'],
    ['id' => 'extend', 'label' => 'Extend', 'icon' => 'calendar-range'],
    ['id' => 'timeline', 'label' => 'Timeline', 'icon' => 'activity'],
    ['id' => 'documents', 'label' => 'Documents', 'icon' => 'file-text'],
]) ?>

<div class="row g-4 mt-1">
    <div class="col-lg-8">
        <section id="ars-ws-panel-overview" data-ars-ws-panel="overview" class="ars-ws-panel is-active">
<div id="ws-overview">
        <!-- Booking Details -->
        <div class="ars-card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-person-badge me-2"></i>Stay &amp; guest</span>
                <div class="d-flex align-items-center gap-1 flex-wrap">
                    <?php
                    // The day the guest said they leave early (set on the Extend tab). Planned only; the dates and invoices are unchanged.
                    $leavingNote = null;
                    $leavingDate = ars_leaving_on_get($conn, $arsCompanyId, (int)$booking['id']);
                    if ($leavingDate !== '' && in_array(strtolower((string)$booking['status']), ['confirmed', 'checked_in', 'checked-in'], true) && !ars_booking_is_early_checkout($booking)) {
                        $leavingNote = [
                            'date' => date('d M Y', strtotime($leavingDate)),
                            'nights' => max(0, (int)round((strtotime((string)$booking['check_out']) - strtotime($leavingDate)) / 86400)),
                            'passed' => $leavingDate < date('Y-m-d'),
                        ];
                    }
                    // Renewing or vacant: the same choice as the Renewal column in the calendar's Upcoming vacancies.
                    $renewChoice = ars_booking_choice_map($conn, $arsCompanyId, [(int)$booking['id']])[(int)$booking['id']] ?? '';
                    $renewCan = (ars_user_has_core($conn) || ars_user_has_ops($conn))
                        && in_array(strtolower((string)$booking['status']), ['confirmed', 'checked_in', 'checked-in', 'pending'], true);
                    if ($renewCan || $renewChoice !== ''):
                    ?>
                    <?php if ($renewCan): ?>
                    <select id="renewChoiceSel" class="ars-renew-tag ars-renew-tag--<?= h($renewChoice !== '' ? $renewChoice : 'none') ?>" aria-label="Renewing or vacant" title="Renewing or vacant: also shown in the calendar's Upcoming vacancies">
                        <option value=""<?= $renewChoice === '' ? ' selected' : '' ?>>Renewal: not set</option>
                        <option value="renewing"<?= $renewChoice === 'renewing' ? ' selected' : '' ?>>Renewing</option>
                        <option value="vacant"<?= $renewChoice === 'vacant' ? ' selected' : '' ?>>Vacant</option>
                    </select>
                    <?php else: ?>
                    <span class="ars-renew-tag ars-renew-tag--<?= h($renewChoice) ?>"><?= $renewChoice === 'vacant' ? 'Vacant' : 'Renewing' ?></span>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php if (!empty($booking['is_historical'])): ?>
                    <span class="badge bg-secondary">Historical</span>
                    <?php endif; ?>
                    <?php
                    $pm = $booking['pricing_mode'] ?? 'nightly';
                    if ($pm && $pm !== 'nightly'):
                    ?>
                    <span class="badge bg-info text-dark"><?= h(str_replace('_', ' ', $pm)) ?></span>
                    <?php endif; ?>
                    <?php
                    $vatVm = ars_normalize_vat_mode((string)($booking['vat_mode'] ?? 'exclusive'));
                    if ($vatVm === 'inclusive'):
                    ?>
                    <span class="badge bg-light text-dark border">VAT inclusive</span>
                    <?php elseif ($vatVm === 'none'): ?>
                    <span class="badge bg-light text-dark border">No VAT</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-6 col-md-4"><strong class="text-muted d-block small">Guest</strong><a href="guest_view.php?id=<?= $booking['guest_id'] ?>" class="text-decoration-none fw-semibold"><?= h($booking['first_name'] . ' ' . $booking['last_name']) ?></a></div>
                    <div class="col-6 col-md-4"><strong class="text-muted d-block small">Phone</strong><?= h($booking['guest_phone'] ?: '—') ?></div>
                    <div class="col-6 col-md-4"><strong class="text-muted d-block small">Email</strong><?= h($booking['guest_email'] ?: '—') ?></div>
                    <div class="col-6 col-md-4"><strong class="text-muted d-block small">Unit</strong><a href="unit_profile.php?id=<?= (int)$booking['unit_id'] ?>" class="text-decoration-none fw-semibold"><?= h($booking['unit_number']) ?></a> — <?= h($booking['building_name']) ?>
                        <?php
                        $bvMoves = ars_unit_moves_for_bookings($conn, $arsCompanyId, [(int)$booking['id']])[(int)$booking['id']] ?? [];
                        $bvUnitNames = [];
                        if ($bvMoves) {
                            foreach (ars_fetch_short_term_units($conn, $arsCompanyId) as $bvU) { $bvUnitNames[(int)$bvU['id']] = (string)$bvU['unit_number']; }
                        }
                        foreach ($bvMoves as $bvM): ?>
                        <div class="small text-muted" title="<?= h($bvM['reason']) ?>">Moved from unit <?= h($bvUnitNames[(int)$bvM['from_unit_id']] ?? (string)$bvM['from_unit_id']) ?> on <?= h(date('j M Y', strtotime((string)$bvM['move_date']))) ?> · <?= h($bvM['reason']) ?></div>
                        <?php endforeach; ?>
                        <?php if (ars_user_has_core($conn) && in_array(strtolower((string)$booking['status']), ['confirmed', 'checked_in', 'checked-in'], true)): ?>
                        <div><button type="button" class="btn btn-link btn-sm p-0" data-bs-toggle="modal" data-bs-target="#changeUnitModal"><i class="bi bi-arrow-left-right me-1"></i>Change unit</button></div>
                        <?php endif; ?>
                    </div>
                    <div class="col-6 col-md-4"><strong class="text-muted d-block small">Check-in</strong><?= h($booking['check_in']) ?><?php if ($booking['status'] === 'pending' && !$finLocked): ?> <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-bs-toggle="modal" data-bs-target="#editStayDatesModal">Edit</button><?php endif; ?></div>
                    <div class="col-6 col-md-4">
                      <strong class="text-muted d-block small">Check-out (planned)</strong>
                      <?= h($booking['check_out']) ?>
                      <?php if ($booking['status'] === 'pending' && !$finLocked): ?>
                        <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-bs-toggle="modal" data-bs-target="#editStayDatesModal">Edit</button>
                      <?php endif; ?>
                      <?php if ($leavingNote): ?>
                      <div class="mt-1"><span class="badge bg-warning text-dark"><i class="bi bi-box-arrow-right me-1"></i>Leaving on <?= h($leavingNote['date']) ?></span></div>
                      <?php endif; ?>
                      <?php if (ars_booking_is_early_checkout($booking)): ?>
                        <div class="mt-1">
                          <span class="badge bg-warning text-dark">Earlier check-out</span>
                          <span class="small fw-semibold ms-1"><?= h(ars_booking_effective_check_out($booking)) ?></span>
                        </div>
                        <div class="small text-muted mt-1">Stay nights were not refunded.</div>
                      <?php elseif (!empty($booking['actual_check_out']) && (string)$booking['actual_check_out'] !== (string)$booking['check_out']): ?>
                        <div class="mt-1 small text-muted">Actual: <?= h($booking['actual_check_out']) ?></div>
                      <?php endif; ?>
                    </div>
                    <div class="col-6 col-md-3"><strong class="text-muted d-block small">Nights</strong><?= (int)$booking['nights'] ?></div>
                    <div class="col-6 col-md-3"><strong class="text-muted d-block small">Guests</strong><?= (int)$booking['num_guests'] ?></div>
                    <?php
                    $bkSource = ($booking['booking_source'] ?? 'direct') === 'airbnb' ? 'airbnb' : 'direct';
                    // A booking the email sync linked to an Airbnb code keeps its source.
                    $bkSourceFixed = !empty($booking['channel_ref']);
                    ?>
                    <div class="col-6 col-md-3"><strong class="text-muted d-block small">Source</strong>
                      <?php if ($bkSourceFixed): ?>
                        <?= h(ars_ui_booking_source_label($bkSource)) ?>
                      <?php else: ?>
                        <select id="arsBookingSource" class="form-select form-select-sm" style="max-width:9rem;" data-current="<?= h($bkSource) ?>">
                          <option value="direct" <?= $bkSource === 'direct' ? 'selected' : '' ?>>ARS</option>
                          <option value="airbnb" <?= $bkSource === 'airbnb' ? 'selected' : '' ?>>AIR-BNB</option>
                        </select>
                      <?php endif; ?>
                    </div>
                    <?php
                    // The rate the stay is let at; not part of the booking total. The next extension is priced from it.
                    $dispRateType = (string)($booking['display_rate_type'] ?? '');
                    $dispRate = $booking['display_rate'] ?? null;
                    $abrLast = abr_last_change($conn, $arsCompanyId, $bookingId);
                    ?>
                    <div class="col-6 col-md-3"><strong class="text-muted d-block small">Rate
                        <?php if (!$isCancelled): ?><button type="button" class="btn btn-link btn-sm p-0 ms-1 align-baseline" data-bs-toggle="modal" data-bs-target="#abrModal">Edit</button><?php endif; ?></strong>
                        <?= h(abr_label($dispRateType, $dispRate)) ?>
                        <?php if ($dispRateType === 'monthly' && (float)$dispRate > 0): ?>
                        <div class="small text-muted">Daily AED <?= number_format(abr_next_night_price($booking), 2) ?> (÷ 30)</div>
                        <?php endif; ?>
                    </div>
                    <div class="col-6 col-md-3"><strong class="text-muted d-block small">Created</strong><?= h(date('M j, Y', strtotime($booking['created_at']))) ?></div>
                    <?php if ($revenueJournal): ?>
                    <div class="col-6 col-md-3"><strong class="text-muted d-block small">Revenue journal</strong>
                      <a class="badge text-decoration-none bg-<?= $revenueJournal['is_reversed'] ? 'danger' : ($revenueJournal['is_posted'] ? 'success' : 'warning') ?>" href="<?= h($journalViewBase . (int)$revenueJournal['id'] . $journalCompanyQs) ?>" target="_blank" rel="noopener"><?= h($revenueJournal['journal_number']) ?></a>
                    </div>
                    <?php endif; ?>
                    <?php if ($booking['expires_at'] && $booking['status'] === 'pending'): ?>
                    <div class="col-6 col-md-3"><strong class="text-muted d-block small">Expires</strong><span class="text-danger"><?= h(date('M j, H:i', strtotime($booking['expires_at']))) ?></span></div>
                    <?php endif; ?>
                    <?php if ($booking['special_requests']): ?>
                    <div class="col-12"><strong class="text-muted d-block small">Special Requests</strong><?= nl2br(h($booking['special_requests'])) ?></div>
                    <?php endif; ?>
                    <?php if ($booking['internal_notes']): ?>
                    <div class="col-12"><strong class="text-muted d-block small">Internal Notes</strong><?= nl2br(h($booking['internal_notes'])) ?></div>
                    <?php endif; ?>
                    <?php
                    // Stay type shown on the calendar (M monthly, N night stay): the office's choice, else automatic.
                    $stayCan = ars_user_has_core($conn) || ars_user_has_ops($conn);
                    $typeSet = ars_booking_staytype_map($conn, $arsCompanyId, [(int)$booking['id']])[(int)$booking['id']] ?? '';
                    $typeAuto = ars_cal_stay_type_auto($booking);
                    $typeLabel = ars_cal_stay_type_labels();
                    ?>
                    <div class="col-12 col-md-4"><strong class="text-muted d-block small">Stay type</strong>
                      <?php if ($stayCan): ?>
                        <select id="stayTypeSel" class="form-select form-select-sm">
                          <option value=""<?= $typeSet === '' ? ' selected' : '' ?>>Automatic (<?= h($typeLabel[$typeAuto]) ?>)</option>
                          <option value="monthly"<?= $typeSet === 'monthly' ? ' selected' : '' ?>>M &middot; Monthly</option>
                          <option value="nightly"<?= $typeSet === 'nightly' ? ' selected' : '' ?>>N &middot; Night stay</option>
                        </select>
                        <div class="small text-muted mt-1" id="stayTypeMsg" aria-live="polite">Shown on the calendar bar.</div>
                      <?php else: ?>
                        <?= h($typeLabel[$typeSet !== '' ? $typeSet : $typeAuto]) ?>
                      <?php endif; ?>
                    </div>
                    <?php $contractNow = ars_contract_status_get($conn, $arsCompanyId, (int)$booking['id']); ?>
                    <div class="col-12 col-md-4"><strong class="text-muted d-block small">Contract status</strong>
                      <?php if ($stayCan): ?>
                        <select id="contractStatusSel" class="form-select form-select-sm">
                          <option value=""<?= $contractNow['status'] === '' ? ' selected' : '' ?>>Not sent</option>
                          <?php foreach (ars_contract_statuses() as $ck => $cl): ?>
                          <option value="<?= h($ck) ?>"<?= $contractNow['status'] === $ck ? ' selected' : '' ?>><?= h($cl) ?></option>
                          <?php endforeach; ?>
                        </select>
                        <div class="small text-muted mt-1" id="contractStatusMsg" aria-live="polite"><?= $contractNow['status'] !== '' && $contractNow['at'] !== '' ? h(($contractNow['by'] !== '' ? $contractNow['by'] . ' · ' : '') . date('j M Y, H:i', strtotime($contractNow['at']))) : 'Sent, signed by the tenant, or signed by both parties.' ?></div>
                      <?php else: ?>
                        <?= h($contractNow['status'] !== '' ? ars_contract_statuses()[$contractNow['status']] : 'Not sent') ?>
                      <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Latest status: one line the office keeps up to date (saved on its own, not part of the timeline) -->
        <?php
        $latestStatus = ars_booking_status_get($conn, $arsCompanyId, (int)$booking['id']);
        $canStatus = ars_user_has_core($conn) || ars_user_has_ops($conn);
        ?>
        <div class="ars-card mb-4" id="latest-status-card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-chat-square-text me-2"></i>Latest status</span>
                <small class="text-muted" id="latestStatusMeta"><?= $latestStatus ? h(($latestStatus['by'] !== '' ? $latestStatus['by'] . ' · ' : '') . date('j M Y, H:i', strtotime($latestStatus['at']))) : 'Not written yet' ?></small>
            </div>
            <div class="card-body">
                <?php if ($canStatus): ?>
                <textarea id="latestStatusText" class="form-control" rows="2" maxlength="500"
                          placeholder="Write the latest status, for example: guest will pay on Sunday, waiting for the renewal contract..."><?= h($latestStatus['text'] ?? '') ?></textarea>
                <div class="d-flex justify-content-between align-items-center mt-2">
                    <small class="text-muted" id="latestStatusMsg" aria-live="polite">Shown on the calendar when you hover the booking.</small>
                    <button type="button" class="btn btn-ars btn-sm" id="latestStatusSave"><i class="bi bi-check2 me-1"></i>Save status</button>
                </div>
                <?php else: ?>
                <div><?= $latestStatus ? nl2br(h($latestStatus['text'])) : '<span class="text-muted">No status written yet.</span>' ?></div>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($canStatus): ?>
        <script>
        (function () {
            var csSel = document.getElementById('contractStatusSel');
            if (csSel) {
                csSel.addEventListener('change', function () {
                    var meta = document.querySelector('meta[name="csrf-token"]');
                    var fd = new FormData();
                    fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
                    fd.append('action', 'contract_status');
                    fd.append('booking_id', <?= (int)$booking['id'] ?>);
                    fd.append('contract_status', csSel.value);
                    var cm = document.getElementById('contractStatusMsg');
                    cm.textContent = 'Saving...';
                    fetch('ajax_booking_status.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function (r) { return r.json(); })
                        .then(function (d) { cm.textContent = d.success ? (d.status ? 'Saved · ' + (d.by ? d.by + ' · ' : '') + d.at : 'Saved.') : (d.error || 'Could not save.'); })
                        .catch(function () { cm.textContent = 'Could not save.'; });
                });
            }
            var typeSel = document.getElementById('stayTypeSel');
            if (typeSel) {
                typeSel.addEventListener('change', function () {
                    var meta = document.querySelector('meta[name="csrf-token"]');
                    var fd = new FormData();
                    fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
                    fd.append('action', 'stay_type');
                    fd.append('booking_id', <?= (int)$booking['id'] ?>);
                    fd.append('stay_type', typeSel.value);
                    var tm = document.getElementById('stayTypeMsg');
                    tm.textContent = 'Saving...';
                    fetch('ajax_booking_status.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function (r) { return r.json(); })
                        .then(function (d) { tm.textContent = d.success ? 'Saved. The calendar shows it now.' : (d.error || 'Could not save.'); })
                        .catch(function () { tm.textContent = 'Could not save.'; });
                });
            }
            var btn = document.getElementById('latestStatusSave');
            if (!btn) { return; }
            btn.addEventListener('click', function () {
                var meta = document.querySelector('meta[name="csrf-token"]');
                var fd = new FormData();
                fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
                fd.append('booking_id', <?= (int)$booking['id'] ?>);
                fd.append('status_text', document.getElementById('latestStatusText').value);
                var msg = document.getElementById('latestStatusMsg');
                btn.disabled = true; msg.textContent = 'Saving...';
                fetch('ajax_booking_status.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        btn.disabled = false;
                        if (!d.success) { msg.textContent = d.error || 'Could not save.'; return; }
                        document.getElementById('latestStatusText').value = d.text;
                        document.getElementById('latestStatusMeta').textContent = d.text === '' ? 'Cleared' : (d.by ? d.by + ' · ' : '') + d.at;
                        msg.textContent = 'Saved.';
                    })
                    .catch(function () { btn.disabled = false; msg.textContent = 'Could not save.'; });
            });
        })();
        </script>
        <?php endif; ?>

        <!-- Status Actions (duplicate kept for overview scroll context; primary actions live in sticky identity) -->
        <?php if (!in_array($booking['status'], ['completed','cancelled','expired'])): ?>
        <div class="ars-card mb-4 d-lg-none" id="status-actions">
            <div class="card-header"><i class="bi bi-lightning me-2"></i>Lifecycle</div>
            <div class="card-body d-flex flex-wrap gap-2">
                <?php if ($booking['status'] === 'pending'): ?>
                <button type="button" class="btn btn-ars btn-sm" data-ars-action="confirm"><i class="bi bi-check-circle me-1"></i>Confirm</button>
                <?php if (!$finLocked): ?>
                <button type="button" class="btn btn-ars-outline btn-sm" data-bs-toggle="modal" data-bs-target="#editStayDatesModal"><i class="bi bi-calendar-range me-1"></i>Edit stay dates</button>
                <?php endif; ?>
                <?php endif; ?>
                <?php if ($booking['status'] === 'confirmed'): ?>
                <?php if ($ampInOn): ?><a class="btn btn-warning btn-sm" href="move_in_view.php?booking_id=<?= (int)$booking['id'] ?>"><i class="bi bi-box-arrow-in-right me-1"></i>Move-In</a><?php else: ?>
                <button class="btn btn-warning btn-sm" onclick="bookingAction('checkin')"><i class="bi bi-box-arrow-in-right me-1"></i>Check In</button><?php endif; ?>
                <?php endif; ?>
                <?php if ($booking['status'] === 'checked_in'): ?>
                <?php if ($ampOutOn): ?><a class="btn btn-info btn-sm text-white" href="move_out_view.php?booking_id=<?= (int)$booking['id'] ?>"><i class="bi bi-box-arrow-right me-1"></i>Move-Out</a><?php else: ?>
                <button class="btn btn-info btn-sm text-white" data-ars-action="checkout"><i class="bi bi-box-arrow-right me-1"></i>Check Out</button><?php endif; ?>
                <?php endif; ?>
                <?php if ($booking['status'] === 'checked_out'): ?>
                <?php if ($ampOutOn && !empty($ampOut) && $ampOut['status'] !== 'completed'): ?><a class="btn btn-primary btn-sm" href="move_out_view.php?booking_id=<?= (int)$booking['id'] ?>"><i class="bi bi-box-arrow-right me-1"></i>Finish Move-Out</a><?php else: ?>
                <button class="btn btn-primary btn-sm" onclick="bookingAction('complete')"><i class="bi bi-check2-all me-1"></i>Mark Complete</button><?php endif; ?>
                <?php endif; ?>
                <?php if (in_array($booking['status'], ['pending','confirmed'])): ?>
                <button class="btn btn-outline-danger btn-sm" onclick="if(confirm('Cancel this booking?')) bookingAction('cancel')"><i class="bi bi-x-circle me-1"></i>Cancel</button>
                <?php endif; ?>
                <a href="maintenance.php" class="btn btn-outline-secondary btn-sm" onclick="sessionStorage.setItem('prefillMaintUnit','<?= $booking['unit_id'] ?>'); sessionStorage.setItem('prefillMaintBooking','<?= (int)$bookingId ?>')"><i class="bi bi-wrench me-1"></i>Report Issue</a>
            </div>
        </div>
        <?php endif; ?>
<?php
// Capture lifecycle requests card into overview (keeps one Overview panel).
ob_start();
?>
        <div class="ars-card mb-4" id="lifecycle-requests">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-chat-square-text me-2"></i>Guest Lifecycle Requests</span>
                <span class="badge bg-secondary"><?= count($lifecycleRequests) ?></span>
            </div>
            <div class="table-responsive">
                <table class="table ars-table ars-mobile-cards mb-0">
                    <thead><tr><th>Requested</th><th>Type</th><th>Status</th><th>Guest Details</th><th>Admin Note</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if (empty($lifecycleRequests)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-3">No lifecycle requests from guest yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($lifecycleRequests as $req): ?>
                        <tr>
                            <td data-label="Requested"><?= h($req['created_at']) ?></td>
                            <td data-label="Type">
                                <span class="badge bg-info text-dark"><?= h(ucfirst(str_replace('_', ' ', (string)$req['request_type']))) ?></span>
                                <?php if (!empty($req['contact_subject'])): ?>
                                    <div class="small text-muted mt-1"><?= h($req['contact_subject']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td data-label="Status">
                                <?php
                                $st = (string)$req['status'];
                                $stClass = $st === 'approved' ? 'success' : ($st === 'rejected' ? 'danger' : ($st === 'cancelled' ? 'secondary' : 'warning text-dark'));
                                ?>
                                <span class="badge bg-<?= $stClass ?>"><?= h($st) ?></span>
                            </td>
                            <td data-label="Guest Details">
                                <?php if (!empty($req['guest_note'])): ?><div><?= nl2br(h($req['guest_note'])) ?></div><?php endif; ?>
                                <?php if (!empty($req['requested_check_out'])): ?><div class="small text-muted">Requested check-out: <?= h($req['requested_check_out']) ?></div><?php endif; ?>
                                <?php if (!empty($req['requested_check_in'])): ?><div class="small text-muted">Requested check-in: <?= h($req['requested_check_in']) ?></div><?php endif; ?>
                                <?php if (!empty($req['requested_time'])): ?><div class="small text-muted">Requested time: <?= h($req['requested_time']) ?></div><?php endif; ?>
                            </td>
                            <td data-label="Admin Note">
                                <?= $req['admin_note'] ? nl2br(h($req['admin_note'])) : '—' ?>
                                <?php if (!empty($req['reviewed_by_name'])): ?><div class="small text-muted mt-1">By: <?= h($req['reviewed_by_name']) ?></div><?php endif; ?>
                            </td>
                            <td data-label="Action">
                                <?php if ($req['status'] === 'pending'): ?>
                                    <button class="btn btn-success btn-sm mb-1" onclick="reviewLifecycleRequest(<?= (int)$req['id'] ?>, 'approve_lifecycle_request')">Approve</button>
                                    <button class="btn btn-outline-danger btn-sm" onclick="reviewLifecycleRequest(<?= (int)$req['id'] ?>, 'reject_lifecycle_request')">Reject</button>
                                <?php else: ?>
                                    <span class="text-muted small d-block mb-1">Reviewed</span>
                                    <?php
                                    $canReapply = $req['status'] === 'approved'
                                        && in_array((string)$req['request_type'], ['extension', 'cancellation', 'early_checkin', 'late_checkout', 'support'], true)
                                        && (
                                            ((string)$req['request_type'] === 'extension'
                                                && !empty($req['requested_check_out'])
                                                && (string)$req['requested_check_out'] !== (string)$booking['check_out'])
                                            || ((string)$req['request_type'] === 'cancellation'
                                                && (string)$booking['status'] !== 'cancelled')
                                        );
                                    ?>
                                    <?php if ($canReapply): ?>
                                        <button class="btn btn-outline-primary btn-sm" onclick="reviewLifecycleRequest(<?= (int)$req['id'] ?>, 'reapply_lifecycle_request')">Apply to booking</button>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
<?php
$arsWsLifecycleHtml = ob_get_clean();
echo $arsWsLifecycleHtml;
?>
<div class="ars-card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-box-seam me-1"></i> Material requests for this booking</span>
        <a class="btn btn-sm btn-ars-outline" href="my_material_requests.php">My material requests</a>
    </div>
    <div class="card-body">
        <p class="small text-muted mb-2">Stock requests linked to this booking (any user). Check before submitting another request.</p>
        <?php
        $companyId = $arsCompanyId;
        $rows = $matReqForBooking;
        $detailPage = 'material_request_view.php';
        $showRequestedBy = true;
        require __DIR__ . '/../../includes/inventory/partials/material_requests_list_table.php';
        ?>
    </div>
</div>
        <?php
        // Calendar box: the day the bar is green up to, the two colours, and the hover lines. Display only.
        $csSet = ars_cs_get_map($conn, $arsCompanyId, [(int)$booking['id']])[(int)$booking['id']] ?? null;
        $csCan = ars_user_has_core($conn);
        $csOccEnd = (string)($booking['actual_check_out'] ?: $booking['check_out']);
        $csAuto = ars_cs_auto_paid_until((string)$booking['check_in'], $csOccEnd, $planSchedule ?? null, (float)$stayTotal, (float)$balanceDue);
        $csHover = $csSet['hover'] ?? ars_cs_default_hover();
        ?>
        <div class="ars-card mb-4" id="calendar-settings-card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-calendar3 me-2"></i>Calendar <small class="text-muted fw-normal ms-2">How this booking shows on the ARS calendar</small></span>
                <button type="button" class="btn btn-sm btn-ars-outline" id="csToggle" data-bs-toggle="collapse" data-bs-target="#calendarSettingsBody" aria-expanded="false" aria-controls="calendarSettingsBody" title="Open the calendar settings" aria-label="Open or close the calendar settings"><i class="bi bi-plus-lg"></i></button>
            </div>
            <div class="collapse" id="calendarSettingsBody">
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-12 col-md-4">
                        <label class="form-label fw-semibold small" for="csPaidUntil">Paid until</label>
                        <input type="date" id="csPaidUntil" class="form-control form-control-sm" value="<?= h($csSet['paid_until'] ?? $csAuto) ?>" data-auto="<?= h($csAuto) ?>" data-saved="<?= h($csSet['paid_until'] ?? '') ?>"<?= $csCan ? '' : ' disabled' ?>>
                        <div class="form-text"><?= !empty($csSet['paid_until']) ? 'Set by the office. The money says ' . h(date('d M Y', strtotime($csAuto))) . '.' : 'Worked out from the money received.' ?> The bar is green up to this day.</div>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label fw-semibold small" for="csPaidColor">Paid colour</label>
                        <input type="color" id="csPaidColor" class="form-control form-control-color" value="<?= h($csSet['paid_color'] ?? '#059669') ?>" data-saved="<?= h($csSet['paid_color'] ?? '') ?>"<?= $csCan ? '' : ' disabled' ?>>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label fw-semibold small" for="csUnpaidColor">Unpaid colour</label>
                        <input type="color" id="csUnpaidColor" class="form-control form-control-color" value="<?= h($csSet['unpaid_color'] ?? '#b42344') ?>" data-saved="<?= h($csSet['unpaid_color'] ?? '') ?>"<?= $csCan ? '' : ' disabled' ?>>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label fw-semibold small" for="csReason">Reason <span class="text-muted fw-normal">(needed when the date changes)</span></label>
                        <input type="text" id="csReason" class="form-control form-control-sm" maxlength="255"<?= $csCan ? '' : ' disabled' ?>>
                    </div>
                    <div class="col-12">
                        <strong class="d-block small mb-1">Hover card shows</strong>
                        <div class="row g-1">
                            <?php foreach (ars_cs_hover_fields() as $hk => $hl): ?>
                            <div class="col-12 col-sm-6 col-lg-4">
                                <label class="form-check small mb-0">
                                    <input type="checkbox" class="form-check-input cs-hover" value="<?= h($hk) ?>"<?= in_array($hk, $csHover, true) ? ' checked' : '' ?><?= $csCan ? '' : ' disabled' ?>>
                                    <span class="form-check-label"><?= h($hl) ?></span>
                                </label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <?php if ($csCan): ?>
                <div class="d-flex justify-content-between align-items-center mt-3 flex-wrap gap-2">
                    <small class="text-muted" id="csMsg" aria-live="polite"></small>
                    <span class="d-flex gap-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="csReset">Reset to default</button>
                        <button type="button" class="btn btn-ars btn-sm" id="csSave"><i class="bi bi-check2 me-1"></i>Save</button>
                    </span>
                </div>
                <script>
                (function () {
                    var bid = <?= (int)$booking['id'] ?>;
                    var $ = function (id) { return document.getElementById(id); };
                    var touched = {};
                    ['csPaidColor', 'csUnpaidColor'].forEach(function (id) { $(id).addEventListener('input', function () { touched[id] = true; }); });
                    function send(reset) {
                        var meta = document.querySelector('meta[name="csrf-token"]');
                        var fd = new FormData();
                        fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
                        fd.append('action', 'save_calendar_settings');
                        fd.append('booking_id', bid);
                        if (reset) {
                            fd.append('reset', '1');
                        } else {
                            var pu = $('csPaidUntil');
                            // Left on the worked-out day and never set by hand: stays automatic.
                            fd.append('paid_until', (pu.value === pu.getAttribute('data-auto') && !pu.getAttribute('data-saved')) ? '' : pu.value);
                            fd.append('paid_color', touched.csPaidColor ? $('csPaidColor').value : $('csPaidColor').getAttribute('data-saved'));
                            fd.append('unpaid_color', touched.csUnpaidColor ? $('csUnpaidColor').value : $('csUnpaidColor').getAttribute('data-saved'));
                            fd.append('hover_set', '1');
                            fd.append('hover', Array.prototype.map.call(document.querySelectorAll('.cs-hover:checked'), function (c) { return c.value; }).join(','));
                        }
                        fd.append('reason', $('csReason').value);
                        $('csMsg').textContent = 'Saving...';
                        fetch('ajax_booking_actions.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                            .then(function (r) { return r.json(); })
                            .then(function (d) {
                                if (d.success) { window.location.reload(); return; }
                                $('csMsg').textContent = d.error || 'Could not save.';
                            })
                            .catch(function () { $('csMsg').textContent = 'Could not save.'; });
                    }
                    $('csSave').addEventListener('click', function () { send(false); });
                    $('csReset').addEventListener('click', function () {
                        if (confirm('Put this booking back to the default calendar look?')) { send(true); }
                    });
                })();
                </script>
                <?php endif; ?>
            </div>
            </div>
        </div>
        <script>
        (function () {
            var body = document.getElementById('calendarSettingsBody'), icon = document.querySelector('#csToggle i');
            if (!body || !icon) return;
            body.addEventListener('show.bs.collapse', function () { icon.className = 'bi bi-dash-lg'; });
            body.addEventListener('hide.bs.collapse', function () { icon.className = 'bi bi-plus-lg'; });
        })();
        </script>

        </div>
        </section>

        <section id="ars-ws-panel-timeline" data-ars-ws-panel="timeline" class="ars-ws-panel">
        <div id="ws-activity">
        <!-- Booking Activity Center -->
        <div class="ars-card mb-4" id="activity-center">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-activity me-2"></i>Booking Activity Center</span>
                <span class="badge bg-light text-dark border" id="activityTotalBadge">—</span>
            </div>
            <div class="card-body pb-2">
                <div class="ars-activity-filters d-flex flex-wrap gap-1 mb-3" role="tablist" aria-label="Activity filters">
                    <?php
                    $activityFilters = [
                        'all' => 'All',
                        'operational' => 'Operational',
                        'financial' => 'Financial',
                        'payment' => 'Payments',
                        'accounting' => 'Accounting',
                        'housekeeping' => 'Housekeeping',
                        'maintenance' => 'Maintenance',
                        'notes' => 'Notes',
                        'documents' => 'Documents',
                        'system' => 'System',
                    ];
                    foreach ($activityFilters as $fkey => $flabel):
                    ?>
                    <button type="button" class="btn btn-sm ars-activity-filter <?= $fkey === 'all' ? 'active' : '' ?>" data-filter="<?= h($fkey) ?>"><?= h($flabel) ?></button>
                    <?php endforeach; ?>
                </div>
                <div id="activityFeed" class="ars-activity-feed" aria-live="polite">
                    <div class="text-center text-muted py-4"><div class="spinner-border spinner-border-sm me-2"></div>Loading activity…</div>
                </div>
                <div class="text-center mt-2 mb-1">
                    <button type="button" class="btn btn-ars-outline btn-sm d-none" id="activityLoadMore">Load more</button>
                </div>
            </div>
        </div>
        </div>
        </section>

        <section id="ars-ws-panel-money" data-ars-ws-panel="money" class="ars-ws-panel">
        <div id="ws-money">
        <!-- Charges -->
        <div class="ars-card mb-4" id="charges">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-receipt me-2"></i>Charges</span>
                <?php if (!in_array($booking['status'], ['completed','cancelled','expired'])): ?>
                <button class="btn btn-ars btn-sm" data-bs-toggle="modal" data-bs-target="#addChargeModal"><i class="bi bi-plus-lg"></i></button>
                <?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table ars-table ars-mobile-cards mb-0">
                    <thead><tr><th>Type</th><th>Description</th><th>Qty</th><th>Unit Price</th><th>Total</th></tr></thead>
                    <tbody>
                    <?php if (empty($charges)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-3">No extra charges.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($charges as $ch): ?>
                        <tr>
                            <td data-label="Type"><span class="badge bg-secondary"><?= h(str_replace('_',' ',$ch['charge_type'])) ?></span></td>
                            <td data-label="Description"><?= h($ch['description']) ?></td>
                            <td data-label="Qty"><?= $ch['quantity'] ?></td>
                            <td data-label="Unit Price">AED <?= number_format((float)$ch['unit_price'],2) ?></td>
                            <td data-label="Total" class="fw-semibold">AED <?= number_format((float)$ch['total'],2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Payments -->
        <div class="ars-card mb-4" id="payments">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-cash-coin me-2"></i>Payments</span>
                <?php if (!in_array($booking['status'], ['cancelled','expired'])): ?>
                <button class="btn btn-ars btn-sm" data-bs-toggle="modal" data-bs-target="#addPaymentModal"><i class="bi bi-plus-lg"></i></button>
                <?php endif; ?>
            </div>
            <?php
            $pmShowStripe = false;
            $pmShowLink = false;
            foreach ($payments as $pm) {
                if (!empty($pm['gateway_payment_intent_id'])) $pmShowStripe = true;
                if (!empty($pm['payment_link_url'])) $pmShowLink = true;
            }
            $pmColspan = 9 + ($pmShowStripe ? 1 : 0) + ($pmShowLink ? 1 : 0);
            ?>
            <div class="table-responsive">
                <table class="table ars-table ars-mobile-cards ars-pay-table mb-0 align-middle">
                    <thead><tr>
                        <th>Date</th><th>Method</th><th class="text-end">Total amount</th><th class="text-end">Received amount</th><th class="text-end">Outstanding</th><th>Reference</th><th class="text-end">Nights</th><th>GL account</th>
                        <?php if ($pmShowStripe): ?><th>Stripe</th><?php endif; ?>
                        <?php if ($pmShowLink): ?><th>Link</th><?php endif; ?>
                        <th></th>
                    </tr></thead>
                    <tbody>
                    <?php if (empty($payments)): ?>
                        <tr><td colspan="<?= $pmColspan ?>" class="text-center text-muted py-3">No payments recorded.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($paymentRows as $pm):
                        if (!empty($pm['is_extension_line'])):
                            $pmBalAfter = $paymentBalanceAfter[(int)$pm['id']] ?? 0.0;
                    ?>
                        <tr>
                            <td data-label="Date" class="text-nowrap"><?= $pm['payment_date'] !== '' ? h(date('d M Y', strtotime($pm['payment_date']))) : '&mdash;' ?></td>
                            <td data-label="Method">
                                <span class="badge bg-secondary"><?= h(($pm['line_label'] ?? '') !== '' ? $pm['line_label'] : 'Extension') ?></span>
                                <?php if ($pm['extended_from'] !== '' && $pm['extended_to'] !== ''): ?>
                                <small class="text-muted d-block text-nowrap"><?= h(date('d M', strtotime($pm['extended_from']))) ?> &rarr; <?= h(date('d M Y', strtotime($pm['extended_to']))) ?></small>
                                <?php endif; ?>
                            </td>
                            <td data-label="Total amount" class="text-end ars-tabular text-nowrap">AED <?= number_format((float)$pm['total_amount'], 2) ?></td>
                            <td data-label="Received amount" class="text-end text-muted text-nowrap">AED 0.00</td>
                            <td data-label="Balance after" class="text-end ars-tabular text-nowrap">
                                <span class="<?= $pmBalAfter <= 0.009 ? 'text-success' : 'text-danger' ?>">AED <?= number_format($pmBalAfter, 2) ?></span>
                            </td>
                            <td data-label="Reference"><?= ($pm['line_label'] ?? '') !== '' ? 'Price correction of a paid period' : 'Extension invoice' ?></td>
                            <td data-label="Nights" class="text-end ars-tabular text-nowrap"><?= $pm['nights'] > 0 ? (int)$pm['nights'] : '&mdash;' ?></td>
                            <td data-label="GL account">&mdash;</td>
                            <?php if ($pmShowStripe): ?><td data-label="Stripe">&mdash;</td><?php endif; ?>
                            <?php if ($pmShowLink): ?><td data-label="Link">&mdash;</td><?php endif; ?>
                            <td data-label="" class="text-end ars-pay-actions">
                                <?php
                                // The same three buttons a payment row has. The line is not a
                                // saved payment, so attach and edit open the payment form filled
                                // in for this line (saving it turns the line into a real payment
                                // row), and delete reverses the extension invoice. Once money is
                                // against the invoice the payment row carries the buttons instead.
                                $extLineOpen = (float)$pm['open'];
                                $extLineTotal = (float)$pm['total_amount'];
                                // Untouched: the payment row takes the line's Total and replaces
                                // it. Part-paid: the line stays, so the payment charges nothing.
                                $extLineFormTotal = $extLineOpen >= $extLineTotal - 0.009 ? $extLineTotal : 0.0;
                                $extLineLabel = 'Extension ' . ($pm['extended_from'] !== '' ? date('d M', strtotime($pm['extended_from'])) : '')
                                    . ($pm['extended_to'] !== '' ? ' - ' . date('d M Y', strtotime($pm['extended_to'])) : '');
                                ?>
                                <?php if ($extLineOpen > 0.009 && !in_array($booking['status'], ['cancelled','expired'])): ?>
                                <button type="button" class="btn btn-sm btn-ars-outline" title="Attach payment evidence" aria-label="Attach payment evidence for this extension"
                                        data-ars-ext-line-pay="evidence"
                                        data-total="<?= h(number_format($extLineFormTotal, 2, '.', '')) ?>"
                                        data-amount="<?= h(number_format($extLineOpen, 2, '.', '')) ?>"
                                        data-label="<?= h($extLineLabel) ?>"><i class="bi bi-paperclip"></i></button>
                                <button type="button" class="btn btn-sm btn-ars-outline" title="Enter the received amount" aria-label="Enter the received amount for this extension"
                                        data-ars-ext-line-pay="edit"
                                        data-total="<?= h(number_format($extLineFormTotal, 2, '.', '')) ?>"
                                        data-amount="<?= h(number_format($extLineOpen, 2, '.', '')) ?>"
                                        data-label="<?= h($extLineLabel) ?>"><i class="bi bi-pencil"></i></button>
                                <?php endif; ?>
                                <?php if ($extLineOpen >= $extLineTotal - 0.009): ?>
                                <button type="button" class="btn btn-sm btn-outline-danger" title="Delete this extension charge" aria-label="Delete this extension charge"
                                        data-ars-ext-line-delete="<?= (int)abs((int)$pm['id']) ?>"
                                        data-total="<?= h(number_format($extLineTotal, 2)) ?>"><i class="bi bi-trash"></i></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php
                            continue;
                        endif;
                        $pmAccCode = (string)($pm['receipt_account_code'] ?? '');
                        $pmAccName = $pmAccCode !== '' ? (string)($paymentAccountNames[$pmAccCode] ?? '') : '';
                    ?>
                        <tr>
                            <td data-label="Date" class="text-nowrap"><?= !empty($pm['payment_date']) ? h(date('d M Y', strtotime((string)$pm['payment_date']))) : '&mdash;' ?></td>
                            <td data-label="Method" class="text-nowrap">
                                <?= h(ucfirst(str_replace('_',' ',$pm['payment_method']))) ?>
                                <?php if (($pm['payment_gateway'] ?? '') === 'stripe'): ?>
                                    <span class="badge bg-dark ms-1">Stripe</span>
                                    <?php if (!empty($pm['payment_type'])): ?><span class="badge bg-info text-dark ms-1"><?= h($pm['payment_type']) ?></span><?php endif; ?>
                                    <span class="badge bg-<?= ($pm['gateway_status'] ?? '') === 'succeeded' ? 'success' : (in_array(($pm['gateway_status'] ?? ''), ['requires_payment_method','failed','canceled']) ? 'danger' : 'warning text-dark') ?> ms-1">
                                        <?= h($pm['gateway_status'] ?: 'pending') ?>
                                    </span>
                                    <?php if (!empty($pm['failure_message'])): ?><div class="small text-danger mt-1"><?= h($pm['failure_message']) ?></div><?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td data-label="Total amount" class="text-end ars-tabular text-nowrap">
                                AED <?= number_format($paymentRowTotal[(int)$pm['id']] ?? $stayTotal, 2) ?>
                               
                            </td>
                            <td data-label="Received amount" class="fw-semibold text-success text-end text-nowrap">
                                <?= h($pm['currency'] ?: 'AED') ?> <?= number_format((float)$pm['amount'],2) ?>
                                <?php if ((float)($pm['amount_refunded'] ?? 0) > 0): ?>
                                    <br><small class="text-warning">Refunded <?= h($pm['currency'] ?: 'AED') ?> <?= number_format((float)$pm['amount_refunded'],2) ?></small>
                                <?php endif; ?>
                            </td>
                            <td data-label="Balance after" class="text-end ars-tabular text-nowrap">
                                <?php $pmBalAfter = $paymentBalanceAfter[(int)$pm['id']] ?? null; ?>
                                <?php if ($pmBalAfter === null): ?>&mdash;<?php else: ?>
                                    <span class="<?= $pmBalAfter <= 0.009 ? 'text-success' : ($planSchedule && $dueNow <= 0.009 ? 'text-body' : 'text-danger') ?>">AED <?= number_format($pmBalAfter, 2) ?></span>
                                    <?php $pmCredit = $paymentCreditFrom[(int)$pm['id']] ?? 0.0; ?>
                                    <?php if ($pmCredit > 0.009): ?>
                                    <br><small class="text-info">+<?= number_format($pmCredit, 2) ?> credit</small>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td data-label="Reference"><?= h($pm['reference_number'] ?: '—') ?></td>
                            <?php $pmPeriod = ars_parse_reference_period($pm['reference_number'] ?? null, (string)$booking['check_in']); ?>
                            <td data-label="Nights" class="text-end ars-tabular text-nowrap">
                                <?= $pmPeriod ? (int)$pmPeriod['nights'] : '&mdash;' ?>
                            </td>
                            <td data-label="GL account" class="ars-pay-gl">
                                <?php if ($pmAccCode !== ''): ?>
                                    <span class="fw-semibold"><?= h($pmAccCode) ?></span>
                                    <?php if ($pmAccName !== ''): ?><small class="text-muted d-block text-truncate" title="<?= h($pmAccName) ?>"><?= h($pmAccName) ?></small><?php endif; ?>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <?php if ($pmShowStripe): ?>
                            <td data-label="Stripe">
                                <?php if (!empty($pm['gateway_payment_intent_id'])): ?>
                                    <code class="small"><?= h($pm['gateway_payment_intent_id']) ?></code>
                                    <?php if (!empty($pm['gateway_charge_id'])): ?><br><code class="small"><?= h($pm['gateway_charge_id']) ?></code><?php endif; ?>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <?php endif; ?>
                            <?php if ($pmShowLink): ?>
                            <td data-label="Link">
                                <?php if ($pm['payment_link_url']): ?>
                                <a href="<?= h($pm['payment_link_url']) ?>" target="_blank" class="btn btn-sm btn-outline-primary"><i class="bi bi-link-45deg"></i></a>
                                <?php if ($pm['payment_link_status'] === 'pending'): ?>
                                <span class="badge bg-warning text-dark" style="cursor:pointer" onclick="markLinkPaid(<?= (int)$pm['id'] ?>)" title="Click to mark as paid">pending</span>
                                <?php elseif ($pm['payment_link_status']): ?>
                                <span class="badge bg-success"><?= h($pm['payment_link_status']) ?></span>
                                <?php endif; ?>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <?php endif; ?>
                            <td data-label="" class="text-end ars-pay-actions">
                                <?php $pmEvidence = $paymentEvidence[(int)$pm['id']] ?? []; ?>
                                <button type="button" class="btn btn-sm <?= $pmEvidence ? 'btn-ars' : 'btn-ars-outline' ?>"
                                        title="<?= $pmEvidence ? 'Payment evidence (' . count($pmEvidence) . ')' : 'Attach payment evidence' ?>"
                                        aria-label="Payment evidence for payment #<?= (int)$pm['id'] ?>"
                                        data-ars-pay-evidence="<?= (int)$pm['id'] ?>"
                                        data-files="<?= h(json_encode($pmEvidence, JSON_UNESCAPED_UNICODE)) ?>"><i class="bi bi-paperclip"></i><?php if ($pmEvidence): ?> <?= count($pmEvidence) ?><?php endif; ?></button>
                                <?php if (($pm['payment_gateway'] ?? '') !== 'stripe'): ?>
                                <button type="button" class="btn btn-sm btn-ars-outline" title="Edit payment #<?= (int)$pm['id'] ?>" aria-label="Edit payment #<?= (int)$pm['id'] ?>"
                                        data-ars-pay-edit="<?= (int)$pm['id'] ?>"
                                        data-amount="<?= h(number_format((float)$pm['amount'], 2, '.', '')) ?>"
                                        data-total="<?= h($pm['total_amount'] === null || $pm['total_amount'] === '' ? '' : number_format((float)$pm['total_amount'], 2, '.', '')) ?>"
                                        data-method="<?= h((string)$pm['payment_method']) ?>"
                                        data-account="<?= h((string)($pm['receipt_account_code'] ?? '')) ?>"
                                        data-date="<?= h((string)$pm['payment_date']) ?>"
                                        data-reference="<?= h((string)($pm['reference_number'] ?? '')) ?>"
                                        data-notes="<?= h((string)($pm['notes'] ?? '')) ?>"><i class="bi bi-pencil"></i></button>
                                <button type="button" class="btn btn-sm btn-outline-danger" title="Delete payment #<?= (int)$pm['id'] ?>" aria-label="Delete payment #<?= (int)$pm['id'] ?>" onclick="deletePayment(<?= (int)$pm['id'] ?>, '<?= number_format((float)$pm['amount'], 2) ?>')"><i class="bi bi-trash"></i></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php if (!empty($stripeEvents)): ?>
        <div class="ars-card mb-4">
            <div class="card-header"><i class="bi bi-activity me-2"></i>Stripe Event Audit</div>
            <div class="table-responsive">
                <table class="table ars-table ars-mobile-cards mb-0">
                    <thead><tr><th>Received</th><th>Event</th><th>Status</th><th>Payment Intent</th><th>Error</th></tr></thead>
                    <tbody>
                    <?php foreach ($stripeEvents as $ev): ?>
                        <tr>
                            <td data-label="Received"><?= h($ev['created_at']) ?></td>
                            <td data-label="Event"><?= h($ev['event_type']) ?></td>
                            <td data-label="Status"><span class="badge bg-<?= $ev['status'] === 'processed' ? 'success' : ($ev['status'] === 'failed' ? 'danger' : 'secondary') ?>"><?= h($ev['status']) ?></span></td>
                            <td data-label="Payment Intent"><?= $ev['payment_intent_id'] ? '<code class="small">' . h($ev['payment_intent_id']) . '</code>' : '—' ?></td>
                            <td data-label="Error"><?= h($ev['error_message'] ?: '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
        </div>
        </section>

        <section id="ars-ws-panel-deposit" data-ars-ws-panel="deposit" class="ars-ws-panel">
        <div id="ws-deposit">
        <!-- Security Deposit -->
        <div class="ars-card mb-4" id="security-deposit">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-shield-lock me-2"></i>Security Deposit</span>
                <?= $depositBadge ?>
            </div>
            <div class="card-body">
                <?php $canEditDeposit = in_array($depositStatus, ['none', 'pending'], true); ?>
                <?php if ($canEditDeposit): ?>
                <?php $depTypedAmount = $depositCurrency !== 'AED' ? (float)$booking['deposit_currency_amount'] : $depositAmount; ?>
                <div class="row g-2 align-items-end mb-3">
                    <div class="col-5 col-sm-3 col-md-2">
                        <label class="form-label fw-semibold small mb-1" for="depositCurrencyInput">Currency</label>
                        <select id="depositCurrencyInput" class="form-select">
                            <?php foreach (ars_deposit_currencies() as $depCode => $depCurInfo): ?>
                            <option value="<?= h($depCode) ?>" data-rate="<?= h((string)($depCode === 'AED' ? 1 : (ars_deposit_last_rate($conn, $arsCompanyId, $depCode) ?? ''))) ?>" <?= $depCode === $depositCurrency ? 'selected' : '' ?>><?= h($depCurInfo['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-7 col-sm-4">
                        <label class="form-label fw-semibold small mb-1" for="depositAmountInput">Deposit amount</label>
                        <input type="number" step="0.01" min="0" id="depositAmountInput" class="form-control"
                               value="<?= $depTypedAmount > 0 ? number_format($depTypedAmount, 2, '.', '') : '' ?>"
                               placeholder="0.00">
                    </div>
                    <div class="col-7 col-sm-3 <?= $depositCurrency === 'AED' ? 'd-none' : '' ?>" id="depositRateWrap">
                        <label class="form-label fw-semibold small mb-1" for="depositRateInput" id="depositRateLabel">Rate: AED for 1 <?= h($depositCurrency) ?></label>
                        <input type="number" step="0.0001" min="0" id="depositRateInput" class="form-control"
                               value="<?= $depositCurrency !== 'AED' ? h($depositFxRateText) : '' ?>" placeholder="e.g. 3.6725">
                    </div>
                    <div class="col-sm-auto">
                        <button type="button" class="btn btn-ars btn-sm" onclick="saveSecurityDeposit()">
                            <i class="bi bi-save me-1"></i>Save amount
                        </button>
                    </div>
                    <div class="col-12">
                        <small class="text-muted">Refundable hold — separate from stay total. Guest can pay online or cash in the app.</small>
                        <small class="fw-semibold ms-1" id="depositAedHint"></small>
                        <div class="small text-muted <?= $depositCurrency === 'AED' ? 'd-none' : '' ?>" id="depositFxNote">A USD or EUR deposit is kept in the accounts in AED at this rate.</div>
                    </div>
                </div>
                <?php endif; ?>
                <?php
                // A stay split over back-to-back bookings: the deposit can be carried over from the earlier booking
                $fmtDepDay = static fn($d) => $d ? date('d M Y', strtotime((string)$d)) : '';
                $depNumOf = static function (int $id) use ($conn, $arsCompanyId): ?string {
                    if ($id <= 0) {
                        return null;
                    }
                    $s = $conn->prepare("SELECT booking_number FROM ars_bookings WHERE id = ? AND company_id = ?");
                    $s->execute([$id, $arsCompanyId]);
                    return ($n = $s->fetchColumn()) !== false ? (string)$n : null;
                };
                $depCarrySrc = !in_array($booking['status'], ['cancelled', 'expired'], true) ? ars_deposit_carry_source($conn, $booking) : null;
                $depCarriedFromId = (int)($booking['deposit_carried_from_booking_id'] ?? 0);
                $depCarriedToId = (int)($booking['deposit_carried_to_booking_id'] ?? 0);
                $depCarriedFromNo = $depositStatus !== 'none' ? $depNumOf($depCarriedFromId) : null;
                $depCarriedToNo = $depositStatus === 'none' ? $depNumOf($depCarriedToId) : null;
                $depCarryUndo = $depCarriedFromNo ? ars_deposit_carry_undo_target($conn, $booking) : null;
                ?>
                <?php if ($depCarrySrc): ?>
                <?php $srcReceived = $depCarrySrc['deposit_status'] === 'received'; ?>
                <div class="border rounded p-3 mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2" id="depositCarryBox" style="background:#fbf8ef">
                    <div>
                        <div class="fw-semibold"><i class="bi bi-arrow-right-circle me-1"></i>This stay continues from <a href="booking_view.php?id=<?= (int)$depCarrySrc['id'] ?>#security-deposit" class="text-decoration-none"><?= h($depCarrySrc['booking_number']) ?></a>
                            <span class="fw-normal text-muted">(<?= h($fmtDepDay($depCarrySrc['check_in'])) ?> → <?= h($fmtDepDay($depCarrySrc['check_out'])) ?>)</span></div>
                        <div class="small">Its deposit: <strong>AED <?= number_format((float)$depCarrySrc['deposit_amount'], 2) ?></strong> ·
                            <?php if ($srcReceived): ?>Received<?= $depCarrySrc['deposit_received_date'] ? ' ' . h($fmtDepDay($depCarrySrc['deposit_received_date'])) : '' ?><?= $depCarrySrc['deposit_payment_method'] ? ' · ' . h(ucwords(str_replace('_', ' ', (string)$depCarrySrc['deposit_payment_method']))) : '' ?>
                            <?php else: ?>Pending (not received)<?php endif; ?></div>
                        <div class="small text-muted">Carrying it over moves it to this booking. No refund and no new receipt are posted.</div>
                    </div>
                    <button type="button" class="btn btn-ars btn-sm" onclick="carryOverDeposit(<?= (int)$depCarrySrc['id'] ?>, <?= h(json_encode('Carry the deposit of AED ' . number_format((float)$depCarrySrc['deposit_amount'], 2) . ' (' . ($srcReceived ? 'received' : 'pending') . ') over from ' . $depCarrySrc['booking_number'] . ' to this booking?' . ($depositStatus === 'pending' ? "\n\nIt replaces the pending deposit of AED " . number_format($depositAmount, 2) . ' on this booking.' : ''))) ?>)">
                        <i class="bi bi-box-arrow-in-right me-1"></i>Carry over to this booking
                    </button>
                </div>
                <?php endif; ?>
                <?php if ($depCarriedFromNo): ?>
                <div class="alert alert-info py-2 small d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <span><i class="bi bi-arrow-right-circle me-1"></i>Carried over from <a href="booking_view.php?id=<?= $depCarriedFromId ?>#security-deposit"><?= h($depCarriedFromNo) ?></a>, the earlier booking of this stay.</span>
                    <?php if ($depCarryUndo): ?><button type="button" class="btn btn-sm btn-outline-secondary" onclick="undoDepositCarryOver(<?= h(json_encode('Put the deposit back on ' . $depCarriedFromNo . '?')) ?>)"><i class="bi bi-arrow-counterclockwise me-1"></i>Undo carry over</button><?php endif; ?>
                </div>
                <?php elseif ($depCarriedToNo && empty($booking['deposit_duplicate_note'])): ?>
                <div class="alert alert-secondary py-2 small mb-3"><i class="bi bi-arrow-right-circle me-1"></i>The deposit of this booking was carried over to <a href="booking_view.php?id=<?= $depCarriedToId ?>#security-deposit"><?= h($depCarriedToNo) ?></a>, where the stay continues. It will be settled there.</div>
                <?php endif; ?>
                <?php
                // The same deposit may be recorded on two bookings of one stay: either can be marked as the duplicate
                $depDupOthers = (!$depCarrySrc && !in_array($booking['status'], ['cancelled', 'expired'], true)) ? ars_deposit_duplicate_candidates($conn, $booking) : [];
                $depCanReverse = ars_deposit_can_reverse_receipt($conn);
                $depLine = static function (array $b) use ($fmtDepDay): string {
                    $st = (string)$b['deposit_status'];
                    return 'AED ' . number_format((float)$b['deposit_amount'], 2) . ' · ' . ucwords(str_replace('_', ' ', $st))
                        . ($st !== 'pending' && !empty($b['deposit_received_date']) ? ' ' . $fmtDepDay($b['deposit_received_date']) : '')
                        . (!empty($b['deposit_payment_method']) ? ' · ' . ucwords(str_replace('_', ' ', (string)$b['deposit_payment_method'])) : '');
                };
                // [label on the button, question asked, received?] or null when this deposit cannot be marked
                $depDupBtn = static function (array $dup, array $keep, bool $isThis) use ($depCanReverse): ?array {
                    if (ars_deposit_carry_state_block($dup) !== null) {
                        return null;
                    }
                    $received = $dup['deposit_status'] === 'received';
                    if ($received && !$depCanReverse) {
                        return null;
                    }
                    $what = 'the deposit of AED ' . number_format((float)$dup['deposit_amount'], 2) . ' on ' . $dup['booking_number'];
                    return [$isThis ? 'This one is the duplicate' : $dup['booking_number'] . ' is the duplicate',
                        $received
                            ? 'Mark ' . $what . " as a duplicate?\n\nIt is recorded as RECEIVED. Its receipt journal will be reversed in the accounts and the deposit removed from that booking. The deposit on " . $keep['booking_number'] . " is kept.\n\nDo this only if the money was recorded twice, not if the guest really paid twice.\n\nReason (required):"
                            : 'Mark ' . $what . ' as a duplicate? It is pending, so it is simply removed. The deposit on ' . $keep['booking_number'] . ' is kept.',
                        $received];
                };
                ?>
                <?php foreach ($depDupOthers as $depOther): ?>
                <?php $btnThis = $depDupBtn($booking, $depOther, true); $btnOther = $depDupBtn($depOther, $booking, false); ?>
                <div class="border rounded p-3 mb-3 depositDupBox" style="background:#fdf6f0;border-color:#f1d9c4 !important">
                    <div class="fw-semibold mb-1"><i class="bi bi-files me-1"></i>This stay has a deposit on two bookings</div>
                    <div class="small">This booking: <strong><?= h($depLine($booking)) ?></strong></div>
                    <div class="small"><a href="booking_view.php?id=<?= (int)$depOther['id'] ?>#security-deposit" class="text-decoration-none"><?= h($depOther['booking_number']) ?></a>
                        <span class="text-muted">(<?= h($fmtDepDay($depOther['check_in'])) ?> → <?= h($fmtDepDay($depOther['check_out'])) ?>)</span>: <strong><?= h($depLine($depOther)) ?></strong></div>
                    <?php if ($btnThis || $btnOther): ?>
                    <div class="small text-muted mt-1">If the same deposit was recorded twice, mark the duplicate. A pending one is removed; a received one is cancelled in the accounts.</div>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <?php foreach ([[$btnThis, (int)$booking['id'], (int)$depOther['id']], [$btnOther, (int)$depOther['id'], (int)$booking['id']]] as [$btn, $dupIdBtn, $keepIdBtn]): ?>
                        <?php if ($btn): ?><button type="button" class="btn btn-sm btn-outline-danger" onclick="markDepositDuplicate(<?= $dupIdBtn ?>, <?= $keepIdBtn ?>, <?= $btn[2] ? 'true' : 'false' ?>, <?= h(json_encode($btn[1])) ?>)"><i class="bi bi-files me-1"></i><?= h($btn[0]) ?></button><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <div class="small text-muted mt-1">Neither can be marked as a duplicate here: a received deposit can only be cancelled by Owner or Admin, and a settled one not at all.</div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if ($depositStatus === 'none' && !empty($booking['deposit_duplicate_note'])): ?>
                <div class="alert alert-secondary py-2 small mb-3"><i class="bi bi-files me-1"></i>Marked as duplicate<?php if ($dupOfNo = $depNumOf((int)($booking['deposit_duplicate_of_booking_id'] ?? 0))): ?> of the deposit on <a href="booking_view.php?id=<?= (int)$booking['deposit_duplicate_of_booking_id'] ?>#security-deposit"><?= h($dupOfNo) ?></a><?php endif; ?>: <?= h($booking['deposit_duplicate_note']) ?></div>
                <?php endif; ?>
                <div class="row g-3">
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Deposit Amount</strong><?php if ($depositCurrency !== 'AED'): ?><span class="fw-bold" id="depositAmountShown"><?= h(ars_deposit_in_currency($booking, $depositAmount)) ?></span><div class="small text-muted">AED <?= number_format($depositAmount, 2) ?> at <?= h($depositFxRateText) ?></div><?php else: ?><span class="fw-bold" id="depositAmountShown">AED <?= number_format($depositAmount,2) ?></span><?php endif; ?></div>
                    <?php if ($depositStatus === 'pending'): ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Received so far</strong>AED <?= number_format($depositReceivedSoFar, 2) ?><?= $depositReceivedSoFar > 0.009 ? $depFx($depositReceivedSoFar) : '' ?></div>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Still due</strong><span class="<?= $depositStillDue > 0.009 ? 'text-danger fw-semibold' : '' ?>">AED <?= number_format($depositStillDue, 2) ?></span><?= $depositStillDue > 0.009 ? $depFx($depositStillDue) : '' ?></div>
                    <?php else: ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Payment method</strong><?= h(ucwords(str_replace('_', ' ', (string)($booking['deposit_payment_method'] ?? ''))) ?: '—') ?></div>
                    <?php endif; ?>
                    <?php if (!empty($booking['deposit_cash_requested'])): ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Guest choice</strong><span class="badge bg-warning text-dark">Cash selected in app</span></div>
                    <?php endif; ?>
                    <?php if ($depositStatus !== 'pending'): ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Received</strong><?= $booking['deposit_received_date'] ? h($booking['deposit_received_date']) : '—' ?></div>
                    <?php endif; ?>
                    <?php $refunded = (float)($booking['deposit_refunded_amount'] ?? 0); ?>
                    <?php $forfeited = (float)($booking['deposit_forfeited_amount'] ?? 0); ?>
                    <?php $heldRemaining = ars_deposit_held_remaining($booking); ?>
                    <?php if ($refunded > 0): ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Refunded</strong>AED <?= number_format($refunded,2) ?><?= $depFx($refunded) ?> (<?= h($booking['deposit_refunded_date'] ?? '') ?>)</div>
                    <?php endif; ?>
                    <?php if ($forfeited > 0): ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Deductions / forfeited</strong>AED <?= number_format($forfeited,2) ?></div>
                    <?php endif; ?>
                    <?php if (in_array($depositStatus, ['received', 'partially_refunded'], true)): ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Still held</strong>AED <?= number_format($heldRemaining,2) ?><?= $heldRemaining > 0.009 ? $depFx($heldRemaining) : '' ?></div>
                    <?php endif; ?>
                    <?php if (($booking['deposit_journal_id'] ?? null) && count($depositReceipts) <= 1): ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Receive Journal</strong><a class="badge bg-success text-decoration-none" href="<?= h($journalViewBase . (int)$booking['deposit_journal_id'] . $depJournalQs((int)$booking['deposit_journal_id'])) ?>" target="_blank">JV#<?= (int)$booking['deposit_journal_id'] ?></a></div>
                    <?php endif; ?>
                    <?php if ($booking['deposit_settlement_journal_id'] ?? null): ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Settlement Journal</strong><a class="badge bg-warning text-dark text-decoration-none" href="<?= h($journalViewBase . (int)$booking['deposit_settlement_journal_id'] . $depJournalQs((int)$booking['deposit_settlement_journal_id'])) ?>" target="_blank">JV#<?= (int)$booking['deposit_settlement_journal_id'] ?></a></div>
                    <?php elseif ($booking['deposit_refund_journal_id'] ?? null): ?>
                    <div class="col-6 col-sm-4"><strong class="text-muted d-block small">Refund Journal</strong><a class="badge bg-info text-decoration-none" href="<?= h($journalViewBase . (int)$booking['deposit_refund_journal_id'] . $depJournalQs((int)$booking['deposit_refund_journal_id'])) ?>" target="_blank">JV#<?= (int)$booking['deposit_refund_journal_id'] ?></a></div>
                    <?php endif; ?>
                </div>
                <?php if ($depositReceipts && ($depositStatus === 'pending' || count($depositReceipts) > 1 || !empty($depositReceipts[0]['cheque_no']) || trim((string)($depositReceipts[0]['notes'] ?? '')) !== '')): ?>
                <?php $depMethods = ars_deposit_methods(); ?>
                <div class="mt-3">
                    <div class="fw-semibold small mb-1">Payments</div>
                    <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle small mb-0" id="depositPaymentsTable">
                        <thead class="table-light"><tr><th>Date</th><th>Method</th><th>Account</th><th class="text-end">Amount</th><th>Journal</th><th>Notes</th></tr></thead>
                        <tbody>
                        <?php foreach ($depositReceipts as $dr): ?>
                        <?php $drDate = $dr['received_date'] ?? null ?: substr((string)($dr['posted_at'] ?? $dr['created_at'] ?? ''), 0, 10); ?>
                        <tr>
                            <td class="text-nowrap"><?= h($fmtDepDay($drDate)) ?></td>
                            <td><?= h($depMethods[(string)($dr['payment_method'] ?? '')] ?? (($dr['payment_method'] ?? '') !== '' ? ucwords(str_replace('_', ' ', (string)$dr['payment_method'])) : '—')) ?>
                                <?php if (!empty($dr['cheque_no'])): ?><div class="text-muted">#<?= h($dr['cheque_no']) ?><?= !empty($dr['cheque_bank']) ? ' (' . h($dr['cheque_bank']) . ')' : '' ?></div><?php endif; ?></td>
                            <td><?= h((string)($dr['receipt_account_code'] ?? '')) ?></td>
                            <td class="text-end ars-tabular"><?= number_format((float)$dr['amount'], 2) ?></td>
                            <td><?php if (!empty($dr['journal_id'])): ?><a href="<?= h($journalViewBase . (int)$dr['journal_id'] . $depJournalQs((int)$dr['journal_id'])) ?>" target="_blank" class="text-decoration-none"><?= h($dr['journal_number'] ?? ('JV#' . (int)$dr['journal_id'])) ?></a><?php else: ?>—<?php endif; ?></td>
                            <td style="white-space:pre-line"><?= h(trim((string)($dr['notes'] ?? ''))) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr class="fw-semibold"><td colspan="3">Received<?= $depositStatus === 'pending' ? ' so far' : '' ?></td><td class="text-end ars-tabular"><?= number_format(array_sum(array_map(static fn($r) => (float)$r['amount'], $depositReceipts)), 2) ?></td><td colspan="2"><?= $depositStillDue > 0.009 ? 'Still due AED ' . number_format($depositStillDue, 2) : '' ?></td></tr></tfoot>
                    </table>
                    </div>
                </div>
                <?php endif; ?>
                <?php foreach ($depositJournalInfo as $dj): ?>
                <?php
                    $djEntered = substr((string)$dj['created_at'], 0, 10);
                    $djLate = ((int)$dj['id'] === (int)($booking['deposit_journal_id'] ?? 0))
                        && !empty($booking['deposit_received_date'])
                        && (string)$dj['journal_date'] !== substr((string)$booking['deposit_received_date'], 0, 10);
                ?>
                <div class="border rounded p-2 mt-3 small">
                    <div class="d-flex flex-wrap justify-content-between gap-2 mb-1">
                        <a class="fw-semibold text-decoration-none" href="<?= h($journalViewBase . (int)$dj['id'] . '&company_id=' . (int)$dj['company_id']) ?>" target="_blank"><?= h($dj['journal_number']) ?> <i class="bi bi-box-arrow-up-right"></i></a>
                        <span class="text-muted">Ledger date <strong><?= h(date('d M Y', strtotime($dj['journal_date']))) ?></strong> · Entered <?= h(date('d M Y', strtotime($dj['created_at']))) ?><?= $dj['created_by_name'] ? ' by ' . h($dj['created_by_name']) : '' ?></span>
                    </div>
                    <?php if ($djLate): ?>
                    <div class="text-warning-emphasis mb-1"><i class="bi bi-exclamation-triangle me-1"></i>Received <?= h(date('d M', strtotime($booking['deposit_received_date']))) ?>, entered <?= h(date('d M', strtotime($djEntered))) ?> — look for it in the ledger on <?= h(date('d M', strtotime($dj['journal_date']))) ?>.</div>
                    <?php endif; ?>
                    <?php foreach ($dj['lines'] as $l): ?>
                    <div class="d-flex justify-content-between">
                        <a class="text-decoration-none" href="<?= h($generalLedgerBase . (int)$l['account_id'] . '&company_id=' . (int)$dj['company_id']) ?>" target="_blank"><?= h($l['account_code'] . ' ' . $l['account_name']) ?></a>
                        <span><?= (float)$l['debit_amount'] > 0 ? 'Dr AED ' . number_format((float)$l['debit_amount'], 2) : 'Cr AED ' . number_format((float)$l['credit_amount'], 2) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
                <?php if (!in_array($booking['status'], ['cancelled','expired'])): ?>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <?php if ($depositStatus === 'pending'): ?>
                    <button class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#depositReceiveModal"><i class="bi bi-check-circle me-1"></i>Record Deposit Received<?= $depositPartReceived ? ' (AED ' . number_format($depositStillDue, 2) . ' due)' : '' ?></button>
                    <?php endif; ?>
                    <?php if (in_array($depositStatus, ['received','partially_refunded'], true)): ?>
                    <button class="btn btn-outline-warning btn-sm" data-bs-toggle="modal" data-bs-target="#depositRefundModal"><i class="bi bi-arrow-counterclockwise me-1"></i>Settle deposit</button>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        </div>
        </section>

        <section id="ars-ws-panel-extend" data-ars-ws-panel="extend" class="ars-ws-panel">
        <div id="ws-extend">
        <!-- Extend stay — same create_extension_invoice action as the Amendment modal's
             Extension tab, given its own tab so the whole flow is on one screen. -->
        <div class="ars-card mb-4" id="extend-stay">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-calendar-range me-2"></i>Extend stay details</span>
                <?= ars_ui_status_badge('booking', $booking['status']) ?>
            </div>
            <div class="card-body">
                <div id="extendPanelAlert" class="d-none"></div>
                <div class="row g-3 mb-3">
                    <div class="col-6 col-sm-3"><strong class="text-muted d-block small">Check-in</strong><?= h((string)$booking['check_in']) ?></div>
                    <div class="col-6 col-sm-3"><strong class="text-muted d-block small">Current check-out</strong><?= h((string)$booking['check_out']) ?></div>
                    <div class="col-6 col-sm-3"><strong class="text-muted d-block small">Nights booked</strong><?= (int)$booking['nights'] ?></div>
                </div>
                <?php if (in_array($booking['status'], ['cancelled', 'expired'], true)): ?>
                <div class="alert alert-secondary mb-0"><i class="bi bi-info-circle me-1"></i>This booking is <?= h($booking['status']) ?>. Extensions are not available.</div>
                <?php else: ?>
                <hr class="my-3">
                <?php
                // Default the next period to start where the last logged one ended,
                // falling back to the booking's own check-out.
                $extLastTo = '';
                foreach ($extensionRows as $extSeed) {
                    $extLastTo = (string)$extSeed['extended_to'];
                }
                $extDefaultFrom = $extLastTo !== '' ? $extLastTo : (string)$booking['check_out'];
                ?>
                <div class="alert alert-info py-2 px-3 mb-3 d-none align-items-center justify-content-between gap-2" id="extendEditBanner">
                    <span><i class="bi bi-pencil-square me-1"></i><span id="extendEditLabel">Editing a period</span></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="extendEditCancel">Cancel</button>
                </div>
                <div class="row g-3 align-items-end"
                     data-ars-ext-vat-rate="<?= h((string)$extVatRate) ?>"
                     data-ars-ext-vat-mode="<?= h($extVatMode) ?>" id="extendForm">
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-semibold" for="extendFrom">Extended from *</label>
                        <input type="date" id="extendFrom" class="form-control"
                               value="<?= h($extDefaultFrom) ?>">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label fw-semibold" for="extendTo">Extended to *</label>
                        <input type="date" id="extendTo" class="form-control"
                               value="<?= h(date('Y-m-d', strtotime($extDefaultFrom . ' +1 day'))) ?>">
                    </div>
                    <div class="col-4 col-md-1">
                        <label class="form-label fw-semibold">Nights</label>
                        <div class="form-control-plaintext fw-semibold ars-tabular" id="extendNightsAdded">—</div>
                    </div>
                    <div class="col-8 col-md-2">
                        <label class="form-label fw-semibold" for="extendRate">Price / night</label>
                        <input type="number" id="extendRate" class="form-control ars-tabular" min="0" step="0.01"
                               value="<?= $extDefaultRate > 0 ? h(number_format($extDefaultRate, 2, '.', '')) : '' ?>"
                               placeholder="0.00">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label fw-semibold" for="extendAmountTotal">Total</label>
                        <input type="number" id="extendAmountTotal" class="form-control ars-tabular fw-semibold" min="0" step="0.01"
                               placeholder="0.00">
                    </div>
                    <div class="col-6 col-md-1">
                        <button type="button" class="btn btn-ars btn-sm w-100" id="extendSubmitBtn">
                            <i class="bi bi-plus-lg me-1"></i>Add
                        </button>
                    </div>
                </div>
                <div class="small text-muted mt-2" id="extendAmountHint">
                    Type a price per night, or type the agreed Total for the whole period. Adding it records the price —
                    nothing is billed until you press <strong>Bill</strong> on the row below.
                </div>
                <div class="mt-3">
                    <label class="form-label fw-semibold" for="extendNote">Note</label>
                    <input type="text" id="extendNote" class="form-control" placeholder="Optional — why the stay was extended">
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Extension history — its own record, written by the form above.
             Nothing here is derived from payments or from the AR documents. -->
        <div class="ars-card mb-4" id="extension-history">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-clock-history me-2"></i>Duration of stay</span>
                <span class="badge bg-secondary"><?= count($extensionDisplayRows) ?></span>
            </div>
            <div class="table-responsive">
                <table class="table ars-table ars-mobile-cards mb-0 align-middle">
                    <thead><tr>
                        <th>Extended from</th>
                        <th>Extended to</th>
                        <th class="text-end">Nights</th>
                        <th class="text-end">Price / night</th>
                        <th class="text-end">Amount</th>
                        <th>Note</th>
                        <th></th>
                    </tr></thead>
                    <tbody>
                    <?php if (empty($extensionDisplayRows)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-3">No extensions recorded yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($extensionDisplayRows as $ex): ?>
                        <?php
                        $exBilled = !empty($ex['document_id']);
                        // Money already received on its invoice: editing then posts the difference instead.
                        $exReceived = false;
                        foreach ($extensionDocs as $exDoc) {
                            if ($exBilled && (int)$exDoc['id'] === (int)$ex['document_id']) {
                                $exReceived = (float)$exDoc['balance_due'] < (float)$exDoc['total_amount'] - 0.009;
                            }
                        }
                        ?>
                        <tr>
                            <td data-label="Extended from" class="text-nowrap"><?= h(date('d M Y', strtotime((string)$ex['extended_from']))) ?></td>
                            <td data-label="Extended to" class="text-nowrap fw-semibold"><?= h(date('d M Y', strtotime((string)$ex['extended_to']))) ?></td>
                            <td data-label="Nights" class="text-end ars-tabular"><?= (int)$ex['nights'] ?></td>
                            <td data-label="Price / night" class="text-end ars-tabular">
                                <?= ($ex['rate_per_night'] ?? null) !== null && (float)$ex['rate_per_night'] > 0
                                    ? number_format((float)$ex['rate_per_night'], 2) : '—' ?>
                            </td>
                            <td data-label="Amount" class="text-end ars-tabular fw-semibold">
                                <?php if (($ex['amount'] ?? null) !== null && (float)$ex['amount'] > 0): ?>
                                    <?= number_format((float)$ex['amount'], 2) ?>
                                    <?php if ($ex['id'] === null): ?>
                                    <?php elseif ($exBilled): ?>
                                        <span class="badge bg-success-subtle text-success-emphasis ms-1">Billed</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis ms-1">Not billed</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td data-label="Note" class="small text-muted"><?= $ex['note'] !== null && $ex['note'] !== '' ? h((string)$ex['note']) : '—' ?></td>
                            <td class="text-end text-nowrap">
                                <?php if ($ex['id'] !== null && !$exBilled && ($ex['amount'] ?? null) !== null && (float)$ex['amount'] > 0): ?>
                                <button type="button" class="btn btn-sm btn-ars-outline me-1" data-ars-ext-bill="<?= (int)$ex['id'] ?>"
                                        data-ars-ext-amount="<?= h(number_format((float)$ex['amount'], 2, '.', '')) ?>"
                                        title="Raise the extension invoice for this period">
                                    <i class="bi bi-receipt me-1"></i>Bill
                                </button>
                                <?php endif; ?>
                                <?php if ($ex['id'] === null && !$isCancelled): ?>
                                <?php if ($booking['status'] === 'pending' && !$finLocked): ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#editStayDatesModal"
                                        title="Edit stay dates" aria-label="Edit stay dates"><i class="bi bi-pencil"></i></button>
                                <?php else: ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary me-1" data-ars-ext-edit="original"
                                        data-from="<?= h((string)$ex['extended_from']) ?>"
                                        data-to="<?= h((string)$ex['extended_to']) ?>"
                                        data-rate="<?= ($ex['rate_per_night'] ?? null) !== null ? h(number_format((float)$ex['rate_per_night'], 2, '.', '')) : '' ?>"
                                        data-amount="<?= ($ex['amount'] ?? null) !== null ? h(number_format((float)$ex['amount'], 2, '.', '')) : '' ?>"
                                        data-price-locked="<?= $originalStayInvoiced ? '0' : '1' ?>"
                                        data-paid="<?= $originalStayInvoiced && (float)$originalStayInvoiced['document']['balance_due'] < 0.01 ? '1' : '0' ?>"
                                        title="Edit the original stay" aria-label="Edit the original stay"><i class="bi bi-pencil"></i></button>
                                <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($ex['id'] !== null): ?>
                                <?php if (!$isCancelled): ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary me-1" data-ars-ext-edit="<?= (int)$ex['id'] ?>"
                                        data-from="<?= h((string)$ex['extended_from']) ?>"
                                        data-to="<?= h((string)$ex['extended_to']) ?>"
                                        data-rate="<?= ($ex['rate_per_night'] ?? null) !== null ? h(number_format((float)$ex['rate_per_night'], 2, '.', '')) : '' ?>"
                                        data-amount="<?= ($ex['amount'] ?? null) !== null ? h(number_format((float)$ex['amount'], 2, '.', '')) : '' ?>"
                                        data-note="<?= h((string)($ex['note'] ?? '')) ?>"
                                        data-billed="<?= $exBilled ? '1' : '0' ?>"
                                        data-received="<?= $exReceived ? '1' : '0' ?>"
                                        title="Edit this period" aria-label="Edit this period"><i class="bi bi-pencil"></i></button>
                                <?php endif; ?>
                                <?php if (!$exBilled): ?>
                                <button type="button" class="btn btn-sm btn-outline-danger" data-ars-ext-delete="<?= (int)$ex['id'] ?>"
                                        data-billed="0"
                                        title="Remove this entry" aria-label="Remove this entry"><i class="bi bi-trash"></i></button>
                                <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php if ($stayListNights > 0 || $stayListAmount > 0.009): ?>
                    <tfoot>
                        <tr class="fw-semibold">
                            <td colspan="2" data-label="Total">Total</td>
                            <td class="text-end ars-tabular"><?= (int)$stayListNights ?></td>
                            <td></td>
                            <td class="text-end ars-tabular">AED <?= number_format($stayListAmount, 2) ?></td>
                            <td colspan="2" class="small text-muted fw-normal">
                                <?php if ($extensionUnbilledAmount > 0.009): ?>
                                    AED <?= number_format($extensionUnbilledAmount, 2) ?> not billed yet
                                    (<?= (int)$extensionUnbilledCount ?> <?= $extensionUnbilledCount === 1 ? 'period' : 'periods' ?>)
                                <?php elseif ($extensionTotalAmount > 0.009): ?>
                                    All extensions billed
                                <?php endif; ?>
                            </td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div>
            <?php if (!empty($extensionDisplayRows)): ?>
            <div class="card-body pt-3 pb-3">
                <p class="small text-muted mb-0">
                    <i class="bi bi-info-circle me-1"></i>A record of the periods this stay was extended by,
                    each priced at its own rate. <strong>Bill</strong> raises the extension invoice for that period —
                    it then joins the open balance and takes payment like any other invoice.
                    Editing a billed period reverses its invoice and bills the corrected figures again;
                    once a payment is recorded against it, delete that payment first.
                    Editing the original stay's price raises a rate adjustment (or a credit note for a
                    lower figure) and leaves its invoice in place.
                </p>
            </div>
            <?php endif; ?>
        </div>

        <!-- Early check-out: the guest leaves before the planned check-out. It uses the same Check Out step as the
             header button (so the same rules apply); the planned dates and the invoices are left as they are. -->
        <?php
        $exitEarlyDone = ars_booking_is_early_checkout($booking);
        $exitEarlyCan = $booking['status'] === 'checked_in' && (string)$booking['check_out'] > date('Y-m-d');
        ?>
        <?php if ($exitEarlyDone || $exitEarlyCan): ?>
        <div class="ars-card mb-4" id="early-checkout-card">
            <div class="card-header"><i class="bi bi-box-arrow-right me-2"></i>Early check-out</div>
            <div class="card-body">
                <?php if ($exitEarlyDone): ?>
                <p class="mb-1"><span class="badge bg-warning text-dark">Early check-out</span>
                    The guest left on <strong><?= h(date('d M Y', strtotime((string)($booking['actual_check_out'] ?: $booking['check_out'])))) ?></strong>,
                    before the planned check-out of <strong><?= h(date('d M Y', strtotime((string)$booking['check_out']))) ?></strong>.</p>
                <p class="small text-muted mb-0">Nights billed after the guest left show under Pricing Summary &rarr; Unused after early check-out, where you cancel them with a credit note or keep them as a charge.</p>
                <?php else: ?>
                <p class="mb-2">The guest is leaving before <strong><?= h(date('d M Y', strtotime((string)$booking['check_out']))) ?></strong>?
                    Record the day they leave. The planned dates and the invoices are not changed.</p>
                <?php $leavingOn = ars_leaving_on_get($conn, $arsCompanyId, (int)$booking['id']); ?>
                <div class="mb-3 pb-3 border-bottom">
                    <label class="form-label small fw-semibold mb-1" for="leavingOnInput">Leaving on (planned)</label>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <input type="date" id="leavingOnInput" class="form-control form-control-sm" style="max-width:11rem;"
                               value="<?= h($leavingOn) ?>" min="<?= h(date('Y-m-d')) ?>" max="<?= h(date('Y-m-d', strtotime((string)$booking['check_out'] . ' -1 day'))) ?>"<?= $canStatus ? '' : ' disabled' ?>>
                        <?php if ($canStatus): ?>
                        <button type="button" class="btn btn-outline-primary btn-sm" id="leavingOnSave">Save date</button>
                        <button type="button" class="btn btn-link btn-sm text-muted" id="leavingOnClear"<?= $leavingOn === '' ? ' style="display:none"' : '' ?>>Clear</button>
                        <?php endif; ?>
                        <span class="small text-muted" id="leavingOnMsg"><?= $leavingOn !== '' ? 'The guest has said they leave on ' . h(date('d M Y', strtotime($leavingOn))) . '.' : 'Not set.' ?></span>
                    </div>
                    <div class="small text-muted mt-1">A reminder only. It shows on this booking and on the calendar. Nothing else changes.</div>
                </div>
                <button type="button" class="btn btn-info btn-sm text-white" data-ars-action="checkout"><i class="bi bi-box-arrow-right me-1"></i>Early check-out</button>
                <p class="small text-muted mt-2 mb-0">The date can be today or an earlier day, never a future day. Do it on the day the guest leaves. Any unpaid nights after that day then need a decision: cancel them with a credit note, or keep them as a charge. A long stay is checked out through the Move-Out steps (key return) first.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($exitEarlyCan && $canStatus): ?>
        <script>
        (function () {
            var inp = document.getElementById('leavingOnInput'), msg = document.getElementById('leavingOnMsg'),
                clr = document.getElementById('leavingOnClear');
            function send(val) {
                var meta = document.querySelector('meta[name="csrf-token"]');
                var fd = new FormData();
                fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
                fd.append('action', 'leaving_on');
                fd.append('booking_id', <?= (int)$booking['id'] ?>);
                fd.append('leaving_on', val);
                msg.textContent = 'Saving...';
                fetch('ajax_booking_status.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        if (!d.success) { msg.textContent = d.error || 'Could not save.'; return; }
                        msg.textContent = d.leaving_on ? 'Saved. The guest leaves on ' + d.label + '.' : 'Cleared.';
                        clr.style.display = d.leaving_on ? '' : 'none';
                        if (!d.leaving_on) { inp.value = ''; }
                    })
                    .catch(function () { msg.textContent = 'Could not save.'; });
            }
            document.getElementById('leavingOnSave').addEventListener('click', function () { send(inp.value); });
            clr.addEventListener('click', function () { send(''); });
        })();
        </script>
        <?php endif; ?>
        </div>
        </section>

        <section id="ars-ws-panel-documents" data-ars-ws-panel="documents" class="ars-ws-panel">
        <div id="documents">
        <!-- Unified Documents — one table, one section per document type -->
        <div class="ars-card mb-4" id="ws-docs">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span><i class="bi bi-folder2-open me-2"></i>Documents
                    <span class="badge bg-secondary ms-1"><?= (int)$unifiedDocsTotal ?></span>
                </span>
                <div class="d-flex gap-1 flex-wrap">
                    <button type="button" class="btn btn-ars-outline btn-sm" data-bs-toggle="modal" data-bs-target="#documentsActionModal" data-ars-docs-mode="send"><i class="bi bi-envelope-check me-1"></i>Send to guest</button>
                    <button type="button" class="btn btn-ars btn-sm" data-bs-toggle="modal" data-bs-target="#attachmentModal" id="udocUploadBtn"><i class="bi bi-upload me-1"></i>Upload</button>
                </div>
            </div>
            <div class="card-body pb-3">
                <?php
                // One tab per document type, in category order. Empty tabs stay
                // clickable so staff can see what is missing and upload into it.
                $udocGroups = [];
                foreach ($docCategories as $catKey => $catMeta) {
                    $udocGroups[$catKey] = [];
                }
                foreach ($unifiedDocsFlat as $item) {
                    $udocGroups[$item['category']][] = $item;
                }
                // Open on the first tab that has something in it.
                $udocActive = 'other';
                foreach ($udocGroups as $catKey => $groupItems) {
                    if ($groupItems) { $udocActive = $catKey; break; }
                }
                ?>
                <ul class="nav nav-tabs ars-udoc-tabs" role="tablist">
                    <?php foreach ($udocGroups as $catKey => $groupItems): ?>
                    <?php $catMeta = $docCategories[$catKey]; ?>
                    <li class="nav-item" role="presentation">
                        <button type="button" class="nav-link<?= $catKey === $udocActive ? ' active' : '' ?>"
                                id="udoc-tab-<?= h($catKey) ?>"
                                data-bs-toggle="tab" data-bs-target="#udoc-pane-<?= h($catKey) ?>"
                                data-ars-udoc-tab="<?= h($catKey) ?>"
                                role="tab" aria-controls="udoc-pane-<?= h($catKey) ?>"
                                aria-selected="<?= $catKey === $udocActive ? 'true' : 'false' ?>">
                            <i class="bi <?= h($catMeta['icon']) ?> me-1"></i><?= h($catMeta['label']) ?>
                            <span class="badge <?= $groupItems ? 'bg-secondary' : 'bg-light text-muted border' ?> ms-1"><?= count($groupItems) ?></span>
                        </button>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <div class="tab-content">
                    <?php foreach ($udocGroups as $catKey => $groupItems): ?>
                    <?php $catMeta = $docCategories[$catKey]; ?>
                    <div class="tab-pane fade<?= $catKey === $udocActive ? ' show active' : '' ?>"
                         id="udoc-pane-<?= h($catKey) ?>" role="tabpanel" aria-labelledby="udoc-tab-<?= h($catKey) ?>">
                        <div class="ars-udoc-hint"><?= h($catMeta['hint']) ?></div>
                        <?php if (empty($groupItems)): ?>
                        <div class="border rounded text-center text-muted py-4 px-2 bg-light">
                            <i class="bi <?= h($catMeta['icon']) ?> fs-4 d-block mb-2"></i>
                            No <?= h($catMeta['label']) ?> documents yet.
                            <div class="mt-2">
                                <button type="button" class="btn btn-ars-outline btn-sm" data-bs-toggle="modal" data-bs-target="#attachmentModal" data-ars-doc-category="<?= h($catKey) ?>"><i class="bi bi-upload me-1"></i>Upload <?= h($catMeta['label']) ?></button>
                            </div>
                        </div>
                        <?php else: ?>
                        <div class="table-responsive border rounded">
                            <table class="table ars-table ars-mobile-cards ars-udoc-table mb-0 align-middle">
                                <thead>
                                    <tr>
                                        <th class="ars-udoc-col-doc">Document</th>
                                        <th class="text-end ars-udoc-actions">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                        <?php foreach ($groupItems as $item): ?>
                            <tr>
                                <td data-label="Document" class="ars-udoc-col-doc">
                                    <div class="fw-semibold"><?= h($item['title']) ?></div>
                                    <div class="ars-udoc-meta">
                                        <span class="badge <?= h($item['badge_class']) ?>"><?= h($item['badge']) ?></span>
                                        <?php if ($item['status'] !== ''): ?>
                                        <span class="badge <?= h($item['status_class']) ?>"<?= $item['unavailable_reason'] !== '' ? ' title="' . h($item['unavailable_reason']) . '"' : '' ?>><?= h(str_replace('_', ' ', $item['status'])) ?></span>
                                        <?php endif; ?>
                                        <?php if ($item['subtitle'] !== ''): ?>
                                        <span class="text-muted"><?= h($item['subtitle']) ?></span>
                                        <?php endif; ?>
                                        <?php if ($item['attachment_id'] !== null): ?>
                                        <span class="text-muted ms-1">Move to</span>
                                        <select class="form-select form-select-sm ars-udoc-refile"
                                                data-ars-attachment-id="<?= (int)$item['attachment_id'] ?>"
                                                aria-label="Move document to another section">
                                            <?php foreach ($docCategories as $optKey => $optMeta): ?>
                                            <option value="<?= h($optKey) ?>" <?= $optKey === $item['category'] ? 'selected' : '' ?>><?= h($optMeta['label']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td data-label="Actions" class="text-end ars-udoc-actions">
                                    <div class="ars-udoc-actions-row">
                                        <?php if ($item['view_url'] !== ''): ?>
                                        <a class="btn btn-sm btn-ars-outline" href="<?= h($item['view_url']) ?>">View</a>
                                        <?php elseif ($item['download_url'] !== '' && $item['available']
                                            && ($item['kind'] !== 'upload' || preg_match('/\.(pdf|jpe?g|png|webp|gif)$/i', (string)$item['title']))): ?>
                                        <?php /* uploads that a browser can show, and generated PDFs, open in a new tab */ ?>
                                        <a class="btn btn-sm btn-ars-outline" href="<?= h($item['download_url']) ?>&amp;inline=1" target="_blank" rel="noopener">View</a>
                                        <?php endif; ?>
                                        <?php if ($item['download_url'] !== '' && $item['available']): ?>
                                        <a class="btn btn-sm btn-ars-outline" href="<?= h($item['download_url']) ?>" target="_blank" rel="noopener"><?= $item['kind'] === 'upload' ? 'Download' : 'PDF' ?></a>
                                        <?php endif; ?>
                                        <?php if ($item['attachment_id'] !== null): ?>
                                        <button type="button" class="btn btn-sm btn-outline-danger"
                                                data-ars-attachment-delete="<?= (int)$item['attachment_id'] ?>"
                                                data-ars-attachment-name="<?= h($item['title']) ?>">Delete</button>
                                        <?php endif; ?>
                                        <?php if ($item['can_send']): ?>
                                        <button type="button" class="btn btn-sm btn-ars-outline"
                                                data-ars-doc-send="<?= h($item['doc_type']) ?>"
                                                data-ars-doc-payment="<?= h((string)($item['payment_id'] ?? '')) ?>">Email</button>
                                        <?php endif; ?>
                                        <?php if ($item['kind'] === 'deposit'): ?>
                                        <button type="button" class="btn btn-sm btn-ars-outline" onclick="openWorkspaceTab('deposit', 'security-deposit')">Open</button>
                                        <?php endif; ?>
                                        <?php // show a dash only when no button above actually rendered ?>
                                        <?php if ($item['view_url'] === '' && !($item['download_url'] !== '' && $item['available']) && !$item['can_send'] && $item['kind'] !== 'deposit'): ?>
                                        <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Accounting Trail (journals) — audit detail, collapsed so the tab stays readable -->
        <div class="ars-card mb-4" id="ws-accounting-trail">
            <div class="card-header">
                <button type="button"
                        class="btn btn-link p-0 w-100 text-start fw-semibold d-flex justify-content-between align-items-center"
                        style="color:inherit"
                        data-bs-toggle="collapse" data-bs-target="#accountingTrailBody"
                        aria-expanded="false" aria-controls="accountingTrailBody">
                    <span><i class="bi bi-journal-check me-2"></i>Accounting trail (audit)
                        <span class="badge bg-secondary ms-1"><?= count($journals) ?></span>
                    </span>
                    <i class="bi bi-chevron-down small" aria-hidden="true"></i>
                </button>
            </div>
            <div class="collapse" id="accountingTrailBody">
            <?php if (empty($journals)): ?>
            <div class="card-body text-center text-muted py-4"><i class="bi bi-journal-x fs-3 d-block mb-2"></i>No journal entries yet.<br><small>Journals are created when bookings are confirmed, payments recorded, or deposits processed.</small></div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table ars-table ars-mobile-cards mb-0">
                    <thead><tr><th>#</th><th>Type</th><th>Journal #</th><th>Date</th><th>Status</th><th>Total</th></tr></thead>
                    <tbody>
                    <?php foreach ($journals as $idx => $j): ?>
                        <?php $jlId = 'jl' . (int)$j['id']; ?>
                        <tr>
                            <td data-label="#">
                              <button type="button"
                                      class="btn btn-link btn-sm p-0 text-decoration-none ars-journal-lines-toggle"
                                      data-bs-toggle="collapse"
                                      data-bs-target="#<?= h($jlId) ?>"
                                      aria-expanded="false"
                                      aria-controls="<?= h($jlId) ?>"
                                      title="Show journal lines">
                                <?= $idx + 1 ?> <i class="bi bi-chevron-down small" aria-hidden="true"></i>
                              </button>
                            </td>
                            <td data-label="Type"><span class="badge bg-<?= $j['reference_type'] === 'ars_booking' || $j['reference_type'] === 'ars_financial_document' ? 'primary' : ($j['journal_type'] === 'reversal' ? 'danger' : ($j['reference_type'] === 'ars_deposit' ? 'info' : ($j['reference_type'] === 'ars_deposit_refund' || $j['reference_type'] === 'ars_deposit_settlement' ? 'warning' : 'success'))) ?>"><?= h($j['type_label']) ?></span></td>
                            <td data-label="Journal #" class="fw-semibold">
                              <a class="ars-journal-link text-decoration-none" href="<?= h($journalViewBase . (int)$j['id'] . $journalCompanyQs) ?>" target="_blank" rel="noopener noreferrer"><?= h($j['journal_number']) ?></a>
                            </td>
                            <td data-label="Date"><?= h($j['date']) ?></td>
                            <td data-label="Status">
                                <?php if ($j['is_reversed']): ?><span class="badge bg-danger">Reversed</span>
                                <?php elseif ($j['is_posted']): ?><span class="badge bg-success">Posted</span>
                                <?php else: ?><span class="badge bg-warning text-dark">Draft</span><?php endif; ?>
                            </td>
                            <td data-label="Total" class="fw-semibold">AED <?= number_format($j['total_debit'],2) ?></td>
                        </tr>
                        <tr class="ars-journal-lines-row">
                            <td colspan="6" class="p-0 border-0">
                                <div class="collapse" id="<?= h($jlId) ?>">
                                    <table class="table table-sm mb-0 ars-journal-lines-table">
                                        <thead><tr class="small"><th>Account Code</th><th>Account Name</th><th class="text-end">Debit</th><th class="text-end">Credit</th></tr></thead>
                                        <tbody>
                                        <?php foreach ($j['lines'] as $line): ?>
                                        <tr class="small">
                                            <td><code><?= h($line['account_code'] ?? '') ?></code></td>
                                            <td><?= h($line['account_name'] ?? '') ?></td>
                                            <td class="text-end"><?= (float)($line['debit_amount'] ?? 0) > 0 ? 'AED ' . number_format((float)$line['debit_amount'],2) : '' ?></td>
                                            <td class="text-end"><?= (float)($line['credit_amount'] ?? 0) > 0 ? 'AED ' . number_format((float)$line['credit_amount'],2) : '' ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            </div>
        </div>
        </div>
        </section>
    </div>

    <?php
    // "How is this calculated?" popup: today's balance and due now in plain steps, and what an early check-out would change.
    // (the same figure the summary box below calls $paidOnStay; worked out here because that box comes later in the file)
    $calcReceived = $tableHasManualTotal ? $tableReceived : round((float)$booking['paid_amount'] - $creditCarried, 2);
    $calcInst = [];
    if ($planSchedule) {
        foreach ($planSchedule['instalments'] as $ci) {
            $calcInst[] = ['due' => date('d M Y', strtotime((string)$ci['due_date'])), 'amount' => (float)$ci['amount'],
                'unpaid' => (float)$ci['unpaid'], 'state' => (string)$ci['state']];
        }
    }
    $calcDay = '';
    if (!empty($booking['is_early_checkout']) && !empty($booking['actual_check_out'])) {
        $calcDay = substr((string)$booking['actual_check_out'], 0, 10);
    } elseif (!empty($leavingDate)) {
        $calcDay = (string)$leavingDate;
    }
    ?>
    <div class="modal fade" id="howCalcModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-calculator me-2"></i>How the balance is worked out</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body small">
                    <div class="fw-semibold mb-1">1. Where the booking stands today</div>
                    <table class="table table-sm mb-3">
                        <tr><td>Total amount (all invoices, less credit notes)</td><td class="text-end ars-tabular">AED <?= number_format($stayTotal, 2) ?></td></tr>
                        <tr><td>Received</td><td class="text-end ars-tabular text-success">&minus; AED <?= number_format($calcReceived, 2) ?></td></tr>
                        <tr class="fw-semibold"><td>Balance (whole stay)</td><td class="text-end ars-tabular">AED <?= number_format($balanceDue, 2) ?></td></tr>
                    </table>

                    <div class="fw-semibold mb-1">2. What is due now</div>
                    <?php if ($calcInst): ?>
                    <p class="mb-1">This booking pays month by month. A month counts as due once its date has come. Months not yet due wait.</p>
                    <table class="table table-sm mb-1">
                        <thead><tr><th>Due date</th><th class="text-end">Amount</th><th class="text-end">Unpaid</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php $calcStateLabel = ['paid' => 'Paid', 'overdue' => 'Due now', 'due' => 'Due now', 'upcoming' => 'Not yet due', 'after_checkout' => 'After check-out']; ?>
                        <?php foreach ($calcInst as $ci): ?>
                        <tr<?= in_array($ci['state'], ['overdue', 'due'], true) ? ' class="table-warning"' : '' ?>>
                            <td><?= h($ci['due']) ?></td>
                            <td class="text-end ars-tabular"><?= number_format($ci['amount'], 2) ?></td>
                            <td class="text-end ars-tabular"><?= number_format($ci['unpaid'], 2) ?></td>
                            <td><?= h($calcStateLabel[$ci['state']] ?? ucfirst($ci['state'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="mb-3"><strong>Due now = AED <?= number_format($dueNow, 2) ?></strong> (the unpaid part of the months marked "Due now").</p>
                    <?php else: ?>
                    <p class="mb-3">There is no monthly plan, so the whole balance is due now: <strong>AED <?= number_format($dueNow, 2) ?></strong>.</p>
                    <?php endif; ?>

                    <?php if ($canStatus): ?>
                    <div class="fw-semibold mb-1">3. If the guest leaves early</div>
                    <p class="mb-2">Pick the day the guest leaves to see what happens. Nothing is saved.</p>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <input type="date" id="calcDay" class="form-control form-control-sm" style="max-width:11rem;" value="<?= h($calcDay) ?>"
                               min="<?= h(date('Y-m-d', strtotime((string)$booking['check_in'] . ' +1 day'))) ?>" max="<?= h(date('Y-m-d', strtotime((string)$booking['check_out'] . ' -1 day'))) ?>">
                        <button type="button" class="btn btn-outline-primary btn-sm" id="calcGo">Show</button>
                    </div>
                    <div id="calcOut" class="small"></div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button></div>
            </div>
        </div>
    </div>
    <?php if ($canStatus): ?>
    <script>
    (function () {
        var inst = <?= json_encode($calcInst) ?>, balance = <?= json_encode(round((float)$balanceDue, 2)) ?>, dueNowToday = <?= json_encode(round((float)$dueNow, 2)) ?>;
        var checkOut = <?= json_encode((string)$booking['check_out']) ?>;
        var go = document.getElementById('calcGo'), dayEl = document.getElementById('calcDay'), out = document.getElementById('calcOut');
        if (!go) { return; }
        function money(v) { return 'AED ' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
        function esc(t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }
        function show() {
            if (!dayEl.value) { out.textContent = 'Pick a day first.'; return; }
            var meta = document.querySelector('meta[name="csrf-token"]');
            var fd = new FormData();
            fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
            fd.append('action', 'early_calc');
            fd.append('booking_id', <?= (int)$booking['id'] ?>);
            fd.append('date', dayEl.value);
            out.textContent = 'Calculating...';
            fetch('ajax_booking_status.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (!d.success) { out.textContent = d.error || 'Could not calculate.'; return; }
                    var h = '<p class="mb-1">The guest stays <strong>' + d.nights_stayed + ' nights</strong> and <strong>' + d.nights_unused + ' nights</strong> (to ' + esc(checkOut) + ') are not used.</p>';
                    if (d.decision) {
                        h += '<p class="mb-0">The office has already decided on these nights: ' + (d.decision === 'keep' ? 'kept as a charge' : 'cancelled with a credit note') + ' (' + money(d.decided_amount) + ').</p>';
                        out.innerHTML = h; return;
                    }
                    if (d.amount < 0.01) {
                        h += '<p class="mb-0">Nothing unpaid is left for those nights, so there is nothing to cancel. Money already paid is not refunded.</p>';
                        out.innerHTML = h; return;
                    }
                    h += '<table class="table table-sm mb-2"><thead><tr><th>Invoice</th><th class="text-end">Nights not used</th><th class="text-end">Unpaid for them</th></tr></thead><tbody>';
                    d.parts.forEach(function (p) { h += '<tr><td>' + esc(p.number) + '</td><td class="text-end">' + p.unused_nights + '</td><td class="text-end ars-tabular">' + money(p.amount) + '</td></tr>'; });
                    h += '</tbody></table>';
                    // The last unpaid months, whole months only, move to "after check-out" (same rule as the page).
                    var left = d.amount, cancelled = [], dueNow = 0;
                    for (var i = inst.length - 1; i >= 0 && left > 0.009; i--) {
                        if (inst[i].state === 'paid' || inst[i].unpaid < 0.01) { continue; }
                        if (inst[i].unpaid > left + 0.009) { break; }
                        cancelled.push(i); left = Math.round((left - inst[i].unpaid) * 100) / 100;
                    }
                    inst.forEach(function (x, i) { if (cancelled.indexOf(i) < 0 && (x.state === 'overdue' || x.state === 'due')) { dueNow += x.unpaid; } });
                    h += '<table class="table table-sm mb-2">';
                    h += '<tr><td>Balance today</td><td class="text-end ars-tabular">' + money(balance) + '</td></tr>';
                    h += '<tr><td>Unpaid for the unused nights (cancelled with a credit note)</td><td class="text-end ars-tabular">&minus; ' + money(d.amount) + '</td></tr>';
                    h += '<tr class="fw-semibold"><td>Balance after</td><td class="text-end ars-tabular">' + money(Math.max(0, balance - d.amount)) + '</td></tr></table>';
                    if (inst.length) {
                        h += '<p class="mb-1">Due now after check-out: <strong>' + money(inst.length ? dueNow : Math.max(0, balance - d.amount)) + '</strong> (today ' + money(dueNowToday) + ').';
                        if (cancelled.length) { h += ' Months removed from the plan: ' + cancelled.map(function (i) { return esc(inst[i].due); }).reverse().join(', ') + '.'; }
                        h += '</p>';
                    }
                    h += '<p class="text-muted mb-0">Money already paid is not refunded. The unpaid part is cancelled only when the office picks "Cancel" at check-out. If it picks "Keep", the guest still owes it.</p>';
                    out.innerHTML = h;
                })
                .catch(function () { out.textContent = 'Could not calculate.'; });
        }
        go.addEventListener('click', show);
        var modal = document.getElementById('howCalcModal');
        modal.addEventListener('shown.bs.modal', function () { if (dayEl.value && !out.innerHTML) { show(); } });
    })();
    </script>
    <?php endif; ?>

    <!-- Right: Quick Actions + Pricing Summary -->
    <div class="col-lg-4">
        <div class="ars-ws-rail">
        <div class="ars-card mb-4" id="quick-actions">
            <div class="card-header"><i class="bi bi-lightning-charge me-2"></i>Quick Actions</div>
            <div class="card-body">
                <div class="d-grid gap-2 ars-quick-actions">
                    <?php if (!in_array($booking['status'], ['cancelled','expired'], true) && $dueNow > 0.009): ?>
                    <button type="button" class="btn btn-ars btn-sm w-100 text-start" data-bs-toggle="modal" data-bs-target="#addPaymentModal"><i class="bi bi-cash-coin me-2"></i>Collect payment (AED <?= number_format($dueNow, 2) ?>)</button>
                    <?php elseif (!in_array($booking['status'], ['cancelled','expired'], true) && $balanceDue > 0.009 && $planSchedule): ?>
                    <button type="button" class="btn btn-ars-outline btn-sm w-100 text-start" data-bs-toggle="modal" data-bs-target="#addPaymentModal"><i class="bi bi-cash-coin me-2"></i>Record payment<?= $planSchedule['next_due_date'] ? ' (next due ' . h(date('d M', strtotime($planSchedule['next_due_date']))) . ')' : '' ?></button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-ars-outline btn-sm w-100 text-start" data-bs-toggle="modal" data-bs-target="#amendmentModal" data-ars-amend-tab="service"><i class="bi bi-plus-circle me-2"></i>Additional Service</button>
                    <button type="button" class="btn btn-ars-outline btn-sm w-100 text-start" data-bs-toggle="modal" data-bs-target="#amendmentModal" data-ars-amend-tab="damage"><i class="bi bi-exclamation-diamond me-2"></i>Damage Charge</button>
                    <div class="row g-2 mt-1">
                    <div class="col-6"><button type="button" class="btn btn-ars-outline btn-sm w-100" onclick="openWorkspaceTab('deposit', 'security-deposit')"><i class="bi bi-shield-lock me-1"></i>Deposit</button></div>
                    <div class="col-6"><a class="btn btn-ars-outline btn-sm w-100" href="housekeeping.php?booking_id=<?= (int)$bookingId ?>&amp;unit_id=<?= (int)$booking['unit_id'] ?>"><i class="bi bi-broom me-1"></i>HK</a></div>
                    <div class="col-6"><a class="btn btn-ars-outline btn-sm w-100" href="maintenance.php" onclick="sessionStorage.setItem('prefillMaintUnit','<?= (int)$booking['unit_id'] ?>'); sessionStorage.setItem('prefillMaintBooking','<?= (int)$bookingId ?>')"><i class="bi bi-wrench me-1"></i>Maint</a></div>
                    <div class="col-6"><button type="button" class="btn btn-ars-outline btn-sm w-100" data-bs-toggle="modal" data-bs-target="#internalNoteModal"><i class="bi bi-sticky me-1"></i>Note</button></div>
                    <div class="col-6"><button type="button" class="btn btn-ars-outline btn-sm w-100" data-bs-toggle="modal" data-bs-target="#documentsActionModal" data-ars-docs-mode="print"><i class="bi bi-printer me-1"></i>Print / PDF</button></div>
                    <div class="col-6"><button type="button" class="btn btn-ars-outline btn-sm w-100" data-bs-toggle="modal" data-bs-target="#documentsActionModal" data-ars-docs-mode="send"><i class="bi bi-envelope-check me-1"></i>Send docs</button></div>
                    <div class="col-12"><button type="button" class="btn btn-ars-outline btn-sm w-100" data-bs-toggle="modal" data-bs-target="#amendmentModal" data-ars-amend-tab="adjustment"><i class="bi bi-sliders me-1"></i>Rate adjustment</button></div>
                    <div class="col-12"><button type="button" class="btn btn-ars-outline btn-sm w-100" data-bs-toggle="modal" data-bs-target="#amendmentModal" data-ars-amend-tab="credit"><i class="bi bi-arrow-counterclockwise me-1"></i>Credit note / stay refund</button></div>
                    </div>
                </div>
                <?php if ($finLocked): ?>
                <p class="small text-muted mt-3 mb-0"><i class="bi bi-info-circle me-1"></i>Financial lock is on. Extra charges, extensions, and credit notes create <strong>new</strong> financial documents (they do not rewrite the original invoice).</p>
                <?php endif; ?>
            </div>
        </div>

        <style>
        .ars-renew-tag { border: 1px solid #cbd5e1; border-radius: 999px; padding: 2px 10px; font-size: 12px; font-weight: 700; background: #f1f5f9; color: #475569; cursor: pointer; }
        .ars-renew-tag--renewing { background: #d1fae5; color: #065f46; border-color: #6ee7b7; }
        .ars-renew-tag--vacant { background: #fee2e2; color: #991b1b; border-color: #fca5a5; }
        span.ars-renew-tag { cursor: default; }
        .ars-money-group { margin-top: 2px; }
        .ars-money-line { display: flex; align-items: baseline; gap: 6px; padding: 1px 0 1px 2px; line-height: 1.35; }
        .ars-money-ico { width: 10px; font-size: 8px; text-align: center; flex: 0 0 10px; }
        .ars-money-date { flex: 0 0 44px; color: #6b7280; }
        .ars-money-text { min-width: 0; flex: 1 1 auto; overflow-wrap: anywhere; word-break: break-word; white-space: normal; }
        .ars-money-line .ars-tabular { flex: 0 0 auto; white-space: nowrap; padding-left: 6px; }
        .ars-money-note { margin-left: 2px; }
        .ars-money-last { margin: 2px 0 0 2px; }
        .ars-money-more { display: inline-block; margin: 2px 0 0 2px; }
        </style>
        <script>
        (function () {
            var sel = document.getElementById('renewChoiceSel');
            if (!sel) { return; }
            sel.addEventListener('change', function () {
                var meta = document.querySelector('meta[name="csrf-token"]');
                var fd = new FormData();
                fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
                fd.append('action', 'choice');
                fd.append('booking_id', <?= (int)$booking['id'] ?>);
                fd.append('choice', sel.value);
                var v = sel.value;
                fetch('ajax_booking_status.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        if (d.success) { sel.className = 'ars-renew-tag ars-renew-tag--' + (v || 'none'); }
                        else { alert(d.error || 'Could not save.'); }
                    })
                    .catch(function () { alert('Could not save.'); });
            });
        })();
        document.addEventListener('click', function (e) {
            var a = e.target.closest ? e.target.closest('.ars-money-more') : null;
            if (!a) { return; }
            e.preventDefault();
            a.parentNode.querySelectorAll('[data-money-extra]').forEach(function (el) { el.classList.remove('d-none'); });
            a.remove();
        });
        </script>
        <div class="ars-card ars-sticky-card ars-ws-pricing">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-calculator me-2"></i>Pricing Summary</span>
                <a href="#" class="small fw-normal" data-bs-toggle="modal" data-bs-target="#howCalcModal"><i class="bi bi-info-circle me-1"></i>How is this calculated?</a>
            </div>
            <div class="card-body">
                <?php
                $rulesApplied = [];
                if (!empty($booking['pricing_rules_applied'])) {
                    $decoded = json_decode($booking['pricing_rules_applied'], true);
                    if (is_array($decoded)) $rulesApplied = $decoded;
                }
                if (!empty($rulesApplied)):
                ?>
                <div class="alert alert-info py-1 px-2 mb-2 small"><i class="bi bi-tags me-1"></i><?= h(implode(', ', $rulesApplied)) ?></div>
                <?php endif; ?>
                <?php
                // The invoiced total is built from the AR documents themselves,
                // never from ars_bookings, so the parts always add up to it.
                $paidAmount = (float)$booking['paid_amount'];
                // Less the part of a payment a later credit note left unspent
                // ($creditCarried, worked out with the balance above).
                $paidOnStay = $tableHasManualTotal ? $paidAmount : round($paidAmount - $creditCarried, 2);
                $allocatedAmount = round($stayTotal - $balanceDue, 2);
                $unappliedAmount = round($paidOnStay - $allocatedAmount, 2);
                ?>
                <?php
                // Detail lines under the totals: what was invoiced and received, and when.
                $moneyStory = ars_money_story($financialDocs, $payments, (float)$balanceDue);
                $moneyDocLines = [];
                foreach ($moneyStory['docs'] as $md) {
                    $moneyDocLines[] = ['kind' => $md['credit'] ? 'credit' : 'invoice', 'date' => $md['date'],
                        'text' => ($md['credit'] ? 'Credit note' : 'Invoiced') . ' · ' . ($md['credit'] ? '' : $md['label']) . ($md['number'] !== '' && $md['credit'] ? $md['number'] : ''),
                        'amount' => $md['amount'], 'href' => $md['id'] > 0 ? 'financial_document_view.php?id=' . $md['id'] : null];
                }
                $moneyPayLines = [];
                foreach ($moneyStory['pays'] as $mp) {
                    $moneyPayLines[] = ['kind' => $mp['refund'] ? 'refund' : 'paid', 'date' => $mp['date'],
                        'text' => $mp['method'] . ($mp['ref'] !== '' ? ' · ref ' . $mp['ref'] : ''), 'amount' => $mp['amount']];
                }
                ?>
                <div class="d-flex justify-content-between align-items-baseline fw-bold<?= $moneyDocLines ? ' mb-1' : ' mb-3' ?>">
                    <span><?= $tableHasManualTotal || $hasFinancialDocs ? 'Total amount' : 'Stay total' ?></span>
                    <span class="ars-ws-price-total">AED <?= number_format($stayTotal,2) ?></span>
                </div>
                <?php
                $moneyPlanDetails = $planSchedule ? ars_money_plan_details($planSchedule['instalments'], $moneyStory) : [];
                if ($planSchedule) {
                    $moneyDocLines = array_values(array_filter($moneyDocLines, static function ($l) { return $l['kind'] === 'credit'; }));
                }
                ?>
                <?php if ($moneyDocLines): ?><div class="mb-3"><?= ars_money_group_html($moneyDocLines) ?></div><?php endif; ?>
                <?php if ($tableHasManualTotal): ?>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted">Received</span><span class="text-success ars-tabular">AED <?= number_format($tableReceived,2) ?></span></div>
                <?php else: ?>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted">Paid</span><span class="text-success ars-tabular">AED <?= number_format($paidOnStay,2) ?></span></div>
                <?php endif; ?>
                <?php if ($moneyPayLines): ?>
                <div class="mb-2"><?= $planSchedule ? '' : ars_money_group_html($moneyPayLines) ?>
                    <div class="small text-muted ars-money-last">Last payment: <?= h(date('d M Y', strtotime((string)end($moneyPayLines)['date']))) ?></div></div>
                <?php endif; ?>
                <?php if ($planSchedule || $earlyUnusedPending > 0.009): ?>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted">Balance (whole stay)</span><span class="ars-tabular">AED <?= number_format($balanceDue,2) ?></span></div>
                <?php if ($moneyStory['balance_note'] !== ''): ?><div class="small text-muted mb-1 ars-money-note"><?= h($moneyStory['balance_note']) ?></div><?php endif; ?>
                <?php if (!empty($leavingNote)): ?><div class="small mt-1 ars-money-note" style="color:#92400e;"><i class="bi bi-box-arrow-right me-1"></i>Leaving on <?= h($leavingNote['date']) ?><?= $leavingNote['passed'] ? ' (check the guest out)' : '' ?> &middot; <?= (int)$leavingNote['nights'] ?> night<?= $leavingNote['nights'] === 1 ? '' : 's' ?> not used<br>Dues after that date are cancelled at check-out, once you confirm.</div><?php endif; ?>
                <div class="d-flex justify-content-between fw-bold"><span>Due now</span><span class="ars-tabular <?= $dueNow > 0.009 ? 'text-danger' : 'text-success' ?>">AED <?= number_format($dueNow,2) ?></span></div>
                <?php if ($earlyUnusedPending > 0.009): ?>
                <?php
                $euAmountLabel = 'AED ' . number_format($earlyUnusedPending, 2);
                $euLeftLabel = date('d M Y', strtotime((string)$earlyUnused['left_on']));
                ?>
                <div class="alert alert-warning mt-2 mb-2 p-2" id="earlyUnusedBox">
                    <div class="d-flex justify-content-between fw-semibold"><span><i class="bi bi-calendar-x me-1"></i>Unused after early check-out (<?= h($euLeftLabel) ?>)</span><span class="ars-tabular"><?= h($euAmountLabel) ?></span></div>
                    <div class="small mb-2">Billed for nights after the guest left. It is not counted as due. It needs a decision.</div>
                    <div class="d-flex gap-2 flex-wrap">
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="earlyUnusedDecide('early_unused_cancel', <?= h(json_encode("Cancel $euAmountLabel with a credit note?\n\nThis is the bill for nights after the guest left on $euLeftLabel. The guest will no longer owe it. A credit note is posted and it cannot be undone here.")) ?>)"><i class="bi bi-receipt me-1"></i>Cancel with credit note</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="earlyUnusedDecide('early_unused_keep', <?= h(json_encode("Keep $euAmountLabel as a charge?\n\nThe guest still owes it, and it is shown as due again.")) ?>)"><i class="bi bi-cash-coin me-1"></i>Keep as charge</button>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($planSchedule): ?>
                <?php if ($planSchedule['overdue'] > 0.009 && $dueNow > 0.009): ?>
                <div class="small text-danger mt-1"><i class="bi bi-exclamation-triangle me-1"></i>Overdue AED <?= number_format($planSchedule['overdue'], 2) ?></div>
                <?php endif; ?>
                <?php if ($planSchedule['next_due_date']): ?>
                <div class="d-flex justify-content-between mt-1 small"><span class="text-muted">Next due <?= h(date('d M Y', strtotime($planSchedule['next_due_date']))) ?></span><span class="ars-tabular">AED <?= number_format($planSchedule['next_due_amount'], 2) ?></span></div>
                <?php endif; ?>
                <div class="ars-plan-box mt-3">
                    <div class="small fw-semibold mb-1"><i class="bi bi-calendar-month me-1"></i>Monthly plan · AED <?= number_format($planSchedule['monthly_amount'], 2) ?> / month</div>
                    <?php foreach ($planSchedule['instalments'] as $inst): ?>
                    <?php
                    $instBadge = [
                        'paid' => ['Paid', 'bg-success'],
                        'due' => ['Due today', 'bg-warning text-dark'],
                        'overdue' => ['Overdue', 'bg-danger'],
                        'upcoming' => ['Not due yet', 'bg-light text-muted border'],
                        'after_checkout' => ['After check-out', 'bg-secondary'],
                    ][$inst['state']];
                    $instMeta = $planMeta[$inst['seq']] ?? ['method' => null, 'notes' => null];
                    // The note only; a method saved earlier stays stored but is no longer asked for or shown.
                    $instNote = trim((string)$instMeta['notes']);
                    ?>
                    <div class="border-top py-1" data-plan-seq="<?= (int)$inst['seq'] ?>">
                        <div class="d-flex justify-content-between align-items-center small">
                            <span><?= h(date('d M Y', strtotime($inst['due_date']))) ?></span>
                            <span class="d-flex align-items-center gap-2">
                                <span class="ars-tabular">AED <?= number_format($inst['amount'], 2) ?></span>
                                <span class="badge <?= $instBadge[1] ?>"><?= h($instBadge[0]) ?></span>
                                <button type="button" class="btn btn-link btn-sm p-0 ars-plan-add" title="Add a note" aria-label="Add a note"><i class="bi <?= $instNote !== '' ? 'bi-pencil' : 'bi-plus-circle' ?>"></i></button>
                            </span>
                        </div>
                        <?php if ($instNote !== ''): ?><div class="small text-muted ars-plan-line"><?= h($instNote) ?></div><?php endif; ?>
                        <?php $pd = $moneyPlanDetails[(int)$inst['seq']] ?? null; if ($pd): ?>
                        <div class="ars-money-group">
                            <?php if ($pd['invoice']): ?><?= ars_money_line_html('invoice', $pd['invoice']['date'], 'Invoiced · ' . $pd['invoice']['label'], null, $pd['invoice']['id'] > 0 ? 'financial_document_view.php?id=' . $pd['invoice']['id'] : null) ?><?php endif; ?>
                            <?php foreach ($pd['pays'] as $pp): ?><?= ars_money_line_html('paid', $pp['date'], 'Paid · ' . $pp['method'] . ($pp['ref'] !== '' ? ' · ref ' . $pp['ref'] : ''), (float)$pp['amount']) ?><?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <div class="ars-plan-edit d-none mt-1" data-method="<?= h((string)($instMeta['method'] ?? '')) ?>">
                            <div class="d-flex gap-2">
                                <input type="text" class="form-control form-control-sm ars-plan-notes" maxlength="500" placeholder="Note (for example: paid by cheque, ref 123)" aria-label="Note" value="<?= h((string)$instMeta['notes']) ?>">
                                <button type="button" class="btn btn-sm btn-ars ars-plan-save">Save</button>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php else: ?>
                <div class="d-flex justify-content-between fw-bold"><span>Balance due</span><span class="ars-tabular <?= $balanceDue > 0.009 ? 'text-danger' : 'text-success' ?>">AED <?= number_format($balanceDue,2) ?></span></div>
                <?php if ($moneyStory['balance_note'] !== ''): ?><div class="small text-muted mt-1 ars-money-note"><?= h($moneyStory['balance_note']) ?></div><?php endif; ?>
                <?php if (!empty($leavingNote)): ?><div class="small mt-1 ars-money-note" style="color:#92400e;"><i class="bi bi-box-arrow-right me-1"></i>Leaving on <?= h($leavingNote['date']) ?><?= $leavingNote['passed'] ? ' (check the guest out)' : '' ?> &middot; <?= (int)$leavingNote['nights'] ?> night<?= $leavingNote['nights'] === 1 ? '' : 's' ?> not used<br>Dues after that date are cancelled at check-out, once you confirm.</div><?php endif; ?>
                <?php endif; ?>
                <?php if ($earlyUnused['decision'] !== null && !$isCancelled): ?>
                <div class="small text-muted mt-2" id="earlyUnusedNote"><i class="bi bi-calendar-x me-1"></i>Early check-out (<?= h(date('d M Y', strtotime((string)$earlyUnused['left_on']))) ?>): unused nights
                    <?= $earlyUnused['decision'] === 'keep' ? 'kept as a charge' : 'cancelled with a credit note' ?> · AED <?= number_format($earlyUnused['decided_amount'], 2) ?><?= $earlyUnused['decided_by'] ? ' · ' . h($earlyUnused['decided_by']) : '' ?>
                    <?php if ($earlyUnused['decision'] === 'keep'): ?> · <a href="#" onclick="earlyUnusedDecide('early_unused_reopen', <?= h(json_encode('Undo "keep as charge"? The amount waits for a decision again.')) ?>); return false;">Undo</a><?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if ($tableHasManualTotal): ?>
                <!-- <div class="d-flex justify-content-between mt-2 pt-2 border-top">
                    <span class="text-muted small">Per invoices</span>
                    <span class="text-muted small ars-tabular">AED <?= number_format($docsStayTotal, 2) ?> · due <?= number_format($docsBalanceDue, 2) ?></span>
                </div> -->
                <?php endif; ?>
                
                <?php
                // Only what guest credit does not already account for is a genuine
                // loose payment sitting against no document.
                $trulyUnapplied = round($unappliedAmount - $guestCreditOpen, 2);
                ?>
                <?php if ($hasFinancialDocs && $trulyUnapplied > 0.009): ?>
                <div class="d-flex justify-content-between mt-1">
                    <span class="text-warning small"><i class="bi bi-exclamation-triangle me-1"></i>Unapplied payments</span>
                    <span class="text-warning small ars-tabular">AED <?= number_format($trulyUnapplied, 2) ?></span>
                </div>
                <?php endif; ?>
                <?php if ($hasFinancialDocs && $docsOpenBalance < -0.009 && $creditCarried < 0.01): ?>
                <div class="d-flex justify-content-between mt-1">
                    <span class="text-success small">Owed to guest</span>
                    <span class="text-success small ars-tabular">AED <?= number_format(abs($docsOpenBalance), 2) ?></span>
                </div>
                <?php endif; ?>
                <div class="mt-2"><?= $isCancelled ? '<span class="badge bg-secondary">Cancelled</span>' : arsPaymentStatusBadge(ars_booking_payment_status_from($stayTotal, $balanceDue, $stayTotal - max(0.0, $balanceDue), (string)($booking['payment_status'] ?? ''))) ?></div>
                <?php if ($dueNow > 0.009): ?>
                <button type="button" class="btn btn-ars btn-sm w-100 mt-3" data-bs-toggle="modal" data-bs-target="#addPaymentModal"><i class="bi bi-cash-coin me-1"></i>Collect AED <?= number_format($dueNow, 2) ?></button>
                <?php endif; ?>
                <?php if ($depositAmount > 0): ?>
                <?php
                  $depRefundedAmt = (float)($booking['deposit_refunded_amount'] ?? 0);
                  $depForfeitedAmt = (float)($booking['deposit_forfeited_amount'] ?? 0);
                  $depHeldAmt = ars_deposit_held_remaining($booking);
                ?>
                <hr>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted"><i class="bi bi-shield-lock me-1"></i>Security deposit</span><span class="ars-tabular">AED <?= number_format($depositAmount,2) ?></span></div>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted small">Deposit status</span><?= $depositBadge ?></div>
                <?php $depLines = ars_money_deposit_lines(ars_deposit_ledger_rows($conn, $arsCompanyId, (int)$booking['id']), ars_deposit_methods()); ?>
                <?php if ($depLines): ?><div class="mb-1"><?= ars_money_group_html($depLines) ?></div><?php endif; ?>
                <?php if ($depositPartReceived): ?>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted small">Received so far</span><span class="ars-tabular">AED <?= number_format($depositReceivedSoFar, 2) ?></span></div>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted small">Still due</span><span class="text-danger ars-tabular">AED <?= number_format($depositStillDue, 2) ?></span></div>
                <?php endif; ?>
                <?php if ($depRefundedAmt > 0.009): ?>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted small">Refunded to guest</span><span class="text-success ars-tabular">AED <?= number_format($depRefundedAmt, 2) ?></span></div>
                <?php endif; ?>
                <?php if ($depForfeitedAmt > 0.009): ?>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted small">Deductions kept</span><span class="text-warning ars-tabular">AED <?= number_format($depForfeitedAmt, 2) ?></span></div>
                <?php endif; ?>
                <?php if (in_array($depositStatus, ['received', 'partially_refunded'], true) && $depHeldAmt > 0.009): ?>
                <div class="d-flex justify-content-between mb-1"><span class="text-muted small">Still held</span><span class="ars-tabular">AED <?= number_format($depHeldAmt, 2) ?></span></div>
                <?php endif; ?>
                <div class="small text-muted mt-1">Held separately — not part of stay total or VAT. Deductions have no VAT.</div>
                <?php endif; ?>
                <?php if ($collectNow > 0.009): ?>
                <div class="ars-ws-collect-now mt-3 pt-3 border-top">
                  <div class="d-flex justify-content-between align-items-baseline gap-2">
                    <div>
                      <div class="fw-bold">Amount to collect now</div>
                      <div class="small text-muted"><?= $planSchedule ? 'Payment due' : 'Stay balance' ?><?= $depositPendingCollect ? ' + pending deposit' : '' ?></div>
                    </div>
                    <span class="fw-bold fs-5 ars-tabular" style="color:var(--ars-primary)">AED <?= number_format($collectNow, 2) ?></span>
                  </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
</div>
</div>

<?php if (ars_user_has_core($conn) && in_array(strtolower((string)$booking['status']), ['confirmed', 'checked_in', 'checked-in'], true)):
    $cuOccEnd = substr((string)($booking['actual_check_out'] ?: $booking['check_out']), 0, 10);
    $cuMin = substr((string)$booking['check_in'], 0, 10);
    // A later move has to come after the one before it.
    if (!empty($bvMoves)) {
        $cuMin = max($cuMin, date('Y-m-d', strtotime(substr((string)end($bvMoves)['move_date'], 0, 10) . ' +1 day')));
    }
    $cuMax = date('Y-m-d', strtotime($cuOccEnd . ' -1 day'));
    $cuDefault = max($cuMin, min(date('Y-m-d'), $cuMax));
?>
<div class="modal fade" id="changeUnitModal" tabindex="-1" aria-labelledby="changeUnitModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="changeUnitModalLabel"><i class="bi bi-arrow-left-right me-2"></i>Change unit</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">For a guest who moved to another unit during the stay, for example because of a maintenance problem. Payments and invoices stay as they are. The calendar shows the guest in unit <?= h($booking['unit_number']) ?> up to the move date and in the new unit from it.</p>
                <div class="mb-3">
                    <label class="form-label fw-semibold small" for="cuUnit">New unit</label>
                    <select class="form-select" id="cuUnit">
                        <option value="">Choose a unit</option>
                        <?php foreach (ars_fetch_short_term_units($conn, $arsCompanyId) as $cuU): if ((int)$cuU['id'] === (int)$booking['unit_id']) { continue; } ?>
                        <option value="<?= (int)$cuU['id'] ?>"><?= h($cuU['unit_number']) ?><?= !empty($cuU['building_name']) ? ' · ' . h($cuU['building_name']) : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold small" for="cuDate">Moved on <span class="text-muted fw-normal">(first night in the new unit)</span></label>
                    <input type="date" class="form-control" id="cuDate" value="<?= h($cuDefault) ?>" min="<?= h($cuMin) ?>" max="<?= h($cuMax) ?>">
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold small" for="cuReason">Reason <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="cuReason" maxlength="500" placeholder="For example: AC problem in the first unit">
                </div>
                <div class="small text-muted">The new unit must be free from the move date to the end of the stay. Door codes, keys, housekeeping and a contract for the new unit are handled separately.</div>
                <div class="small text-danger mt-2" id="cuMsg" aria-live="polite"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-ars" id="cuSave">Move guest</button>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    var btn = document.getElementById('cuSave');
    if (!btn) return;
    btn.addEventListener('click', function () {
        var msg = document.getElementById('cuMsg');
        var unit = document.getElementById('cuUnit').value;
        var date = document.getElementById('cuDate').value;
        var reason = document.getElementById('cuReason').value.trim();
        if (!unit) { msg.textContent = 'Choose the new unit.'; return; }
        if (!date) { msg.textContent = 'Pick the date the guest moved.'; return; }
        if (!reason) { msg.textContent = 'Enter the reason for the move.'; return; }
        var meta = document.querySelector('meta[name="csrf-token"]');
        var fd = new FormData();
        fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
        fd.append('action', 'change_unit');
        fd.append('booking_id', <?= (int)$booking['id'] ?>);
        fd.append('to_unit_id', unit);
        fd.append('move_date', date);
        fd.append('reason', reason);
        btn.disabled = true; msg.textContent = 'Moving...';
        fetch('ajax_booking_actions.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.success) { window.location.reload(); return; }
                msg.textContent = d.error || 'Could not change the unit.';
                btn.disabled = false;
            })
            .catch(function () { msg.textContent = 'Could not change the unit.'; btn.disabled = false; });
    });
})();
</script>
<?php endif; ?>
<!-- Edit Stay Dates Modal (pending + unlocked only) -->
<?php if ($booking['status'] === 'pending' && !$finLocked): ?>
<div class="modal fade" id="editStayDatesModal" tabindex="-1" aria-labelledby="editStayDatesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title" id="editStayDatesModalLabel"><i class="bi bi-calendar-range me-2"></i>Edit stay dates</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">Correct check-in / check-out on this <strong>pending</strong> booking. Availability is rechecked and nights / stay total are recalculated. No revenue journal is posted until you Confirm.</p>
                <div id="editStayDatesAlert" class="d-none"></div>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold" for="editStayCheckIn">Check-in</label>
                        <input type="date" class="form-control" id="editStayCheckIn" value="<?= h((string)$booking['check_in']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold" for="editStayCheckOut">Check-out</label>
                        <input type="date" class="form-control" id="editStayCheckOut" value="<?= h((string)$booking['check_out']) ?>">
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="editStayPreviewBtn"><i class="bi bi-calculator me-1"></i>Preview price</button>
                </div>
                <div id="editStayPreviewBox" class="ars-card mb-3 d-none">
                    <div class="card-body py-3 small">
                        <div class="row g-2">
                            <div class="col-6"><span class="text-muted">Nights</span><div><span id="editStayOldNights">—</span> → <strong id="editStayNewNights">—</strong></div></div>
                            <div class="col-6"><span class="text-muted">Stay total</span><div>AED <span id="editStayOldTotal">—</span> → <strong>AED <span id="editStayNewTotal">—</span></strong></div></div>
                            <div class="col-6"><span class="text-muted">Subtotal</span><div id="editStayNewSubtotal">—</div></div>
                            <div class="col-6"><span class="text-muted">VAT</span><div id="editStayNewVat">—</div></div>
                        </div>
                    </div>
                </div>
                <div class="border rounded p-3">
                    <div class="fw-semibold mb-2">Security deposit</div>
                    <p class="small text-muted mb-2 mb-md-3">No automatic commercial rule — choose Keep or set a new amount (same as create).</p>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="editStayDepositMode" id="editStayDepKeep" value="keep" checked>
                        <label class="form-check-label" for="editStayDepKeep">Keep current deposit (AED <?= number_format($depositAmount, 2) ?>)</label>
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="editStayDepositMode" id="editStayDepSet" value="set" <?= in_array($depositStatus, ['none', 'pending'], true) ? '' : 'disabled' ?>>
                        <label class="form-check-label" for="editStayDepSet">Set new deposit amount</label>
                    </div>
                    <div class="mt-2" id="editStayDepAmountWrap" style="display:none">
                        <label class="form-label small fw-semibold" for="editStayDepAmount">New deposit (AED)</label>
                        <input type="number" step="0.01" min="0" class="form-control" id="editStayDepAmount" value="<?= number_format($depositAmount, 2, '.', '') ?>" <?= in_array($depositStatus, ['none', 'pending'], true) ? '' : 'disabled' ?>>
                        <?php if (!in_array($depositStatus, ['none', 'pending'], true)): ?>
                        <small class="text-danger">Deposit can no longer be changed (status: <?= h($depositStatus) ?>).</small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-ars" id="editStayApplyBtn" disabled><i class="bi bi-check-lg me-1"></i>Apply changes</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Internal Note Modal -->
<div class="modal fade" id="internalNoteModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-sticky me-2"></i>Add Internal Note</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <label class="form-label fw-semibold">Note</label>
                <textarea id="internalNoteText" class="form-control" rows="4" maxlength="4000" placeholder="Staff-only note (not shown to guest)"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-ars" onclick="saveInternalNote()"><i class="bi bi-check-lg me-1"></i>Save</button>
            </div>
        </div>
    </div>
</div>

<!-- Check Out Modal -->
<div class="modal fade" id="checkoutModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-box-arrow-right me-2"></i>Check out guest</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="checkoutModalAlert" class="d-none"></div>
                <label class="form-label fw-semibold" for="checkoutDate">Check-out date</label>
                <input type="date" id="checkoutDate" class="form-control">
                <div class="small text-muted mt-2" id="checkoutDateHint"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-ars" id="checkoutConfirmBtn"><i class="bi bi-box-arrow-right me-1"></i>Check out</button>
            </div>
        </div>
    </div>
</div>

<!-- Add Charge Modal -->
<div class="modal fade" id="addChargeModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-receipt me-2"></i>Add Charge</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Type</label>
                    <select id="chargeType" class="form-select">
                        <option value="cleaning_fee">Cleaning Fee</option>
                        <option value="late_checkout">Late Checkout</option>
                        <option value="extra_guest">Extra Guest</option>
                        <option value="damage">Damage</option>
                        <option value="other">Other</option>
                    </select>
                </div>
                <div class="mb-3"><label class="form-label fw-semibold">Description</label><input type="text" id="chargeDesc" class="form-control"></div>
                <div class="row g-3">
                    <div class="col-12 col-sm-6"><label class="form-label fw-semibold">Qty</label><input type="number" id="chargeQty" class="form-control" value="1" min="1"></div>
                    <div class="col-12 col-sm-6"><label class="form-label fw-semibold">Unit Price (AED)</label><input type="number" step="0.01" id="chargePrice" class="form-control" value="0"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-ars" onclick="addCharge()"><i class="bi bi-check-lg me-1"></i>Add</button>
            </div>
        </div>
    </div>
</div>

<!-- Rate (Stay & guest): the monthly rent; the next extension is priced at it ÷ 30 a night -->
<div class="modal fade" id="abrModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">Edit monthly rent</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <div id="abrAlert"></div>
                <div id="abrStep1">
                    <div class="small mb-3">Now: <strong><?= h(abr_label($dispRateType, $dispRate)) ?></strong></div>
                    <label class="form-label fw-semibold" for="abrRate">Monthly rent (AED)</label>
                    <input type="number" step="0.01" min="0" id="abrRate" class="form-control"
                           value="<?= $dispRateType === 'monthly' && $dispRate !== null ? h(number_format((float)$dispRate, 2, '.', '')) : '' ?>">
                    <div class="form-text mb-3">Daily will be <strong>AED <span id="abrDaily">—</span></strong> (monthly ÷ 30). The next extension on the Extend tab is priced at this daily rate. Bills already made do not change.</div>
                    <label class="form-label fw-semibold" for="abrReason">Reason <span class="text-danger">*</span></label>
                    <textarea id="abrReason" class="form-control" rows="2" maxlength="500" placeholder="Why is the rent changing?"></textarea>
                </div>
                <div id="abrStep2" class="d-none">
                    <div class="alert alert-warning py-2 mb-3" id="abrWhat"></div>
                    <div class="small mb-1 fw-semibold">Last change of the rent on this booking</div>
                    <div class="small text-muted" id="abrLast"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-link" id="abrBack" hidden>Back</button>
                <button type="button" class="btn btn-ars" id="abrSave">Save</button>
                <button type="button" class="btn btn-ars" id="abrConfirm" hidden>Confirm</button>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var $ = function (id) { return document.getElementById(id); };
  if (!$('abrModal')) return;
  var esc = function (s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML; };
  var alertMsg = function (msg) { $('abrAlert').innerHTML = msg ? '<div class="alert alert-danger py-2">' + esc(msg) + '</div>' : ''; };
  var step = function (n) {
    $('abrStep1').classList.toggle('d-none', n !== 1);
    $('abrStep2').classList.toggle('d-none', n !== 2);
    $('abrSave').hidden = n !== 1; $('abrConfirm').hidden = n !== 2; $('abrBack').hidden = n !== 2;
  };
  var daily = function () {
    var m = parseFloat($('abrRate').value);
    $('abrDaily').textContent = m > 0 ? (Math.round(m / 30 * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '—';
  };
  $('abrRate').addEventListener('input', daily);
  $('abrModal').addEventListener('show.bs.modal', function () { $('abrReason').value = ''; daily(); alertMsg(''); step(1); });
  var post = function (confirm) {
    var meta = document.querySelector('meta[name="ars-csrf"]');
    var fd = new FormData();
    fd.append('action', 'set_booking_rate');
    fd.append('booking_id', String(window.ARS_BOOKING_ID));
    fd.append('rate', $('abrRate').value);
    fd.append('reason', $('abrReason').value);
    if (confirm) fd.append('confirm', '1');
    fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
    return fetch('ajax_booking_actions.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  };
  $('abrBack').addEventListener('click', function () { alertMsg(''); step(1); });
  $('abrSave').addEventListener('click', function () {
    if ($('abrReason').value.trim().length < 5) { alertMsg('Write the reason for the change.'); return; }
    $('abrSave').disabled = true;
    post(false).then(function (d) {
      $('abrSave').disabled = false;
      if (!d.success) { alertMsg(d.error || 'Could not check the change.'); return; }
      var p = d.preview;
      $('abrWhat').innerHTML = 'Rent: ' + esc(p.old) + ' → <strong>' + esc(p.new) + '</strong><br>'
        + 'Daily: <strong>AED ' + esc(p.night) + '</strong> (÷ 30), used for the next extension. Bills already made do not change.<br>'
        + 'Reason: ' + esc($('abrReason').value.trim());
      $('abrLast').innerHTML = d.last
        ? 'By <strong>' + esc(d.last.by) + '</strong> on ' + esc(d.last.at) + ' (' + esc(d.last.change) + ')<br>Reason: “' + esc(d.last.reason) + '”'
        : 'Not changed before.';
      alertMsg(''); step(2);
    }).catch(function () { $('abrSave').disabled = false; alertMsg('Network error'); });
  });
  $('abrConfirm').addEventListener('click', function () {
    $('abrConfirm').disabled = true;
    post(true).then(function (d) {
      if (d.success) { window.location.reload(); return; }
      $('abrConfirm').disabled = false; alertMsg(d.error || 'Could not save.');
    }).catch(function () { $('abrConfirm').disabled = false; alertMsg('Network error'); });
  });
});

(function () {
  var rows = document.querySelectorAll('div[data-plan-seq]');
  if (!rows.length) return;
  rows.forEach(function (row) {
    var seq = row.getAttribute('data-plan-seq');
    var box = row.querySelector('.ars-plan-edit');
    var add = row.querySelector('.ars-plan-add');
    var method = { value: box ? (box.getAttribute('data-method') || '') : '' }; // kept as it was; only the note is edited now
    var notes = row.querySelector('.ars-plan-notes');
    var btn = row.querySelector('.ars-plan-save');
    if (!box || !add || !btn) return;
    add.addEventListener('click', function () { box.classList.toggle('d-none'); if (!box.classList.contains('d-none')) notes.focus(); });
    btn.addEventListener('click', function () {
      var meta = document.querySelector('meta[name="ars-csrf"]');
      var fd = new FormData();
      fd.append('action', 'save_payment_plan_note');
      fd.append('booking_id', String(window.ARS_BOOKING_ID));
      fd.append('seq', seq);
      fd.append('method', method.value);
      fd.append('notes', notes.value);
      fd.append('_csrf', window.ARS_CSRF || (meta ? meta.content : ''));
      btn.disabled = true;
      fetch('ajax_booking_actions.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d || !d.success) throw new Error((d && d.error) || 'Could not save.');
          var text = notes.value.trim();
          var line = row.querySelector('.ars-plan-line');
          if (text) {
            if (!line) { line = document.createElement('div'); line.className = 'small text-muted ars-plan-line'; box.parentNode.insertBefore(line, box); }
            line.textContent = text;
          } else if (line) { line.remove(); }
          add.querySelector('i').className = 'bi ' + (text ? 'bi-pencil' : 'bi-plus-circle');
          box.classList.add('d-none');
        })
        .catch(function (e) { alert(e.message || 'Could not save.'); })
        .then(function () { btn.disabled = false; });
    });
  });
})();
</script>

<!-- Add Payment Modal -->
<div class="modal fade" id="addPaymentModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-cash-coin me-2"></i>Record Payment</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="payModalAlert" class="d-none"></div>
                <?php if ($openDocsBalance > 0.009): ?>
                <div class="alert alert-info py-2 small mb-3">
                    Open financial documents: <strong>AED <?= number_format($openDocsBalance, 2) ?></strong>.
                    Payment allocates automatically to unpaid invoices (original / service / extension) via the Financial Adapter.
                </div>
                <?php endif; ?>
                <?php
                $planLocked = $paymentPlan && $tableReceived >= (float)$paymentPlan['monthly_amount'] - 0.009;
                ?>
                <ul class="nav nav-pills nav-fill mb-3 ars-pay-mode" role="tablist">
                    <li class="nav-item"><button type="button" class="nav-link<?= $paymentPlan ? '' : ' active' ?>" data-pay-mode="full">Full</button></li>
                    <li class="nav-item"><button type="button" class="nav-link<?= $paymentPlan ? ' active' : '' ?>" data-pay-mode="monthly">Monthly</button></li>
                </ul>
                <div class="row g-3">
                    <div class="col-12" data-pay-pane="monthly"<?= $paymentPlan ? '' : ' hidden' ?>>
                        <label class="form-label fw-semibold" for="payMonthlyAmount">Monthly amount (AED)</label>
                        <input type="number" step="0.01" min="0" id="payMonthlyAmount" class="form-control"
                               value="<?= number_format($planDefaultMonthly, 2, '.', '') ?>"<?= $planLocked ? ' readonly' : '' ?>>
                        <div class="form-text">
                            <?php if ($planLocked): ?>
                                A month is already paid, so this amount is fixed. Use <strong>Switch to Full</strong> if it was set wrong.
                            <?php else: ?>
                                One payment per month from check-in. The last month takes whatever is left. Only months whose date has come count as due.
                            <?php endif; ?>
                        </div>
                        <div id="payPlanPreview" class="ars-plan-box mt-2 small"
                             data-plan-monthly="<?= $paymentPlan ? h(number_format((float)$paymentPlan['monthly_amount'], 2, '.', '')) : '' ?>"
                             data-plan-rows="<?= h($planRowsJson) ?>"></div>
                        <div class="d-flex flex-wrap gap-2 mt-2">
                            <button type="button" class="btn btn-ars-outline btn-sm" id="paySavePlanBtn"><i class="bi bi-calendar-check me-1"></i>Save plan only</button>
                            <?php if ($paymentPlan): ?>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="payClearPlanBtn"><i class="bi bi-arrow-counterclockwise me-1"></i>Switch to Full</button>
                            <?php endif; ?>
                        </div>
                        <div class="form-text">Save plan only sets the months without recording money. Record saves the plan and the payment together.
                            <?php if ($paymentPlan): ?>The pencil on a month corrects its date, amount or status; the other months share what is left.<?php endif; ?></div>
                    </div>
                    <div class="col-12 col-sm-6" data-pay-pane="full"<?= $paymentPlan ? ' hidden' : '' ?>>
                        <?php
                        // Every payment row's Total amount is what THAT line charges, not
                        // the booking total: the Payments table carries what a line leaves
                        // unpaid down to the next row. So only the very first payment can
                        // safely default to the stay total. On a booking that already has
                        // payments, prefilling the stay total adds the whole total in again
                        // and the outstanding never clears - a later payment settles what is
                        // already owed, so it charges nothing and defaults to zero.
                        $payTotalDefault = empty($payments) ? $stayTotal : 0.0;
                        ?>
                        <label class="form-label fw-semibold" for="payTotalAmount">Total amount (AED)</label>
                        <input type="number" step="0.01" min="0" id="payTotalAmount" class="form-control"
                               value="<?= number_format($payTotalDefault, 2, '.', '') ?>"
                               data-summary-total="<?= number_format($stayTotal, 2, '.', '') ?>">
                        <div class="form-text">
                            <?php if (empty($payments)): ?>
                                What the stay totals. The outstanding below is this figure minus what you receive.
                            <?php else: ?>
                                Leave at <strong>0</strong> to just clear the outstanding. Enter an amount only if this line
                                charges something new (extension or extra service) - it is added to the outstanding, not the booking total.
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold" for="payAmount">Received amount (AED) *</label>
                        <input type="number" step="0.01" id="payAmount" class="form-control"
                               value="<?= number_format($paymentPlan ? $planReceivedDefault : max($balanceDue, $openDocsBalance),2,'.','') ?>"
                               data-full-default="<?= number_format(max($balanceDue, $openDocsBalance),2,'.','') ?>"
                               data-monthly-default="<?= $paymentPlan ? number_format($planReceivedDefault,2,'.','') : '' ?>">
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold">Method</label>
                        <select id="payMethod" class="form-select" data-ars-receipt-method>
                            <option value="cash">Cash</option>
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="card">Card</option>
                            <option value="online">Online</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold">Post to GL account (RE) *</label>
                        <select id="payReceiptAccount" class="form-select" data-ars-receipt-account required>
                            <option value="">Select account…</option>
                        </select>
                        <div class="form-text">Posts under Real Estate company COA — active cash accounts under <strong>1100</strong> (except Stripe clearing 1140) or bank accounts under <strong>1200</strong>.</div>
                    </div>
                    <div class="col-12 col-sm-6"><label class="form-label fw-semibold">Date *</label><input type="date" id="payDate" class="form-control" value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-12 col-sm-6"><label class="form-label fw-semibold">Reference #</label><input type="text" id="payRef" class="form-control"></div>
                    <div class="col-8"><label class="form-label fw-semibold">Payment Link URL</label><input type="url" id="payLink" class="form-control" placeholder="https://..." onchange="toggleLinkStatus()"></div>
                    <div class="col-4"><label class="form-label fw-semibold">Link Status</label>
                        <select id="payLinkStatus" class="form-select" disabled>
                            <option value="paid">Paid</option>
                            <option value="pending">Pending</option>
                        </select>
                    </div>
                    <div class="col-12"><label class="form-label fw-semibold">Notes</label><textarea id="payNotes" class="form-control" rows="2"></textarea></div>
                    <div class="col-12">
                        <label class="form-label fw-semibold" for="payEvidenceFile">Payment evidence</label>
                        <input type="file" id="payEvidenceFile" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.doc,.docx,.xls,.xlsx,.txt">
                        <div class="form-text">Optional — bank slip, transfer screenshot or receipt photo. Max 10 MB. Filed under Payment Receipts on the Documents tab.</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-ars" id="payRecordBtn" data-ars-action="record-payment">
                    <i class="bi bi-check-lg me-1"></i>Record
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Edit Payment Modal -->
<div class="modal fade" id="editPaymentModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-pencil me-2"></i>Edit payment <span id="editPayIdLabel"></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="editPayModalAlert" class="d-none"></div>
                <input type="hidden" id="editPayId">
                <div class="row g-3">
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold" for="editPayTotalAmount">Total amount (AED)</label>
                        <input type="number" step="0.01" min="0" id="editPayTotalAmount" class="form-control">
                        <div class="form-text">What this row charges. <strong>0</strong> means the payment only clears outstanding; a figure here is added to the outstanding. Leave blank to use the Pricing Summary total (AED <?= number_format($stayTotal, 2) ?>).</div>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold" for="editPayAmount">Received amount (AED) *</label>
                        <input type="number" step="0.01" min="0" id="editPayAmount" class="form-control">
                        <div class="form-text">Zero is allowed — a line that carries a total with nothing received yet.</div>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold" for="editPayMethod">Method</label>
                        <select id="editPayMethod" class="form-select" data-ars-receipt-method>
                            <option value="cash">Cash</option>
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="card">Card</option>
                            <option value="online">Online</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold" for="editPayReceiptAccount">Post to GL account (RE) *</label>
                        <select id="editPayReceiptAccount" class="form-select" data-ars-receipt-account required>
                            <option value="">Select account…</option>
                        </select>
                    </div>
                    <div class="col-12 col-sm-6"><label class="form-label fw-semibold" for="editPayDate">Date *</label><input type="date" id="editPayDate" class="form-control" max="<?= date('Y-m-d') ?>"></div>
                    <div class="col-12 col-sm-6"><label class="form-label fw-semibold" for="editPayRef">Reference #</label><input type="text" id="editPayRef" class="form-control"></div>
                    <div class="col-12"><label class="form-label fw-semibold" for="editPayNotes">Notes</label><textarea id="editPayNotes" class="form-control" rows="2"></textarea></div>
                </div>
                <p class="small text-muted mt-3 mb-0">Changing amount, method, GL account or date reverses the old journal and posts a new one. Reference and notes update directly.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-ars" id="editPaySaveBtn"><i class="bi bi-check-lg me-1"></i>Save changes</button>
            </div>
        </div>
    </div>
</div>

<!-- Payment evidence: files that prove one payment -->
<div class="modal fade" id="paymentEvidenceModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-paperclip me-2"></i>Payment evidence <span id="payEvIdLabel"></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="payEvModalAlert" class="d-none"></div>
                <input type="hidden" id="payEvPaymentId">
                <div id="payEvList" class="list-group list-group-flush small mb-3"></div>
                <label class="form-label fw-semibold" for="payEvFile">Add file</label>
                <input type="file" id="payEvFile" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.doc,.docx,.xls,.xlsx,.txt">
                <div class="form-text">Bank slip, transfer screenshot or receipt photo. Max 10 MB.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-ars" id="payEvUploadBtn"><i class="bi bi-upload me-1"></i>Upload</button>
            </div>
        </div>
    </div>
</div>

<!-- Deposit Receive Modal -->
<div class="modal fade" id="depositReceiveModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-shield-lock me-2"></i>Record Deposit Received</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="depRecModalAlert" class="d-none"></div>
                <?php $depRecDue = $depositStatus === 'pending' ? $depositStillDue : $depositAmount; ?>
                <div class="small mb-2">Still due: <strong>AED <?= number_format($depRecDue, 2) ?></strong><?= $depFx($depRecDue) ?><?php if ($depositPartReceived): ?> <span class="text-muted">(AED <?= number_format($depositReceivedSoFar, 2) ?> of <?= number_format($depositAmount, 2) ?> received)</span><?php endif; ?></div>
                <div class="mb-3"><label class="form-label fw-semibold">Amount (AED)</label>
                    <input type="number" step="0.01" min="0.01" max="<?= number_format($depRecDue, 2, '.', '') ?>" id="depRecAmount" class="form-control" value="<?= number_format($depRecDue, 2, '.', '') ?>" data-due="<?= number_format($depRecDue, 2, '.', '') ?>"<?php if ($depositCurrency !== 'AED'): ?> data-fx-currency="<?= h($depositCurrency) ?>" data-fx-rate="<?= h($depositFxRateText) ?>"<?php endif; ?>>
                    <?php if ($depositCurrency !== 'AED'): ?><small class="d-block">Deposit taken in <?= h($depositCurrency) ?> at <?= h($depositFxRateText) ?>: enter the AED value. <strong id="depRecFxHint"></strong></small><?php endif; ?>
                    <small class="text-muted">Paid in parts? Enter this payment only (max <?= number_format($depRecDue, 2) ?>).</small></div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Method</label>
                    <select id="depRecMethod" class="form-select" data-ars-receipt-method>
                        <option value="cash">Cash</option>
                        <option value="bank_transfer">Bank Transfer</option>
                        <option value="card">Card</option>
                        <option value="cheque">Cheque</option>
                    </select>
                </div>
                <div class="row g-2 mb-3 d-none" id="depRecChequeFields">
                    <div class="col-6"><label class="form-label fw-semibold">Cheque no. *</label><input type="text" id="depRecChequeNo" class="form-control" maxlength="40"></div>
                    <div class="col-6"><label class="form-label fw-semibold">Bank <span class="text-muted fw-normal">(optional)</span></label><input type="text" id="depRecChequeBank" class="form-control" maxlength="80"></div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Post to GL account (RE) *</label>
                    <select id="depRecReceiptAccount" class="form-select" data-ars-receipt-account required>
                        <option value="">Select account…</option>
                    </select>
                </div>
                <div class="mb-3"><label class="form-label fw-semibold">Date received</label><input type="date" id="depRecDate" class="form-control" value="<?= date('Y-m-d') ?>"></div>
                <div class="mb-1"><label class="form-label fw-semibold">Notes <span class="text-muted fw-normal">(optional)</span></label><textarea id="depRecNotes" class="form-control" rows="2" maxlength="500"></textarea></div>
                <input type="hidden" id="depRecToken" value="<?= h(bin2hex(random_bytes(8))) ?>">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success" data-ars-action="receive-deposit"><i class="bi bi-check-lg me-1"></i>Save payment</button>
            </div>
        </div>
    </div>
</div>

<!-- Deposit Settle Modal (refund + optional deductions, no VAT) -->
<div class="modal fade" id="depositRefundModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-arrow-counterclockwise me-2"></i>Settle security deposit</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="depSettleModalAlert"></div>
                <?php $maxRefund = ars_deposit_held_remaining($booking); ?>
                <p class="small text-muted mb-3">
                    Held remaining: <strong>AED <?= number_format($maxRefund, 2) ?></strong><?= $depFx($maxRefund) ?>.
                    Deductions release liability to HH income with <strong>no VAT</strong> (damage → 4140, lost/other → 4410).
                    Refund cash/bank posts on Real Estate COA — select the account below.
                </p>
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <label class="form-label fw-semibold mb-0">Deductions</label>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="depAddDeductionBtn"><i class="bi bi-plus-lg me-1"></i>Add line</button>
                    </div>
                    <div id="depDeductionRows" class="d-flex flex-column gap-2"></div>
                    <small class="text-muted">Leave empty for a cash-only refund of the amount below.</small>
                </div>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Refund to guest (AED)</label>
                        <input type="number" step="0.01" min="0" id="depRefAmount" class="form-control"
                               value="<?= number_format($maxRefund, 2, '.', '') ?>"
                               max="<?= number_format($maxRefund, 2, '.', '') ?>"
                               data-held-remaining="<?= number_format($maxRefund, 2, '.', '') ?>">
                        <small class="form-text text-muted">Defaults to remaining after deductions.</small>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Method</label>
                        <select id="depRefMethod" class="form-select" data-ars-receipt-method>
                            <option value="cash">Cash</option>
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="card">Card</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Date</label>
                        <input type="date" id="depRefDate" class="form-control" value="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold">Post refund to GL account (RE) *</label>
                        <select id="depRefReceiptAccount" class="form-select" data-ars-receipt-account required>
                            <option value="">Select account…</option>
                        </select>
                        <div class="form-text">Required when refund amount &gt; 0. Deduction-only settle may leave this blank.</div>
                    </div>
                </div>
                <div class="ars-card mt-3 mb-0">
                    <div class="card-body py-2 small">
                        <div class="d-flex justify-content-between"><span>Deductions total</span><strong id="depDeductTotalLbl">AED 0.00</strong></div>
                        <div class="d-flex justify-content-between"><span>Refund to guest</span><strong id="depRefundTotalLbl">AED <?= number_format($maxRefund, 2) ?></strong></div>
                        <div class="d-flex justify-content-between border-top pt-1 mt-1"><span>Still held after settle</span><strong id="depStillHeldLbl">AED 0.00</strong></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-warning" data-ars-action="settle-deposit" onclick="settleDeposit()">
                    <i class="bi bi-check-lg me-1"></i>Settle deposit
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Print / Send documents -->
<div class="modal fade" id="documentsActionModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title" id="documentsActionTitle"><i class="bi bi-file-earmark-pdf me-2"></i>Documents</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="docsActionAlert" class="d-none"></div>
                <p class="small text-muted mb-2" id="docsActionHint">Choose a document. PDF uses the existing booking document helpers (no new journals).</p>
                <div id="docsActionList" class="list-group list-group-flush">
                    <div class="text-muted small py-3 text-center">Loading…</div>
                </div>
                <hr class="my-3">
                <button type="button" class="btn btn-outline-secondary btn-sm w-100" id="docsPrintPageBtn">
                    <i class="bi bi-printer me-1"></i>Print this page
                </button>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Staff attachments -->
<div class="modal fade" id="attachmentModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-upload me-2"></i>Upload document</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="attachModalAlert" class="d-none"></div>
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="attachCategory">Document type</label>
                    <select id="attachCategory" class="form-select">
                        <?php foreach ($docCategories as $optKey => $optMeta): ?>
                        <option value="<?= h($optKey) ?>"<?= $optKey === 'other' ? ' selected' : '' ?>><?= h($optMeta['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Files the system did not generate go here. Any type can be added later, including for older bookings.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Upload file</label>
                    <input type="file" id="attachFileInput" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.doc,.docx,.xls,.xlsx,.txt">
                    <div class="form-text">Max 10 MB. PDF, images, Office, or text. Stored company-scoped; PHP execution blocked in uploads.</div>
                </div>
                <button type="button" class="btn btn-ars btn-sm mb-3" id="attachUploadBtn"><i class="bi bi-upload me-1"></i>Upload</button>
                <div id="attachList" class="list-group list-group-flush small">
                    <div class="text-muted py-2">Loading…</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Amendment / money documents (Phase 2D adapter — new docs only) -->
<div class="modal fade" id="amendmentModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ars-primary);color:#fff">
                <h5 class="modal-title"><i class="bi bi-file-earmark-diff me-2"></i>Booking amendment</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="amendModalAlert" class="d-none"></div>
                <p class="small text-muted">Creates a <strong>new</strong> financial document via the Financial Adapter (GL company per BR-ARS-FIN-001). Does not rewrite posted invoice history.</p>
                <ul class="nav nav-tabs mb-3" role="tablist">
                    <li class="nav-item"><button type="button" class="nav-link active" data-ars-amend-pane="service" id="amendTabService">Service</button></li>
                    <li class="nav-item"><button type="button" class="nav-link" data-ars-amend-pane="damage" id="amendTabDamage">Damage</button></li>
                    <li class="nav-item"><button type="button" class="nav-link" data-ars-amend-pane="extension" id="amendTabExtension">Extension</button></li>
                    <li class="nav-item"><button type="button" class="nav-link" data-ars-amend-pane="adjustment" id="amendTabAdjustment">Rate adjustment</button></li>
                    <li class="nav-item"><button type="button" class="nav-link" data-ars-amend-pane="credit" id="amendTabCredit">Credit note</button></li>
                </ul>
                <div data-ars-amend-panel="service" class="ars-amend-panel">
                    <div class="mb-3"><label class="form-label fw-semibold">Description *</label><input type="text" id="amendSvcDesc" class="form-control" placeholder="e.g. Extra cleaning / late checkout fee"></div>
                    <div class="row g-3">
                        <div class="col-sm-6"><label class="form-label fw-semibold">Amount ex-VAT (AED) *</label><input type="number" step="0.01" min="0.01" id="amendSvcNet" class="form-control" value="0"></div>
                        <div class="col-sm-6"><label class="form-label fw-semibold">Qty</label><input type="number" step="1" min="1" id="amendSvcQty" class="form-control" value="1"></div>
                    </div>
                    <p class="small text-muted mt-2 mb-0">Posts <code>service_invoice</code> → revenue role ADDITIONAL_SERVICE (4140 HH). VAT follows booking mode.</p>
                </div>
                <div data-ars-amend-panel="damage" class="ars-amend-panel d-none">
                    <div class="mb-3"><label class="form-label fw-semibold">Description *</label><input type="text" id="amendDmgDesc" class="form-control" placeholder="e.g. Broken glass / furniture damage"></div>
                    <div class="mb-3"><label class="form-label fw-semibold">Amount ex-VAT (AED) *</label><input type="number" step="0.01" min="0.01" id="amendDmgNet" class="form-control" value="0"></div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="amendDmgApplyDep">
                        <label class="form-check-label" for="amendDmgApplyDep">Apply held deposit toward this damage (optional)</label>
                    </div>
                    <div class="mb-0 d-none" id="amendDmgDepWrap">
                        <label class="form-label fw-semibold">Deposit apply amount (AED)</label>
                        <input type="number" step="0.01" min="0" id="amendDmgDepAmt" class="form-control" value="0">
                    </div>
                    <p class="small text-muted mt-2 mb-0">Posts <code>service_invoice</code> line_type damage → DAMAGE_REVENUE (4140 HH). Prefer deposit settle deductions for simple forfeit cases.</p>
                </div>
                <div data-ars-amend-panel="extension" class="ars-amend-panel d-none">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">New check-out date *</label>
                        <input type="date" id="amendExtOut" class="form-control"
                               min="<?= h(date('Y-m-d', strtotime((string)$booking['check_out'] . ' +1 day'))) ?>"
                               value="<?= h(date('Y-m-d', strtotime((string)$booking['check_out'] . ' +1 day'))) ?>">
                        <div class="form-text">Current check-out: <?= h((string)$booking['check_out']) ?>. Added nights billed at nightly rate via extension invoice.</div>
                    </div>
                </div>
                <div data-ars-amend-panel="adjustment" class="ars-amend-panel d-none">
                    <div class="mb-3"><label class="form-label fw-semibold">Description *</label><input type="text" id="amendAdjDesc" class="form-control" value="Rate correction per contract"></div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Amount (AED) *</label>
                        <input type="number" step="0.01" min="0.01" id="amendAdjNet" class="form-control" value="0">
                        <div class="form-text">
                            Booking VAT mode: <strong><?= h(strtolower((string)($booking['vat_mode'] ?? 'exclusive'))) ?></strong> —
                            <?php if (strtolower((string)($booking['vat_mode'] ?? 'exclusive')) === 'inclusive'): ?>
                                enter the <strong>gross</strong> difference; VAT is extracted from it.
                            <?php else: ?>
                                enter the <strong>net (ex-VAT)</strong> difference; VAT is added on top.
                            <?php endif; ?>
                            Current stay total: AED <?= number_format((float)$booking['total_amount'], 2) ?>.
                        </div>
                    </div>
                    <p class="small text-muted mt-2 mb-0">Posts <code>adjustment_invoice</code> (ARS-ADJ) → revenue role ROOM_REVENUE. Use this for rate/total corrections on a locked booking — not Service, which books to ADDITIONAL_SERVICE_REVENUE.</p>
                </div>
                <div data-ars-amend-panel="credit" class="ars-amend-panel d-none">
                    <div class="mb-3"><label class="form-label fw-semibold">Description</label><input type="text" id="amendCnDesc" class="form-control" value="Stay credit note"></div>
                    <div class="mb-3"><label class="form-label fw-semibold">Amount ex-VAT (AED) *</label><input type="number" step="0.01" min="0.01" id="amendCnNet" class="form-control" value="0"></div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="amendCnGuestCredit" checked>
                        <label class="form-check-label" for="amendCnGuestCredit">Create guest credit liability (default). Untick for AR reduction only.</label>
                    </div>
                    <p class="small text-muted mt-2 mb-0">Stay refund / CN path — separate from security deposit refund (already live on Deposit tab).</p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-ars" id="amendSubmitBtn"><i class="bi bi-check-lg me-1"></i>Post document</button>
            </div>
        </div>
    </div>
</div>

<?php
ars_shell_end();
