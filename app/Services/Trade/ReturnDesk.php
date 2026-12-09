<?php

namespace App\Services\Trade;

use App\Enums\MapKey;
use App\Enums\MovementKind;
use App\Models\Advance;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Services\Care\ServiceProvisioner;
use App\Services\Ledger\AccountResolver;
use App\Services\Ledger\Ledger;
use App\Services\Stock\StockEngine;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * SALES RETURN   Dr Sales Returns (net) Dr VAT Payable (tax)  Cr Receivable (total)
 *                restock: Dr Inventory Cr COGS at the cost booked on the sale
 *                credit beyond the open due: cash refund (Dr Receivable Cr Cash) or converted to customer advance.
 * PURCHASE RETURN Dr Payable (total)  Cr Inventory (cost)  Cr VAT Receivable (tax); stock goes out at original cost
 *                refund beyond the open payable: cash back (Dr Cash Cr Payable) or kept as supplier advance.
 */
class ReturnDesk
{
    public function __construct(private Ledger $ledger, private StockEngine $stock, private AccountResolver $map, private ServiceProvisioner $services, private EmiDesk $emi) {}

    /** $items: [['line_id'=>, 'qty'=>, 'restock'=>bool]] */
    public function saleReturn(Sale $sale, array $items, string $reason, float $refundCash = 0, ?int $refundAccount = null): int
    {
        return DB::transaction(function () use ($sale, $items, $reason, $refundCash, $refundAccount) {
            $sale = Sale::lockForUpdate()->findOrFail($sale->id);
            if ($sale->status->value !== 'approved') {
                throw new DomainException('Only approved sales can be returned.');
            }
            if ($this->emi->hasActivePlan('sale', $sale->id)) {
                throw new DomainException('This sale is on EMI. Settle or cancel the EMI plan before a return.');
            }
            $discountFactor = $sale->gross > 0 ? ($sale->gross - $sale->discount) / $sale->gross : 1;
            $net = $tax = $restockCost = 0.0;
            $rows = [];
            foreach ($items as $it) {
                $line = SaleLine::lockForUpdate()->where('sale_id', $sale->id)->findOrFail($it['line_id']);
                $left = round($line->qty - $line->returned_qty, 3);
                if ($it['qty'] <= 0 || $it['qty'] > $left) {
                    throw new DomainException("Return quantity exceeds what is left on line #{$line->id} ({$left}).");
                }
                $amount = round($it['qty'] * $line->unit_price * $discountFactor, 2);
                $net += $amount;
                $tax += round($amount * $line->tax_rate / 100, 2);
                if ($it['restock'] ?? true) {
                    $restockCost += round($it['qty'] * $line->unit_cost, 2);
                }
                $rows[] = [$line, $it, $amount];
            }
            $total = round($net + $tax, 2);
            $retId = DB::table('sale_returns')->insertGetId(['business_id' => $sale->business_id, 'sale_id' => $sale->id,
                'doc_no' => Numbering::next('SRT', 'sale_returns'), 'doc_date' => today(), 'reason' => $reason, 'total' => $total,
                'refunded_cash' => 0, 'status' => 'approved', 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            $no = DB::table('sale_returns')->where('id', $retId)->value('doc_no');

            foreach ($rows as [$line, $it, $amount]) {
                DB::table('sale_return_lines')->insert(['sale_return_id' => $retId, 'sale_line_id' => $line->id, 'qty' => $it['qty'],
                    'amount' => $amount, 'restock' => $it['restock'] ?? true]);
                $line->increment('returned_qty', $it['qty']);
                if ($it['restock'] ?? true) {
                    $this->stock->receive($sale->warehouse_id, $line->variation_id, (float) $it['qty'], (float) $line->unit_cost,
                        MovementKind::SaleReturn, today(), 'sale_return', $retId, $no);
                }
            }
            $party = $sale->customer_id ? ['customer', $sale->customer_id] : null;
            $this->ledger->post('sale_return', $retId, 'main', today(), [
                ['account' => $this->map->for(MapKey::SalesReturn), 'dr' => round($net, 2)],
                ['account' => $this->map->for(MapKey::VatPayable), 'dr' => round($tax, 2)],
                ['account' => $this->map->for(MapKey::Receivable), 'cr' => $total, 'party' => $party],
            ], ['branch_id' => $sale->branch_id, 'narration' => "Sales return {$no}"]);
            if ($restockCost > 0) {
                $this->ledger->post('sale_return', $retId, 'stock', today(), [
                    ['account' => $this->map->for(MapKey::Inventory), 'dr' => round($restockCost, 2)],
                    ['account' => $this->map->for(MapKey::Cogs), 'cr' => round($restockCost, 2)],
                ]);
            }

            $sale->returned = round($sale->returned + $total, 2);
            $excess = max(round($total - $sale->balance_due, 2), 0);   // customer has already paid for this part
            $sale->balance_due = max(round($sale->balance_due - $total, 2), 0);
            $sale->save();
            if ($excess > 0) {
                $refundCash = min($refundCash, $excess);
                if ($refundCash > 0) {
                    if (!$refundAccount) {
                        throw new DomainException('Select the cash/bank account for the refund.');
                    }
                    $this->ledger->post('sale_return', $retId, 'refund', today(), [
                        ['account' => $this->map->for(MapKey::Receivable), 'dr' => $refundCash, 'party' => $party],
                        ['account' => $refundAccount, 'cr' => $refundCash],
                    ], ['kind' => 'payment']);
                    DB::table('sale_returns')->where('id', $retId)->update(['refunded_cash' => $refundCash, 'refund_account_id' => $refundAccount]);
                    Audit::log('refund', 'sale_return', $retId, null, ['cash' => $refundCash]);
                }
                $toAdvance = round($excess - $refundCash, 2);
                if ($toAdvance > 0 && $party) {
                    $adv = Advance::create(['party_type' => 'customer', 'party_id' => $party[1], 'receipt_no' => Numbering::next('CADV', 'advances', 'receipt_no'),
                        'paid_on' => today(), 'cash_account_id' => $refundAccount ?? $this->map->for(MapKey::CashInHand), 'method' => 'return_credit',
                        'amount' => $toAdvance, 'note' => "Credit from {$no}", 'created_by' => auth()->id()]);
                    $this->ledger->post('sale_return', $retId, 'to_advance', today(), [
                        ['account' => $this->map->for(MapKey::Receivable), 'dr' => $toAdvance, 'party' => $party],
                        ['account' => $this->map->for(MapKey::CustomerAdvance), 'cr' => $toAdvance, 'party' => $party],
                    ]);
                }
            }
            $this->services->cancelForSale($sale->id, "Returned via {$no}", collect($rows)->filter(fn ($r) => $r[0]->returned_qty >= $r[0]->qty)->map(fn ($r) => $r[0]->id)->all() ?: [0]);
            Audit::log('create', 'sale_return', $retId, null, ['total' => $total]);
            return $retId;
        });
    }

    public function purchaseReturn(Purchase $p, array $items, string $reason, float $cashBack = 0, ?int $cashAccount = null): int
    {
        return DB::transaction(function () use ($p, $items, $reason, $cashBack, $cashAccount) {
            $p = Purchase::lockForUpdate()->findOrFail($p->id);
            if ($p->status->value !== 'approved') {
                throw new DomainException('Only approved purchases can be returned.');
            }
            if ($this->emi->hasActivePlan('purchase', $p->id)) {
                throw new DomainException('This purchase is on EMI. Settle or cancel the EMI plan before a return.');
            }
            $cost = $tax = 0.0;
            $rows = [];
            $factor = $p->gross > 0 ? ($p->gross - $p->discount) / $p->gross : 1;
            foreach ($items as $it) {
                $line = PurchaseLine::lockForUpdate()->where('purchase_id', $p->id)->findOrFail($it['line_id']);
                $left = round($line->qty - $line->returned_qty, 3);
                if ($it['qty'] <= 0 || $it['qty'] > $left) {
                    throw new DomainException("Return quantity exceeds what is left on line #{$line->id} ({$left}).");
                }
                $amt = round($it['qty'] * $line->unit_cost, 2);
                $cost += $amt;
                $tax += round($amt * $line->tax_rate / 100, 2);
                $rows[] = [$line, $it, $amt];
            }
            $total = round($cost + $tax, 2);
            $retId = DB::table('purchase_returns')->insertGetId(['business_id' => $p->business_id, 'purchase_id' => $p->id,
                'doc_no' => Numbering::next('PRT', 'purchase_returns'), 'doc_date' => today(), 'reason' => $reason, 'total' => $total,
                'status' => 'approved', 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            $no = DB::table('purchase_returns')->where('id', $retId)->value('doc_no');
            foreach ($rows as [$line, $it, $amt]) {
                DB::table('purchase_return_lines')->insert(['purchase_return_id' => $retId, 'purchase_line_id' => $line->id, 'qty' => $it['qty'], 'amount' => $amt]);
                $line->increment('returned_qty', $it['qty']);
                $this->stock->issue($p->warehouse_id, $line->variation_id, (float) $it['qty'], MovementKind::PurchaseReturn, today(), 'purchase_return', $retId, $no, (float) $line->unit_cost);
            }
            $sup = ['supplier', $p->supplier_id];
            $this->ledger->post('purchase_return', $retId, 'main', today(), [
                ['account' => $this->map->for(MapKey::Payable), 'dr' => $total, 'party' => $sup],
                ['account' => $this->map->for(MapKey::Inventory), 'cr' => round($cost, 2)],
                ['account' => $this->map->for(MapKey::VatReceivable), 'cr' => round($tax, 2)],
            ], ['branch_id' => $p->branch_id, 'narration' => "Purchase return {$no}"]);

            $excess = max(round($total - $p->balance_due, 2), 0);   // we had paid for this part already
            $p->returned = round($p->returned + $total, 2);
            $p->balance_due = max(round($p->balance_due - $total, 2), 0);
            $p->save();
            if ($excess > 0) {
                $cashBack = min($cashBack, $excess);
                if ($cashBack > 0) {
                    if (!$cashAccount) {
                        throw new DomainException('Select the cash/bank account that received the refund.');
                    }
                    $this->ledger->post('purchase_return', $retId, 'refund', today(), [
                        ['account' => $cashAccount, 'dr' => $cashBack],
                        ['account' => $this->map->for(MapKey::Payable), 'cr' => $cashBack, 'party' => $sup],
                    ], ['kind' => 'receipt']);
                    DB::table('purchase_returns')->where('id', $retId)->update(['refunded_cash' => $cashBack, 'refund_account_id' => $cashAccount]);
                    Audit::log('refund', 'purchase_return', $retId, null, ['cash' => $cashBack]);
                }
                $keep = round($excess - $cashBack, 2);
                if ($keep > 0) {   // supplier owes us: hold as supplier advance
                    Advance::create(['party_type' => 'supplier', 'party_id' => $p->supplier_id, 'receipt_no' => Numbering::next('SADV', 'advances', 'receipt_no'),
                        'paid_on' => today(), 'cash_account_id' => $cashAccount ?? $this->map->for(MapKey::CashInHand), 'method' => 'return_credit',
                        'amount' => $keep, 'note' => "Credit from {$no}", 'created_by' => auth()->id()]);
                    $this->ledger->post('purchase_return', $retId, 'to_advance', today(), [
                        ['account' => $this->map->for(MapKey::SupplierAdvance), 'dr' => $keep, 'party' => $sup],
                        ['account' => $this->map->for(MapKey::Payable), 'cr' => $keep, 'party' => $sup],
                    ]);
                }
            }
            Audit::log('create', 'purchase_return', $retId, null, ['total' => $total]);
            return $retId;
        });
    }
}
