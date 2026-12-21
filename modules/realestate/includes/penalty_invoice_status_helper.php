<?php
/**
 * Penalty rows on Invoice Mode leases are paid through their invoice (Receipt Allocation),
 * which never sets re_billing_items.is_paid. This read-only helper marks such a row as paid
 * on screen when its penalty invoice is fully paid. Nothing is written to the database.
 */

if (!function_exists('re_penalty_items_apply_invoice_status')) {
    /**
     * @param array<int,array<string,mixed>> $items re_billing_items rows (need id, total_amount, is_paid, is_waived)
     * @return array<int,array<string,mixed>> same rows; paid-by-invoice rows get is_paid=1, paid_amount,
     *         paid_invoice_number and paid_via_invoice=1
     */
    function re_penalty_items_apply_invoice_status(PDO $conn, int $companyId, array $items): array
    {
        $ids = [];
        foreach ($items as $it) {
            if (empty($it['is_paid']) && empty($it['is_waived']) && (int)($it['id'] ?? 0) > 0) {
                $ids[] = (int)$it['id'];
            }
        }
        if (!$ids) {
            return $items;
        }

        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $conn->prepare("
                SELECT o.source_id AS billing_item_id,
                       i.invoice_number, i.total_amount, i.outstanding_amount, i.status
                FROM re_obligations o
                JOIN re_invoice_items ii ON ii.obligation_id = o.id AND ii.company_id = o.company_id
                JOIN re_invoices i ON i.id = ii.invoice_id AND i.company_id = ii.company_id
                WHERE o.company_id = ? AND o.source_type = 'billing_item' AND o.source_id IN ($ph)
                  AND i.status NOT IN ('cancelled', 'void')
                ORDER BY i.id DESC
            ");
            $st->execute(array_merge([$companyId], $ids));
            $paid = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $bid = (int)$r['billing_item_id'];
                if (isset($paid[$bid])) {
                    continue; // newest live invoice wins
                }
                $fullyPaid = $r['status'] === 'paid'
                    || ((float)$r['total_amount'] > 0 && (float)$r['outstanding_amount'] <= 0.005);
                $paid[$bid] = $fullyPaid ? (string)$r['invoice_number'] : null;
            }
        } catch (Throwable $e) {
            error_log('re_penalty_items_apply_invoice_status: ' . $e->getMessage());
            return $items;
        }

        foreach ($items as &$it) {
            $bid = (int)($it['id'] ?? 0);
            if (!empty($paid[$bid])) {
                $it['is_paid'] = 1;
                $it['paid_amount'] = $it['total_amount'];
                $it['paid_invoice_number'] = $paid[$bid];
                $it['paid_via_invoice'] = 1;
            }
        }
        unset($it);
        return $items;
    }
}
