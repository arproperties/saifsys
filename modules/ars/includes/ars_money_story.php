<?php
/**
 * The detail lines under the Pricing Summary totals on the booking page: what was invoiced and when,
 * what was received and when, and why the balance is what it is. Read only; nothing here writes.
 */

function ars_money_doc_label(string $type): string
{
    $m = ['original_invoice' => 'Original stay', 'extension_invoice' => 'Extension', 'service_invoice' => 'Service',
        'adjustment_invoice' => 'Adjustment', 'credit_note' => 'Credit note'];
    return $m[$type] ?? ucfirst(str_replace('_', ' ', $type));
}

function ars_money_method_label(string $method): string
{
    $m = ['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'card' => 'Card', 'online' => 'Online', 'cheque' => 'Cheque'];
    return $m[$method] ?? ($method !== '' ? ucfirst(str_replace('_', ' ', $method)) : 'Payment');
}

/**
 * @param list<array<string,mixed>> $docs     rows of ars_report_financial_documents()
 * @param list<array<string,mixed>> $payments rows of ars_booking_payments
 * @return array{docs:list<array<string,mixed>>,pays:list<array<string,mixed>>,balance_note:string}
 */
function ars_money_story(array $docs, array $payments, float $balanceDue): array
{
    $outDocs = [];
    foreach ($docs as $d) {
        if (in_array(strtolower((string)($d['status'] ?? '')), ['draft', 'voided', 'reversed'], true)) {
            continue;
        }
        $type = (string)($d['document_type'] ?? '');
        $credit = $type === 'credit_note';
        $outDocs[] = [
            'id' => (int)($d['id'] ?? 0),
            'date' => (string)($d['document_date'] ?? ''),
            'label' => ars_money_doc_label($type),
            'number' => (string)($d['document_number'] ?? ''),
            'amount' => ($credit ? -1 : 1) * abs((float)($d['total_amount'] ?? 0)),
            'credit' => $credit,
        ];
    }
    usort($outDocs, static function ($a, $b) {
        return strcmp($a['date'], $b['date']) ?: ($a['id'] <=> $b['id']);
    });

    $outPays = [];
    foreach ($payments as $p) {
        $amt = (float)($p['amount'] ?? 0);
        if ($amt <= 0.004) {
            continue;
        }
        $outPays[] = [
            'date' => (string)($p['payment_date'] ?? ''),
            'method' => ars_money_method_label((string)($p['payment_method'] ?? '')),
            'ref' => trim((string)($p['reference_number'] ?? '')),
            'amount' => $amt,
            'refund' => false,
        ];
        $ref = (float)($p['amount_refunded'] ?? 0);
        if ($ref > 0.004) {
            $outPays[] = ['date' => substr((string)($p['refunded_at'] ?? $p['payment_date'] ?? ''), 0, 10), 'method' => 'Refund',
                'ref' => '', 'amount' => -$ref, 'refund' => true];
        }
    }
    usort($outPays, static function ($a, $b) {
        return strcmp($a['date'], $b['date']);
    });

    // One line on why the balance is what it is.
    $note = '';
    $lastPay = $outPays ? end($outPays)['date'] : '';
    $lastBilled = null;
    foreach ($outDocs as $d) {
        if (!$d['credit']) {
            $lastBilled = $d;
        }
    }
    $lastCredit = null;
    foreach ($outDocs as $d) {
        if ($d['credit']) {
            $lastCredit = $d;
        }
    }
    if ($balanceDue <= 0.009 && $lastPay !== '') {
        $note = 'Cleared on ' . date('d M Y', strtotime($lastPay));
    } elseif ($lastCredit !== null && (!$lastBilled || $lastCredit['date'] >= $lastBilled['date'])) {
        $note = 'Reduced by a credit note on ' . date('d M Y', strtotime($lastCredit['date']));
    } elseif ($lastBilled !== null) {
        $note = 'Since ' . date('d M Y', strtotime($lastBilled['date'])) . ', when the ' . strtolower($lastBilled['label']) . ' was invoiced';
    }
    return ['docs' => $outDocs, 'pays' => $outPays, 'balance_note' => $note];
}

/** One detail line (HTML). $kind: invoice | credit | paid | refund. */
function ars_money_line_html(string $kind, string $date, string $text, ?float $amount, ?string $linkHref = null, bool $hidden = false): string
{
    $icon = ['invoice' => '&#9670;', 'credit' => '&#9660;', 'paid' => '&#9679;', 'refund' => '&#9679;'][$kind] ?? '&bull;';
    $cls = ['invoice' => 'text-body', 'credit' => 'text-muted', 'paid' => 'text-success', 'refund' => 'text-danger'][$kind] ?? '';
    $t = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    if ($linkHref !== null) {
        $t = '<a class="text-decoration-none" href="' . htmlspecialchars($linkHref, ENT_QUOTES, 'UTF-8') . '">' . $t . '</a>';
    }
    $amt = $amount === null ? '' : ($amount < 0 ? '&minus;' : '') . number_format(abs($amount), 2);
    return '<div class="ars-money-line small ' . $cls . ($hidden ? ' d-none' : '') . '"' . ($hidden ? ' data-money-extra="1"' : '') . '>'
        . '<span class="ars-money-ico" aria-hidden="true">' . $icon . '</span>'
        . '<span class="ars-money-date">' . htmlspecialchars($date !== '' ? date('d M', strtotime($date)) : '', ENT_QUOTES, 'UTF-8') . '</span>'
        . '<span class="ars-money-text">' . $t . '</span>'
        . '<span class="ars-tabular ms-auto">' . $amt . '</span></div>';
}

/** The lines of one group, showing the last 3 and a "Show all" link when there are more than 4. */
function ars_money_group_html(array $lines): string
{
    $n = count($lines);
    if ($n === 0) {
        return '';
    }
    $limit = $n > 4 ? $n - 3 : 0;
    $out = '<div class="ars-money-group">';
    foreach ($lines as $i => $l) {
        $out .= ars_money_line_html($l['kind'], $l['date'], $l['text'], $l['amount'], $l['href'] ?? null, $i < $limit);
    }
    if ($limit > 0) {
        $out .= '<a href="#" class="small text-decoration-none ars-money-more" data-more="' . $limit . '">Show all ' . $n . '</a>';
    }
    return $out . '</div>';
}

/**
 * For a booking on a monthly plan: what belongs under each instalment row.
 * The invoice is the latest one dated on or before the instalment's due date (the first invoice for the first month);
 * the payments are matched to the instalments oldest first, as the money came in.
 *
 * @param list<array<string,mixed>> $instalments rows of the plan schedule (seq, due_date, amount)
 * @param array{docs:list<array<string,mixed>>,pays:list<array<string,mixed>>} $story
 * @return array<int,array{invoice:?array<string,mixed>,pays:list<array<string,mixed>>}> seq => details
 */
function ars_money_plan_details(array $instalments, array $story): array
{
    $invoices = array_values(array_filter($story['docs'], static function ($d) {
        return !$d['credit'];
    }));
    $queue = [];
    foreach ($story['pays'] as $p) {
        if (!$p['refund']) {
            $queue[] = ['p' => $p, 'left' => (float)$p['amount']];
        }
    }
    $out = [];
    foreach ($instalments as $inst) {
        $due = (string)$inst['due_date'];
        $inv = null;
        foreach ($invoices as $d) {
            if ($d['date'] <= $due) {
                $inv = $d;
            }
        }
        if ($inv === null && $invoices) {
            $inv = $invoices[0];
        }
        $need = (float)$inst['amount'];
        $pays = [];
        foreach ($queue as &$q) {
            if ($need <= 0.004) {
                break;
            }
            if ($q['left'] <= 0.004) {
                continue;
            }
            $take = min($need, $q['left']);
            $q['left'] -= $take;
            $need -= $take;
            $pays[] = ['date' => $q['p']['date'], 'method' => $q['p']['method'], 'ref' => $q['p']['ref'], 'amount' => $take];
        }
        unset($q);
        $out[(int)$inst['seq']] = ['invoice' => $inv, 'pays' => $pays];
    }
    return $out;
}

/**
 * Detail lines for the Security deposit block: when it came in and how, and when and how it went out.
 *
 * @param list<array<string,mixed>> $ledger rows of ars_security_deposits (not reversed)
 * @param array<string,string> $methods deposit method code => label
 * @return list<array<string,mixed>> lines for ars_money_group_html()
 */
function ars_money_deposit_lines(array $ledger, array $methods): array
{
    $lines = [];
    foreach ($ledger as $r) {
        if (($r['status'] ?? '') !== 'posted') {
            continue;
        }
        $type = (string)($r['event_type'] ?? '');
        $amt = (float)($r['amount'] ?? 0);
        $date = substr((string)(($r['received_date'] ?? '') ?: ($r['posted_at'] ?? '') ?: ($r['created_at'] ?? '')), 0, 10);
        $href = !empty($r['id']) ? 'financial_document_view.php?deposit_id=' . (int)$r['id'] : null;
        if ($type === 'received') {
            $m = (string)($r['payment_method'] ?? '');
            $label = $methods[$m] ?? ($m !== '' ? ucfirst(str_replace('_', ' ', $m)) : '');
            $text = 'Received' . ($label !== '' ? ' · ' . $label : '') . (trim((string)($r['cheque_no'] ?? '')) !== '' ? ' · cheque ' . trim((string)$r['cheque_no']) : '');
            $lines[] = ['kind' => 'paid', 'date' => $date, 'text' => $text, 'amount' => $amt, 'href' => $href];
        } elseif (strpos($type, 'refund') !== false) {
            $lines[] = ['kind' => 'refund', 'date' => $date, 'text' => ($type === 'partial_refund' ? 'Part refunded' : 'Refunded') . ' to guest', 'amount' => -$amt, 'href' => $href];
        } else {
            $lines[] = ['kind' => 'credit', 'date' => $date, 'text' => 'Kept · ' . ucfirst(str_replace('_', ' ', $type)), 'amount' => -$amt, 'href' => $href];
        }
    }
    usort($lines, static function ($a, $b) {
        return strcmp($a['date'], $b['date']);
    });
    return $lines;
}
