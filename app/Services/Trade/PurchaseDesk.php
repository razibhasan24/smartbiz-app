<?php

namespace App\Services\Trade;

use App\Enums\DocStatus;
use App\Enums\MapKey;
use App\Enums\MovementKind;
use App\Models\DocPayment;
use App\Models\Purchase;
use App\Models\Variation;
use App\Services\Ledger\AccountResolver;
use App\Services\Ledger\Ledger;
use App\Services\Stock\StockEngine;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Approval posts:
 *   Dr Inventory (stock lines, landed)   Dr Operating Expenses (non-stock)   Dr VAT Receivable (input tax)
 *       Cr Accounts Payable (supplier)   net_total
 *   Then each payment:  Dr Accounts Payable  Cr Cash/Bank
 *   Advance adjustment: Dr Accounts Payable  Cr Supplier Advances
 * Discount reduces the cost of goods (spread proportionally into unit cost).
 */
class PurchaseDesk
{
    public function __construct(private Ledger $ledger, private StockEngine $stock, private AccountResolver $map,
                                private Settlement $settle, private AdvanceDesk $advances, private EmiDesk $emi) {}

    /** $data: supplier_id, warehouse_id, branch_id, doc_date, discount, payments[], use_advance, note. $lines: variation_id, qty, unit_price, tax_rate */
    public function create(array $data, array $lines): Purchase
    {
        if (!$lines) {
            throw new DomainException('Add at least one product.');
        }
        return DB::transaction(function () use ($data, $lines) {
            $gross = round(collect($lines)->sum(fn ($l) => $l['qty'] * $l['unit_price']), 2);
            $discount = min((float) ($data['discount'] ?? 0), $gross);
            $taxable = $gross - $discount;
            $factor = $gross > 0 ? $taxable / $gross : 1;
            $tax = round(collect($lines)->sum(fn ($l) => $l['qty'] * $l['unit_price'] * $factor * ($l['tax_rate'] ?? 0) / 100), 2);
            $net = round($taxable + $tax, 2);
            $paying = $this->settle->sumPayments($data['payments'] ?? []);
            if ($paying + (float) ($data['use_advance'] ?? 0) > $net + 0.009) {
                throw new DomainException('Payments exceed the invoice total.');
            }
            $emi = $data['emi'] ?? null;
            if (($emi['enabled'] ?? false)) {
                if ($net - $paying - (float) ($data['use_advance'] ?? 0) <= 0.009) {
                    throw new DomainException('Nothing is due, so EMI is not needed.');
                }
                $this->emi->preview($emi, $net - $paying - (float) ($data['use_advance'] ?? 0));
                if (empty($emi['bank_account_id'])) {
                    throw new DomainException('Select the bank account for EMI payments.');
                }
            }
            $p = Purchase::create([
                'branch_id' => $data['branch_id'], 'warehouse_id' => $data['warehouse_id'], 'supplier_id' => $data['supplier_id'],
                'doc_no' => Numbering::next(\App\Services\Brand::get('invoice_prefix_purchase', 'PUR'), 'purchases'), 'doc_date' => $data['doc_date'], 'gross' => $gross, 'discount' => $discount,
                'tax' => $tax, 'net_total' => $net, 'balance_due' => $net, 'status' => DocStatus::Pending->value,
                'created_by' => auth()->id(), 'note' => $data['note'] ?? null,
            ]);
            foreach ($lines as $l) {
                $base = $l['qty'] * $l['unit_price'];
                $p->lines()->create(['variation_id' => $l['variation_id'], 'qty' => $l['qty'], 'unit_price' => $l['unit_price'],
                    'tax_rate' => $l['tax_rate'] ?? 0, 'line_total' => round($base, 2),
                    'unit_cost' => round($l['unit_price'] * $factor, 4)]);
            }
            DB::table('settings')->updateOrInsert(['business_id' => $p->business_id, 'key' => "purchase.{$p->id}.pay"],
                ['value' => json_encode(['payments' => $data['payments'] ?? [], 'advance' => (float) ($data['use_advance'] ?? 0),
                    'emi' => ($emi['enabled'] ?? false) ? $emi : null])]);
            Audit::log('create', 'purchase', $p->id, null, $p->toArray());
            if (DB::table('settings')->where('business_id', $p->business_id)->where('key', 'approval.purchase')->value('value') !== '1') {
                $this->approve($p);
            }
            return $p->fresh();
        });
    }

