<?php

namespace App\Http\Controllers;

use App\Services\Trade\EmiCalculator;
use App\Services\Trade\EmiDesk;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EmiController extends Controller
{
    public function __construct(private EmiDesk $emi) {}

    /** Shown on the sale / purchase screen before saving: schedule + total interest. */
    public function preview(Request $r)
    {
        $this->authorize('emi.view');
        $v = $r->validate(['principal' => 'required|numeric|gt:0', 'installments' => 'required|integer|between:2,120', 'annual_rate' => 'required|numeric|between:0,100',
            'type' => 'required|in:flat,reducing', 'interval_months' => 'nullable|integer|between:1,12', 'first_due' => 'required|date']);
        try {
            return EmiCalculator::schedule($v['principal'], $v['installments'], $v['annual_rate'], $v['type'], $v['interval_months'] ?? 1, $v['first_due']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function index(Request $r)
    {
        $this->authorize('emi.view');
        return DB::table('emi_plans')->where('business_id', $r->user()->business_id)
            ->when($r->doc_type, fn ($q) => $q->where('doc_type', $r->doc_type))->when($r->status, fn ($q) => $q->where('status', $r->status))
            ->latest('id')->paginate(30);
    }

    public function show(int $plan)
    {
        $this->authorize('emi.view');
        $p = DB::table('emi_plans')->where('business_id', auth()->user()->business_id)->where('id', $plan)->first() ?? abort(404);
        return ['plan' => $p, 'installments' => DB::table('emi_installments')->where('emi_plan_id', $plan)->orderBy('no')->get()];
    }

    public function due(Request $r)
    {
        $this->authorize('emi.view');
        return $this->emi->dueList((int) $r->query('days', 7));
    }

    /** Pay an installment (full or part). Bank defaults to the one chosen when the invoice was made. */
    public function pay(Request $r, int $installment)
    {
        $this->authorize('emi.pay');
        $v = $r->validate(['amount' => 'required|numeric|gt:0', 'date' => 'required|date', 'account_id' => 'nullable|integer|exists:accounts,id', 'reference' => 'nullable|string|max:100']);
        $owns = DB::table('emi_installments as i')->join('emi_plans as p', 'p.id', '=', 'i.emi_plan_id')
            ->where('i.id', $installment)->where('p.business_id', $r->user()->business_id)->exists();
        abort_unless($owns, 404);
        try {
            $this->emi->pay($installment, $v['amount'], $v['date'], $v['account_id'] ?? null, $v['reference'] ?? null);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['ok' => true]);
    }
}
