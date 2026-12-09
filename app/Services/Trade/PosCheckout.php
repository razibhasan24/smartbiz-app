<?php

namespace App\Services\Trade;

use App\Enums\DocStatus;
use App\Enums\MapKey;
use App\Enums\MovementKind;
use App\Models\DocPayment;
use App\Models\Sale;
use App\Models\Variation;
use App\Services\Care\ServiceProvisioner;
use App\Services\Ledger\AccountResolver;
use App\Services\Ledger\Ledger;
use App\Services\Stock\StockEngine;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Sale approval posts
 *   Dr Receivable (net_total)  Dr Sales Discount        Cr Sales Revenue (gross)  Cr VAT Payable  Cr Service Income
 *   Dr COGS  Cr Inventory (moving-average cost at the moment of sale)
 * then each split payment (Dr Cash/Bank Cr Receivable) and the advance adjustment (Dr Customer Advances Cr Receivable).
 * The whole checkout is one DB transaction; the client UUID makes offline replays idempotent.
 */
class PosCheckout
{
    public function __construct(private Ledger $ledger, private StockEngine $stock, private AccountResolver $map,
                                private Settlement $settle, private AdvanceDesk $advances, private ServiceProvisioner $services,
                                private EmiDesk $emi) {}

    /**
     * $cart: customer_id?, branch_id, warehouse_id, doc_date, discount, payments[], use_advance, client_uuid?, lines[]
     * line:  variation_id, qty, unit_price, tax_rate?, service?{...}
     */
    public function checkout(array $cart): Sale
    {
        if (empty($cart['lines'])) {
            throw new DomainException('Cart is empty.');
        }
        if ($uuid = $cart['client_uuid'] ?? null) {
            if ($dup = Sale::where('client_uuid', $uuid)->first()) {
                DB::table('sync_logs')->insert(['business_id' => $dup->business_id, 'client_uuid' => $uuid, 'outcome' => 'duplicate',
                    'sale_id' => $dup->id, 'created_at' => now(), 'updated_at' => now()]);
                return $dup;
            }
        }
        return DB::transaction(function () use ($cart) {
            $customerId = $cart['customer_id'] ?? null;
            $gross = round(collect($cart['lines'])->sum(fn ($l) => $l['qty'] * $l['unit_price']), 2);
            $discount = min(round((float) ($cart['discount'] ?? 0), 2), $gross);
            $factor = $gross > 0 ? ($gross - $discount) / $gross : 1;
            $tax = round(collect($cart['lines'])->sum(fn ($l) => $l['qty'] * $l['unit_price'] * $factor * ($l['tax_rate'] ?? 0) / 100), 2);
            $svcCharge = round(collect($cart['lines'])->sum(fn ($l) => ($l['service']['required'] ?? false) ? (float) ($l['service']['charge'] ?? 0) : 0), 2);
            $net = round($gross - $discount + $tax + $svcCharge, 2);

            $paying = $this->settle->sumPayments($cart['payments'] ?? []);
            $adv = round((float) ($cart['use_advance'] ?? 0), 2);
            if ($adv > 0 && !$customerId) {
                throw new DomainException('Select a customer to adjust advance.');
            }
            if ($paying + $adv > $net + 0.009) {
                throw new DomainException('Paid amount cannot exceed the invoice total. Record the extra as customer advance.');
            }
            $emi = $cart['emi'] ?? null;
            if (($emi['enabled'] ?? false)) {
                if (!$customerId) {
                    throw new DomainException('Select a customer to sell on EMI.');
                }
                if ($net - $paying - $adv <= 0.009) {
                    throw new DomainException('Nothing is due, so EMI is not needed.');
                }
                $this->emi->preview($emi, $net - $paying - $adv);   // validates installments / rate / dates
                if (empty($emi['bank_account_id'])) {
                    throw new DomainException('Select the bank account for EMI collection.');
                }
            }
            if (!$customerId && $paying + $adv < $net - 0.009) {
                throw new DomainException('Walk-in sale must be paid in full; select a customer for due sales.');
            }

            $sale = Sale::create([
                'branch_id' => $cart['branch_id'], 'warehouse_id' => $cart['warehouse_id'], 'customer_id' => $customerId,
                'doc_no' => Numbering::next(\App\Services\Brand::get('invoice_prefix_sale', 'INV'), 'sales'), 'doc_date' => $cart['doc_date'] ?? today(), 'client_uuid' => $cart['client_uuid'] ?? null,
                'gross' => $gross, 'discount' => $discount, 'tax' => $tax, 'net_total' => $net, 'balance_due' => $net,
                'status' => DocStatus::Pending->value, 'created_by' => auth()->id(),
            ]);

            $lineModels = [];
            foreach ($cart['lines'] as $i => $l) {
                $lineModels[$i] = $sale->lines()->create(['variation_id' => $l['variation_id'], 'qty' => $l['qty'], 'unit_price' => $l['unit_price'],
                    'tax_rate' => $l['tax_rate'] ?? 0, 'line_total' => round($l['qty'] * $l['unit_price'], 2),
                    'serials' => isset($l['service']['serials']) ? implode(',', $l['service']['serials']) : null]);
            }
            DB::table('settings')->updateOrInsert(['business_id' => $sale->business_id, 'key' => "sale.{$sale->id}.plan"],
                ['value' => json_encode(['payments' => $cart['payments'] ?? [], 'advance' => $adv, 'svc_charge' => $svcCharge,
                    'emi' => ($emi['enabled'] ?? false) ? $emi : null,
                    'services' => collect($cart['lines'])->map(fn ($l) => $l['service'] ?? null)->all()])]);
            Audit::log('create', 'sale', $sale->id, null, $sale->toArray());

            if (DB::table('settings')->where('business_id', $sale->business_id)->where('key', 'approval.sale')->value('value') !== '1') {
                $this->approve($sale);
            }
            return $sale->fresh();
        });
    }

