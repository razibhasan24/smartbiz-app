<?php

namespace App\Services\Trade;

use App\Enums\MapKey;
use App\Services\Ledger\AccountResolver;
use App\Services\Ledger\Ledger;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * EMI on the DUE part of a sale / purchase (what is left after cash, bank and advance).
 *
 * SALE plan created      : Dr Accounts Receivable (customer) total interest   Cr Unearned EMI Interest (liability)
 * SALE installment paid  : Dr Bank/Cash (amount)  Cr Accounts Receivable (amount)
 *                          Dr Unearned EMI Interest (interest part)  Cr EMI Interest Income (interest part)
 * PURCHASE plan created  : Dr Deferred EMI Interest (asset)  Cr Accounts Payable (supplier) total interest
 * PURCHASE inst. paid    : Dr Accounts Payable (amount)  Cr Bank/Cash (amount)
 *                          Dr EMI Interest Expense (interest part)  Cr Deferred EMI Interest (interest part)
 * Interest is therefore recognised only as installments are paid; the invoice's balance_due only
 * falls by the principal part, the interest lives in the plan.
 */
class EmiDesk
{
    public function __construct(private Ledger $ledger, private AccountResolver $map, private Settlement $settle) {}

    /** Preview only - nothing is saved. */
    public function preview(array $o, float $principal): array
    {
        return EmiCalculator::schedule($principal, (int) $o['installments'], (float) $o['annual_rate'], $o['type'] ?? 'flat',
            (int) ($o['interval_months'] ?? 1), $o['first_due']);
    }

