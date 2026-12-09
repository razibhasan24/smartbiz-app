<?php

namespace Tests\Feature;

use App\Enums\MovementKind;
use App\Models\{Account, Branch, Business, Customer, Product, Supplier, Unit, User, Variation, Warehouse};
use App\Services\Ledger\{AccountResolver, Ledger, VoucherDesk};
use App\Services\Reports\Books;
use App\Services\Stock\StockEngine;
use App\Services\Trade\{AdvanceDesk, OpeningStockDesk, PosCheckout, PurchaseDesk, ReturnDesk, StockDocs};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BooksAndReturnsTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $biz = Business::create(['name' => 'Demo']);
        $branch = Branch::create(['business_id' => $biz->id, 'name' => 'Main', 'code' => 'M']);
        $this->actingAs(User::factory()->create(['business_id' => $biz->id, 'branch_id' => $branch->id]));
        app(AccountResolver::class)->bootstrap($biz->id);
        $wh = Warehouse::create(['branch_id' => $branch->id, 'name' => 'WH']);
        $wh2 = Warehouse::create(['branch_id' => $branch->id, 'name' => 'WH2']);
        $p = Product::create(['unit_id' => Unit::create(['name' => 'Piece', 'short_name' => 'pc'])->id, 'name' => 'Item']);
        $v = Variation::create(['product_id' => $p->id, 'sku' => 'S1', 'retail_price' => 100]);
        return [$branch, $wh, $wh2, $v, Account::where('name', 'Cash in Hand')->first()];
    }

    private function assertBooksBalanced(): void
    {
        $tb = app(Books::class)->trialBalance();
        $this->assertEquals($tb['debit'], $tb['credit']);
    }

    public function test_opening_stock_posts_once_and_balances(): void
    {
        [$b, $wh, , $v] = $this->world();
        $desk = app(OpeningStockDesk::class);
        $doc = $desk->draft($wh->id, '2026-01-01', [['variation_id' => $v->id, 'qty' => 5, 'unit_cost' => 40]]);
        $desk->approve($doc);
        $this->assertEquals(200.0, app(Books::class)->stockValuation()->sum('value'));
        $this->assertEquals(0.0, app(Books::class)->inventoryControl());
        $this->expectException(\DomainException::class);
        $desk->approve($doc->fresh());
    }

    public function test_purchase_with_partial_payment_and_return(): void
    {
        [$b, $wh, , $v, $cash] = $this->world();
        $sup = Supplier::create(['name' => 'S']);
        app(AdvanceDesk::class)->receive('supplier', $sup->id, 50, $cash->id, 'cash', today());
        $desk = app(PurchaseDesk::class);
        $p = $desk->create(['branch_id' => $b->id, 'warehouse_id' => $wh->id, 'supplier_id' => $sup->id, 'doc_date' => today(),
            'payments' => [], 'use_advance' => 50], [['variation_id' => $v->id, 'qty' => 10, 'unit_price' => 20]]);
        $this->assertEquals(150, $p->balance_due);
        $this->assertEquals(10, app(StockEngine::class)->onHand($v->id));
        app(ReturnDesk::class)->purchaseReturn($p, [['line_id' => $p->lines()->first()->id, 'qty' => 2]], 'damaged');
        $this->assertEquals(8, app(StockEngine::class)->onHand($v->id));
        $this->assertEquals(0.0, app(Books::class)->inventoryControl());
        $this->assertBooksBalanced();
    }

    public function test_sale_return_after_full_payment_goes_to_customer_advance(): void
    {
        [$b, $wh, , $v, $cash] = $this->world();
        app(StockEngine::class)->receive($wh->id, $v->id, 10, 60, MovementKind::Opening, today(), 'opening_stock', 99);
        $cust = Customer::create(['name' => 'C']);
        $sale = app(PosCheckout::class)->checkout(['branch_id' => $b->id, 'warehouse_id' => $wh->id, 'customer_id' => $cust->id,
            'payments' => [['account' => $cash->id, 'method' => 'cash', 'amount' => 300]], 'lines' => [['variation_id' => $v->id, 'qty' => 3, 'unit_price' => 100]]]);
        app(ReturnDesk::class)->saleReturn($sale, [['line_id' => $sale->lines()->first()->id, 'qty' => 1]], 'wrong item');
        $this->assertEquals(8, app(StockEngine::class)->onHand($v->id));
        $this->assertEquals(100.0, app(\App\Services\Trade\Settlement::class)->advanceBalance('customer', $cust->id));
        $this->assertBooksBalanced();
    }

    public function test_customer_advance_is_liability_then_adjusts_sale(): void
    {
        [$b, $wh, , $v, $cash] = $this->world();
        app(StockEngine::class)->receive($wh->id, $v->id, 10, 60, MovementKind::Opening, today(), 'opening_stock', 99);
        $cust = Customer::create(['name' => 'C']);
        app(AdvanceDesk::class)->receive('customer', $cust->id, 500, $cash->id, 'cash', today());
        $adv = Account::where('name', 'Customer Advances')->first();
        $this->assertEquals(-500.0, app(Ledger::class)->balance($adv->id));   // credit balance = liability
        $sale = app(PosCheckout::class)->checkout(['branch_id' => $b->id, 'warehouse_id' => $wh->id, 'customer_id' => $cust->id,
            'use_advance' => 200, 'lines' => [['variation_id' => $v->id, 'qty' => 3, 'unit_price' => 100]]]);
        $this->assertEquals(100, $sale->balance_due);
        $this->assertEquals(-300.0, app(Ledger::class)->balance($adv->id));
        $this->assertBooksBalanced();
    }

    public function test_voucher_reversal_and_immutability(): void
    {
        [, , , , $cash] = $this->world();
        $exp = Account::where('name', 'Operating Expenses')->first();
        $e = app(VoucherDesk::class)->payment($cash->id, $exp->id, 75, today(), 'rent');
        $this->assertEquals(75.0, app(Ledger::class)->balance($exp->id));
        app(VoucherDesk::class)->reverse($e, 'wrong entry');
        $this->assertEquals(0.0, app(Ledger::class)->balance($exp->id));
        $this->expectException(\LogicException::class);
        $e->fresh()->update(['total' => 1]);
    }

    public function test_unbalanced_journal_rejected(): void
    {
        [, , , , $cash] = $this->world();
        $this->expectException(\DomainException::class);
        app(VoucherDesk::class)->journal([['account' => $cash->id, 'dr' => 10], ['account' => $cash->id, 'cr' => 9]], today());
    }

    public function test_damage_and_transfer_keep_inventory_control_at_zero(): void
    {
        [$b, $wh, $wh2, $v] = $this->world();
        app(StockEngine::class)->receive($wh->id, $v->id, 10, 50, MovementKind::Opening, today(), 'opening_stock', 98);
        app(Ledger::class)->post('opening_stock', 98, 'main', today(), [
            ['account' => app(AccountResolver::class)->for(\App\Enums\MapKey::Inventory), 'dr' => 500],
            ['account' => app(AccountResolver::class)->for(\App\Enums\MapKey::OpeningEquity), 'cr' => 500]]);
        $docs = app(StockDocs::class);
        $docs->transfer($wh->id, $wh2->id, [['variation_id' => $v->id, 'qty' => 4]], today());
        $docs->adjust($wh->id, 'damage', [['variation_id' => $v->id, 'qty_change' => -2]], 'broken', today());
        $this->assertEquals(0.0, app(Books::class)->inventoryControl());
        $this->assertBooksBalanced();
    }
}