    public function approve(Sale $sale): void
    {
        DB::transaction(function () use ($sale) {
            $sale = Sale::lockForUpdate()->with('lines.variation.product')->findOrFail($sale->id);
            if (!$sale->status->isPostable()) {
                throw new DomainException("Sale is {$sale->status->value}; cannot approve.");
            }
            $plan = json_decode(DB::table('settings')->where('business_id', $sale->business_id)->where('key', "sale.{$sale->id}.plan")->value('value') ?? '{}', true);
            $party = $sale->customer_id ? ['customer', $sale->customer_id] : null;

            $cogs = 0.0;
            foreach ($sale->lines as $line) {
                if ($line->variation->product->tracks_stock) {
                    [$cost, $value] = $this->stock->issue($sale->warehouse_id, $line->variation_id, (float) $line->qty, MovementKind::Sale, $sale->doc_date, 'sale', $sale->id, $sale->doc_no);
                    $line->update(['unit_cost' => $cost]);
                    $cogs += $value;
                }
            }
            $cogs = round($cogs, 2);
            $svc = round((float) ($plan['svc_charge'] ?? 0), 2);

            $this->ledger->post('sale', $sale->id, 'invoice', $sale->doc_date, [
                ['account' => $this->map->for(MapKey::Receivable), 'dr' => $sale->net_total, 'party' => $party, 'memo' => $sale->doc_no],
                ['account' => $this->map->for(MapKey::SalesDiscount), 'dr' => $sale->discount],
                ['account' => $this->map->for(MapKey::SalesRevenue), 'cr' => $sale->gross],
                ['account' => $this->map->for(MapKey::VatPayable), 'cr' => $sale->tax],
                ['account' => $this->map->for(MapKey::ServiceIncome), 'cr' => $svc],
            ], ['branch_id' => $sale->branch_id, 'narration' => "Sale {$sale->doc_no}"]);
            $this->ledger->post('sale', $sale->id, 'cogs', $sale->doc_date, [
                ['account' => $this->map->for(MapKey::Cogs), 'dr' => $cogs],
                ['account' => $this->map->for(MapKey::Inventory), 'cr' => $cogs],
            ], ['branch_id' => $sale->branch_id, 'narration' => "COGS {$sale->doc_no}"]);

            foreach ($plan['payments'] ?? [] as $row) {
                $this->receive($sale, (int) $row['account'], $row['method'] ?? 'cash', (float) $row['amount'], $sale->doc_date, $row['reference'] ?? null);
            }
            if (($plan['advance'] ?? 0) > 0) {
                $this->advances->applyTo('sale', $sale, 'customer', $sale->customer_id, (float) $plan['advance'], $sale->doc_date);
            }
            foreach ($sale->lines as $i => $line) {
                if ($cfg = ($plan['services'][$i] ?? null)) {
                    $this->services->provision($sale, $line, $cfg);
                }
            }
            $sale->update(['status' => DocStatus::Approved->value, 'cost_total' => $cogs, 'approved_by' => auth()->id(), 'approved_at' => now()]);
            $this->settle->refresh($sale->fresh(), 'sale');
            if (!empty($plan['emi']) && $sale->customer_id) {
                $this->emi->create('sale', $sale->fresh(), 'customer', $sale->customer_id, $plan['emi']);
            }
            Audit::log('approve', 'sale', $sale->id);
        });
    }

    /** Collect money later against a due invoice. */
    public function receive(Sale $sale, int $accountId, string $method, float $amount, $date, ?string $ref = null): DocPayment
    {
        if ($amount <= 0) {
            throw new DomainException('Payment must be positive.');
        }
        $row = DocPayment::create(['doc_type' => 'sale', 'doc_id' => $sale->id, 'account_id' => $accountId, 'method' => $method,
            'amount' => $amount, 'paid_on' => $date, 'reference' => $ref, 'created_by' => auth()->id()]);
        $this->ledger->post('sale', $sale->id, "pay:{$row->id}", $date, [
            ['account' => $accountId, 'dr' => $amount],
            ['account' => $this->map->for(MapKey::Receivable), 'cr' => $amount, 'party' => $sale->customer_id ? ['customer', $sale->customer_id] : null],
        ], ['kind' => 'receipt', 'narration' => "Receipt for {$sale->doc_no}"]);
        Audit::log('payment', 'sale', $sale->id, null, ['amount' => $amount]);
        return $row;
    }

    public function cancel(Sale $sale, string $reason): void
    {
        DB::transaction(function () use ($sale, $reason) {
            $sale = Sale::lockForUpdate()->findOrFail($sale->id);
            if ($sale->status === DocStatus::Cancelled) {
                return;
            }
            if (DB::table('sale_returns')->where('sale_id', $sale->id)->where('status', '!=', 'cancelled')->exists()) {
                throw new DomainException('Cancel the sales returns first.');
            }
            if ($sale->status === DocStatus::Approved) {
                $this->emi->cancelFor('sale', $sale->id);
                $this->stock->reverseSource('sale', $sale->id);
                $this->ledger->reverseSource('sale', $sale->id, $reason);
                $this->advances->releaseFrom('sale', $sale->id);
                DocPayment::where('doc_type', 'sale')->where('doc_id', $sale->id)->update(['voided_at' => now()]);
                $this->services->cancelForSale($sale->id, "Sale cancelled: {$reason}");
            }
            $sale->update(['status' => DocStatus::Cancelled->value, 'cancel_reason' => $reason, 'balance_due' => 0]);
            Audit::log('cancel', 'sale', $sale->id, null, ['reason' => $reason]);
        });
    }
}