    public function approve(Purchase $p): void
    {
        DB::transaction(function () use ($p) {
            $p = Purchase::lockForUpdate()->with('lines.variation.product')->findOrFail($p->id);
            if (!$p->status->isPostable()) {
                throw new DomainException("Purchase is {$p->status->value}; cannot approve.");
            }
            $stockValue = $otherValue = 0.0;
            foreach ($p->lines as $l) {
                $value = round($l->qty * $l->unit_cost, 2);
                if ($l->variation->product->tracks_stock) {
                    $this->stock->receive($p->warehouse_id, $l->variation_id, (float) $l->qty, (float) $l->unit_cost, MovementKind::Purchase, $p->doc_date, 'purchase', $p->id, $p->doc_no);
                    $stockValue += $value;
                } else {
                    $otherValue += $value;
                }
                Variation::whereKey($l->variation_id)->update(['cost_price' => $l->unit_price]);
            }
            // put rounding drift on the larger side so payable equals net_total exactly
            $drift = round($p->net_total - $p->tax - $stockValue - $otherValue, 2);
            $stockValue > 0 ? $stockValue += $drift : $otherValue += $drift;
            $sup = ['supplier', $p->supplier_id];
            $this->ledger->post('purchase', $p->id, 'invoice', $p->doc_date, [
                ['account' => $this->map->for(MapKey::Inventory), 'dr' => $stockValue],
                ['account' => $this->map->for(MapKey::OperatingExpense), 'dr' => $otherValue],
                ['account' => $this->map->for(MapKey::VatReceivable), 'dr' => $p->tax],
                ['account' => $this->map->for(MapKey::Payable), 'cr' => $p->net_total, 'party' => $sup],
            ], ['branch_id' => $p->branch_id, 'narration' => "Purchase {$p->doc_no}"]);

            $plan = json_decode(DB::table('settings')->where('business_id', $p->business_id)->where('key', "purchase.{$p->id}.pay")->value('value') ?? '{}', true);
            foreach ($plan['payments'] ?? [] as $row) {
                $this->pay($p, $row['account'], $row['method'] ?? 'cash', (float) $row['amount'], $p->doc_date, $row['reference'] ?? null, post: true);
            }
            if (($plan['advance'] ?? 0) > 0) {
                $this->advances->applyTo('purchase', $p, 'supplier', $p->supplier_id, (float) $plan['advance'], $p->doc_date);
            }
            $p->update(['status' => DocStatus::Approved->value, 'approved_by' => auth()->id(), 'approved_at' => now()]);
            $this->settle->refresh($p->fresh(), 'purchase');
            if (!empty($plan['emi'])) {
                $this->emi->create('purchase', $p->fresh(), 'supplier', $p->supplier_id, $plan['emi']);
            }
            Audit::log('approve', 'purchase', $p->id);
        });
    }

    public function pay(Purchase $p, int $accountId, string $method, float $amount, $date, ?string $ref = null, bool $post = true): DocPayment
    {
        if ($amount <= 0) {
            throw new DomainException('Invalid payment amount.');
        }
        $row = DocPayment::create(['doc_type' => 'purchase', 'doc_id' => $p->id, 'account_id' => $accountId, 'method' => $method,
            'amount' => $amount, 'paid_on' => $date, 'reference' => $ref, 'created_by' => auth()->id()]);
        $this->ledger->post('purchase', $p->id, "pay:{$row->id}", $date, [
            ['account' => $this->map->for(MapKey::Payable), 'dr' => $amount, 'party' => ['supplier', $p->supplier_id]],
            ['account' => $accountId, 'cr' => $amount],
        ], ['kind' => 'payment', 'narration' => "Payment for {$p->doc_no}"]);
        Audit::log('payment', 'purchase', $p->id, null, ['amount' => $amount]);
        return $row;
    }

    /** Cancel = reverse stock + journals (blocked when returns exist or stock already consumed). */
    public function cancel(Purchase $p, string $reason): void
    {
        DB::transaction(function () use ($p, $reason) {
            $p = Purchase::lockForUpdate()->findOrFail($p->id);
            if ($p->status === DocStatus::Cancelled) {
                return;
            }
            if (DB::table('purchase_returns')->where('purchase_id', $p->id)->where('status', '!=', 'cancelled')->exists()) {
                throw new DomainException('Cancel the purchase returns first.');
            }
            if ($p->status === DocStatus::Approved) {
                $this->emi->cancelFor('purchase', $p->id);
                $this->stock->reverseSource('purchase', $p->id);
                $this->ledger->reverseSource('purchase', $p->id, $reason);
                $this->advances->releaseFrom('purchase', $p->id);
                DocPayment::where('doc_type', 'purchase')->where('doc_id', $p->id)->update(['voided_at' => now()]);
            }
            $p->update(['status' => DocStatus::Cancelled->value, 'cancel_reason' => $reason, 'balance_due' => 0]);
            Audit::log('cancel', 'purchase', $p->id, null, ['reason' => $reason]);
        });
    }
}