    /** $o: installments, annual_rate, type, interval_months, first_due, bank_account_id */
    public function create(string $docType, $doc, string $partyType, int $partyId, array $o): ?int
    {
        $principal = round((float) $doc->balance_due, 2);
        if ($principal <= 0) {
            return null;                          // nothing due => no EMI needed
        }
        if (DB::table('emi_plans')->where('doc_type', $docType)->where('doc_id', $doc->id)->where('status', '!=', 'cancelled')->exists()) {
            throw new DomainException('This invoice already has an EMI plan.');
        }
        $s = $this->preview($o, $principal);
        return DB::transaction(function () use ($docType, $doc, $partyType, $partyId, $o, $s, $principal) {
            $planId = DB::table('emi_plans')->insertGetId([
                'business_id' => $doc->business_id, 'doc_type' => $docType, 'doc_id' => $doc->id, 'party_type' => $partyType, 'party_id' => $partyId,
                'plan_no' => Numbering::next('EMI', 'emi_plans', 'plan_no'), 'principal' => $principal, 'annual_rate' => $o['annual_rate'],
                'rate_type' => $o['type'] ?? 'flat', 'periods' => $o['installments'], 'interval_months' => $o['interval_months'] ?? 1,
                'first_due' => $o['first_due'], 'total_interest' => $s['interest'], 'total_payable' => $s['total'],
                'bank_account_id' => $o['bank_account_id'], 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('emi_installments')->insert(collect($s['rows'])->map(fn ($r) => [
                'emi_plan_id' => $planId, 'no' => $r['no'], 'due_date' => $r['due_date'], 'principal_part' => $r['principal'],
                'interest_part' => $r['interest'], 'amount' => $r['amount'], 'created_at' => now(), 'updated_at' => now()])->all());

            if ($s['interest'] > 0) {
                $party = [$partyType, $partyId];
                $lines = $docType === 'sale'
                    ? [['account' => $this->map->for(MapKey::Receivable), 'dr' => $s['interest'], 'party' => $party],
                       ['account' => $this->map->for(MapKey::UnearnedInterest), 'cr' => $s['interest']]]
                    : [['account' => $this->map->for(MapKey::DeferredInterest), 'dr' => $s['interest']],
                       ['account' => $this->map->for(MapKey::Payable), 'cr' => $s['interest'], 'party' => $party]];
                // posted under the invoice itself so cancelling the invoice reverses it
                $this->ledger->post($docType, $doc->id, 'emi_interest', $doc->doc_date, $lines, ['narration' => "EMI interest for {$doc->doc_no}"]);
            }
            Audit::log('create', 'emi_plan', $planId, null, ['doc' => $doc->doc_no, 'principal' => $principal, 'interest' => $s['interest']]);
            return $planId;
        });
    }

    /** Pay (all or part of) one installment. $accountId defaults to the bank chosen on the plan. */
    public function pay(int $installmentId, float $amount, $date, ?int $accountId = null, ?string $ref = null): void
    {
        DB::transaction(function () use ($installmentId, $amount, $date, $accountId, $ref) {
            $ins = DB::table('emi_installments')->where('id', $installmentId)->lockForUpdate()->first() ?? throw new DomainException('Installment not found.');
            $plan = DB::table('emi_plans')->where('id', $ins->emi_plan_id)->lockForUpdate()->first();
            if ($plan->status !== 'active') {
                throw new DomainException('EMI plan is not active.');
            }
            // installments are paid in order: earlier unpaid ones must be cleared first
            if (DB::table('emi_installments')->where('emi_plan_id', $plan->id)->where('no', '<', $ins->no)->where('status', '!=', 'paid')->exists()) {
                throw new DomainException('Pay the earlier installments first.');
            }
            $left = round($ins->amount - $ins->paid_principal - $ins->paid_interest, 2);
            if ($amount <= 0 || $amount > $left + 0.009) {
                throw new DomainException("Amount must be between 0.01 and {$left}.");
            }
            $amount = min($amount, $left);
            // interest part first-class share: split in the same ratio as the installment
            $interest = $amount >= $left ? round($ins->interest_part - $ins->paid_interest, 2) : round($amount * $ins->interest_part / $ins->amount, 2);
            $principal = round($amount - $interest, 2);
            $account = $accountId ?? $plan->bank_account_id;

            $payId = DB::table('emi_payments')->insertGetId(['emi_installment_id' => $ins->id, 'account_id' => $account, 'principal' => $principal,
                'interest' => $interest, 'paid_on' => $date, 'reference' => $ref, 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            $paidP = round($ins->paid_principal + $principal, 2);
            $paidI = round($ins->paid_interest + $interest, 2);
            $done = round($ins->amount - $paidP - $paidI, 2) <= 0.004;
            DB::table('emi_installments')->where('id', $ins->id)->update(['paid_principal' => $paidP, 'paid_interest' => $paidI,
                'paid_on' => $date, 'status' => $done ? 'paid' : 'partial', 'updated_at' => now()]);

            $party = [$plan->party_type, $plan->party_id];
            if ($plan->doc_type === 'sale') {
                $lines = [
                    ['account' => $account, 'dr' => $amount],
                    ['account' => $this->map->for(MapKey::Receivable), 'cr' => $amount, 'party' => $party],
                    ['account' => $this->map->for(MapKey::UnearnedInterest), 'dr' => $interest],
                    ['account' => $this->map->for(MapKey::InterestIncome), 'cr' => $interest],
                ];
                $kind = 'receipt';
            } else {
                $lines = [
                    ['account' => $this->map->for(MapKey::Payable), 'dr' => $amount, 'party' => $party],
                    ['account' => $account, 'cr' => $amount],
                    ['account' => $this->map->for(MapKey::InterestExpense), 'dr' => $interest],
                    ['account' => $this->map->for(MapKey::DeferredInterest), 'cr' => $interest],
                ];
                $kind = 'payment';
            }
            $this->ledger->post('emi_payment', $payId, 'main', $date, $lines, ['kind' => $kind, 'narration' => "EMI {$plan->plan_no} installment #{$ins->no}"]);

            // the invoice due only drops by the principal part
            $this->applyToInvoice($plan, $principal, $account, $date, $payId);
            if (!DB::table('emi_installments')->where('emi_plan_id', $plan->id)->where('status', '!=', 'paid')->exists()) {
                DB::table('emi_plans')->where('id', $plan->id)->update(['status' => 'completed', 'updated_at' => now()]);
            }
            Audit::log('payment', 'emi_plan', $plan->id, null, ['installment' => $ins->no, 'amount' => $amount]);
        });
    }

    /** Cancel a plan that has no payments yet (used when the invoice is cancelled/edited). Ledger is reversed with the invoice. */
    public function cancelFor(string $docType, int $docId): void
    {
        $plan = DB::table('emi_plans')->where('doc_type', $docType)->where('doc_id', $docId)->where('status', '!=', 'cancelled')->lockForUpdate()->first();
        if (!$plan) {
            return;
        }
        if (DB::table('emi_installments')->where('emi_plan_id', $plan->id)->where('status', '!=', 'due')->exists()) {
            throw new DomainException('Installments are already paid on this invoice; it cannot be cancelled.');
        }
        DB::table('emi_plans')->where('id', $plan->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    public function hasActivePlan(string $docType, int $docId): bool
    {
        return DB::table('emi_plans')->where('doc_type', $docType)->where('doc_id', $docId)->whereIn('status', ['active', 'completed'])->exists();
    }

    /** Overdue / upcoming installments (for dashboard and SMS reminders). */
    public function dueList(int $withinDays = 7)
    {
        return DB::table('emi_installments as i')->join('emi_plans as p', 'p.id', '=', 'i.emi_plan_id')
            ->where('p.business_id', auth()->user()->business_id)->where('p.status', 'active')->where('i.status', '!=', 'paid')
            ->where('i.due_date', '<=', today()->addDays($withinDays))->orderBy('i.due_date')
            ->select('p.plan_no', 'p.doc_type', 'p.party_type', 'p.party_id', 'i.id', 'i.no', 'i.due_date', 'i.amount',
                DB::raw('i.amount - i.paid_principal - i.paid_interest as remaining'), DB::raw('i.due_date < CURRENT_DATE as overdue'))->get();
    }

    private function applyToInvoice(object $plan, float $principal, int $account, $date, int $payId): void
    {
        $table = $plan->doc_type === 'sale' ? 'sales' : 'purchases';
        DB::table('doc_payments')->insert(['business_id' => $plan->business_id, 'doc_type' => $plan->doc_type, 'doc_id' => $plan->doc_id,
            'account_id' => $account, 'method' => 'emi', 'amount' => $principal, 'paid_on' => $date, 'reference' => "EMI-PAY-{$payId}",
            'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table($table)->where('id', $plan->doc_id)->update([
            'settled' => DB::raw("settled + {$principal}"), 'balance_due' => DB::raw("CASE WHEN balance_due - {$principal} < 0 THEN 0 ELSE balance_due - {$principal} END"), 'updated_at' => now()]);
    }
}
