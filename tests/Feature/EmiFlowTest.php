<?php

namespace Tests\Feature;

use App\Enums\MovementKind;
use App\Models\{Account, Branch, Business, Customer, Product, Supplier, Unit, User, Variation, Warehouse};
use App\Services\Ledger\{AccountResolver, Ledger};
use App\Services\Reports\Books;
use App\Services\Stock\StockEngine;
use App\Services\Trade\{EmiDesk, PosCheckout, PurchaseDesk};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmiFlowTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $biz = Business::create(['name' => 'Demo']);
        $branch = Branch::create(['business_id' => $biz->id, 'name' => 'Main', 'code' => 'M']);
        $this->actingAs(User::factory()->create(['business_id' => $biz->id, 'branch_id' => $branch->id]));
        app(AccountResolver::class)->bootstrap($biz->id);
        $wh = Warehouse::create(['branch_id' => $branch->id, 'name' => 'WH']);
        $p = Product::create(['unit_id' => Unit::create(['name' => 'Piece', 'short_name' => 'pc'])->id, 'name' => 'TV']);
        $v = Variation::create(['product_id' => $p->id, 'sku' => 'TV1', 'retail_price' => 1200]);
        $cash = Account::where('name', 'Cash in Hand')->first();
        $bank = Account::create(['group_id' => $cash->group_id, 'name' => 'City Bank', 'type' => 'asset', 'is_cash_or_bank' => true]);
        return [$branch, $wh, $v, $cash, $bank];
    }

    private function emi(int $bank): array
    {
        return ['enabled' => true, 'installments' => 4, 'annual_rate' => 12, 'type' => 'flat', 'interval_months' => 1,
            'first_due' => today()->addMonth()->toDateString(), 'bank_account_id' => $bank];
    }

    public function test_sale_on_emi_recognises_interest_as_installments_are_paid(): void
    {
        [$b, $wh, $v, $cash, $bank] = $this->world();
        app(StockEngine::class)->receive($wh->id, $v->id, 5, 800, MovementKind::Opening, today(), 'opening_stock', 1);
        $cust = Customer::create(['name' => 'C']);
        $sale = app(PosCheckout::class)->checkout(['branch_id' => $b->id, 'warehouse_id' => $wh->id, 'customer_id' => $cust->id,
            'payments' => [['account' => $cash->id, 'method' => 'cash', 'amount' => 200]], 'emi' => $this->emi($bank->id),
            'lines' => [['variation_id' => $v->id, 'qty' => 1, 'unit_price' => 1200]]]);

        $plan = DB::table('emi_plans')->where('doc_id', $sale->id)->first();
        $this->assertEquals(1000, $plan->principal);                 // 1200 - 200 down payment
        $this->assertEquals(40, $plan->total_interest);              // 1000 * 12% * 4/12
        $this->assertEquals(1040, $plan->total_payable);
        $this->assertEquals($bank->id, $plan->bank_account_id);

        $unearned = Account::where('name', 'Unearned EMI Interest')->first();
        $this->assertEquals(-40.0, app(Ledger::class)->balance($unearned->id));     // liability until collected

        $first = DB::table('emi_installments')->where('emi_plan_id', $plan->id)->where('no', 1)->first();
        app(EmiDesk::class)->pay($first->id, $first->amount, today());
        $income = Account::where('name', 'EMI Interest Income')->first();
        $this->assertEquals(-10.0, app(Ledger::class)->balance($income->id));
        $this->assertEquals(260.0, app(Ledger::class)->balance($bank->id));          // 250 principal + 10 interest
        $this->assertEquals(750, $sale->fresh()->balance_due);
        $tb = app(Books::class)->trialBalance();
        $this->assertEquals($tb['debit'], $tb['credit']);
    }

    public function test_installments_must_be_paid_in_order_and_paid_sale_cannot_be_cancelled(): void
    {
        [$b, $wh, $v, $cash, $bank] = $this->world();
        app(StockEngine::class)->receive($wh->id, $v->id, 5, 800, MovementKind::Opening, today(), 'opening_stock', 1);
        $cust = Customer::create(['name' => 'C']);
        $sale = app(PosCheckout::class)->checkout(['branch_id' => $b->id, 'warehouse_id' => $wh->id, 'customer_id' => $cust->id, 'emi' => $this->emi($bank->id),
            'lines' => [['variation_id' => $v->id, 'qty' => 1, 'unit_price' => 1200]]]);
        $plan = DB::table('emi_plans')->where('doc_id', $sale->id)->first();
        $ins = DB::table('emi_installments')->where('emi_plan_id', $plan->id)->orderBy('no')->get();
        try {
            app(EmiDesk::class)->pay($ins[1]->id, $ins[1]->amount, today());
            $this->fail('Out-of-order payment must be rejected');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('earlier', $e->getMessage());
        }
        app(EmiDesk::class)->pay($ins[0]->id, $ins[0]->amount, today());
        $this->expectException(\DomainException::class);
        app(PosCheckout::class)->cancel($sale, 'oops');
    }

    public function test_cancel_before_any_payment_reverses_interest_entry(): void
    {
        [$b, $wh, $v, $cash, $bank] = $this->world();
        app(StockEngine::class)->receive($wh->id, $v->id, 5, 800, MovementKind::Opening, today(), 'opening_stock', 1);
        $cust = Customer::create(['name' => 'C']);
        $pos = app(PosCheckout::class);
        $sale = $pos->checkout(['branch_id' => $b->id, 'warehouse_id' => $wh->id, 'customer_id' => $cust->id, 'emi' => $this->emi($bank->id),
            'lines' => [['variation_id' => $v->id, 'qty' => 1, 'unit_price' => 1200]]]);
        $pos->cancel($sale, 'customer changed mind');
        $this->assertEquals(0.0, app(Ledger::class)->balance(Account::where('name', 'Unearned EMI Interest')->first()->id));
        $this->assertEquals('cancelled', DB::table('emi_plans')->where('doc_id', $sale->id)->value('status'));
    }

    public function test_emi_needs_a_due_and_a_customer(): void
    {
        [$b, $wh, $v, $cash, $bank] = $this->world();
        $this->expectException(\DomainException::class);
        app(PosCheckout::class)->checkout(['branch_id' => $b->id, 'warehouse_id' => $wh->id, 'emi' => $this->emi($bank->id),
            'payments' => [['account' => $cash->id, 'method' => 'cash', 'amount' => 1200]],
            'lines' => [['variation_id' => $v->id, 'qty' => 1, 'unit_price' => 1200]]]);
    }

    public function test_purchase_on_emi_books_interest_expense_per_installment(): void
    {
        [$b, $wh, $v, $cash, $bank] = $this->world();
        $sup = Supplier::create(['name' => 'S']);
        $p = app(PurchaseDesk::class)->create(['branch_id' => $b->id, 'warehouse_id' => $wh->id, 'supplier_id' => $sup->id, 'doc_date' => today(),
            'payments' => [], 'emi' => $this->emi($bank->id)], [['variation_id' => $v->id, 'qty' => 1, 'unit_price' => 1000]]);
        $plan = DB::table('emi_plans')->where('doc_id', $p->id)->where('doc_type', 'purchase')->first();
        $this->assertEquals(1000, $plan->principal);
        $this->assertEquals(40, $plan->total_interest);
        $first = DB::table('emi_installments')->where('emi_plan_id', $plan->id)->where('no', 1)->first();
        app(EmiDesk::class)->pay($first->id, $first->amount, today());
        $this->assertEquals(10.0, app(Ledger::class)->balance(Account::where('name', 'EMI Interest Expense')->first()->id));
        $this->assertEquals(-260.0, app(Ledger::class)->balance($bank->id));
        $this->assertEquals(750, $p->fresh()->balance_due);
        $tb = app(Books::class)->trialBalance();
        $this->assertEquals($tb['debit'], $tb['credit']);
    }
}
