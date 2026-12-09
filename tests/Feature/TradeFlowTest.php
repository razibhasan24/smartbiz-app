<?php

namespace Tests\Feature;

use App\Models\{Account, Business, Branch, Customer, Product, Sale, Unit, User, Variation, Warehouse};
use App\Services\Care\ServiceProvisioner;
use App\Services\Ledger\AccountResolver;
use App\Services\Ledger\Ledger;
use App\Services\Stock\StockEngine;
use App\Services\Trade\PosCheckout;
use App\Enums\MovementKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TradeFlowTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $biz = Business::create(['name' => 'Demo']);
        $branch = Branch::create(['business_id' => $biz->id, 'name' => 'Main', 'code' => 'M']);
        $user = User::factory()->create(['business_id' => $biz->id, 'branch_id' => $branch->id]);
        $this->actingAs($user);
        app(AccountResolver::class)->bootstrap($biz->id);
        $wh = Warehouse::create(['branch_id' => $branch->id, 'name' => 'WH']);
        $unit = Unit::create(['name' => 'Piece', 'short_name' => 'pc']);
        $p = Product::create(['unit_id' => $unit->id, 'name' => 'Laptop']);
        $v = Variation::create(['product_id' => $p->id, 'sku' => 'LP-1', 'retail_price' => 1000]);
        app(StockEngine::class)->receive($wh->id, $v->id, 10, 600, MovementKind::Opening, today(), 'opening_stock', 1);
        $cash = Account::where('name', 'Cash in Hand')->first();
        return [$branch, $wh, $v, $cash, $user];
    }

    public function test_sale_with_service_posts_balanced_books_and_moves_stock(): void
    {
        [$branch, $wh, $v, $cash] = $this->world();
        $sale = app(PosCheckout::class)->checkout([
            'branch_id' => $branch->id, 'warehouse_id' => $wh->id, 'doc_date' => '2026-11-25', 'client_uuid' => 'b3a1c9f2-0000-4000-8000-000000000001',
            'payments' => [['account' => $cash->id, 'method' => 'cash', 'amount' => 1000]],
            'lines' => [['variation_id' => $v->id, 'qty' => 1, 'unit_price' => 1000,
                'service' => ['required' => true, 'starts_on' => '2026-11-25', 'duration' => 365, 'unit' => 'days']]],
        ]);
        $this->assertSame('approved', $sale->status->value);
        $this->assertEquals(0, $sale->balance_due);
        $this->assertEquals(9, app(StockEngine::class)->onHand($v->id, $wh->id));
        $this->assertEquals(600, $sale->cost_total);
        $this->assertDatabaseHas('services', ['sale_id' => $sale->id, 'expires_on' => '2027-11-25']);
        $this->assertEquals(0.0, round(\DB::table('journal_lines')->sum('debit') - \DB::table('journal_lines')->sum('credit'), 2));
    }

    public function test_no_service_record_when_not_required(): void
    {
        [$branch, $wh, $v, $cash] = $this->world();
        app(PosCheckout::class)->checkout(['branch_id' => $branch->id, 'warehouse_id' => $wh->id,
            'payments' => [['account' => $cash->id, 'method' => 'cash', 'amount' => 1000]],
            'lines' => [['variation_id' => $v->id, 'qty' => 1, 'unit_price' => 1000, 'service' => ['required' => false]]]]);
        $this->assertDatabaseCount('services', 0);
    }

    public function test_offline_replay_does_not_duplicate(): void
    {
        [$branch, $wh, $v, $cash] = $this->world();
        $cart = ['branch_id' => $branch->id, 'warehouse_id' => $wh->id, 'client_uuid' => 'b3a1c9f2-0000-4000-8000-000000000002',
            'payments' => [['account' => $cash->id, 'method' => 'cash', 'amount' => 1000]],
            'lines' => [['variation_id' => $v->id, 'qty' => 1, 'unit_price' => 1000]]];
        $a = app(PosCheckout::class)->checkout($cart);
        $b = app(PosCheckout::class)->checkout($cart);
        $this->assertSame($a->id, $b->id);
        $this->assertEquals(9, app(StockEngine::class)->onHand($v->id));
    }

    public function test_cancel_restores_stock_and_nets_books_to_zero(): void
    {
        [$branch, $wh, $v, $cash] = $this->world();
        $pos = app(PosCheckout::class);
        $sale = $pos->checkout(['branch_id' => $branch->id, 'warehouse_id' => $wh->id,
            'payments' => [['account' => $cash->id, 'method' => 'cash', 'amount' => 1000]],
            'lines' => [['variation_id' => $v->id, 'qty' => 1, 'unit_price' => 1000]]]);
        $pos->cancel($sale, 'test');
        $this->assertEquals(10, app(StockEngine::class)->onHand($v->id));
        $this->assertEquals(0.0, app(Ledger::class)->balance($cash->id));
    }

    public function test_oversell_is_blocked(): void
    {
        [$branch, $wh, $v] = $this->world();
        $this->expectException(\DomainException::class);
        app(PosCheckout::class)->checkout(['branch_id' => $branch->id, 'warehouse_id' => $wh->id, 'customer_id' => Customer::create(['name' => 'C'])->id,
            'lines' => [['variation_id' => $v->id, 'qty' => 11, 'unit_price' => 1000]]]);
    }
}
