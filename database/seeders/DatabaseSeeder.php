<?php

namespace Database\Seeders;

use App\Models\{Branch, Business, Unit, User, Warehouse};
use App\Services\Ledger\AccountResolver;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(AccessSeeder::class);
        $biz = Business::firstOrCreate(['name' => 'Demo Business']);
        $branch = Branch::firstOrCreate(['business_id' => $biz->id, 'code' => 'MAIN'], ['name' => 'Main Branch']);
        Warehouse::firstOrCreate(['business_id' => $biz->id, 'branch_id' => $branch->id, 'name' => 'Main Warehouse']);
        Unit::firstOrCreate(['business_id' => $biz->id, 'short_name' => 'pc'], ['name' => 'Piece']);
        if (!DB::table('account_mappings')->where('business_id', $biz->id)->exists()) {
            app(AccountResolver::class)->bootstrap($biz->id);
            // a bank account for non-cash receipts
            $grp = DB::table('account_groups')->where('business_id', $biz->id)->where('type', 'asset')->value('id');
            DB::table('accounts')->insert(['business_id' => $biz->id, 'group_id' => $grp, 'name' => 'Main Bank', 'type' => 'asset', 'is_cash_or_bank' => true,
                'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([
            'sale_invoice' => 'Dear {customer}, invoice {doc_no} total {amount}, due {due}. Thank you.',
            'payment_receipt' => 'Dear {customer}, we received {amount} against {doc_no}. Thank you.',
            'due_reminder' => 'Dear {customer}, your outstanding balance is {due}. Please pay soon.',
            'service_expiry' => 'Dear {customer}, your service ({serial}) expires on {date}. Contact us to renew.',
            'emi_reminder' => 'Dear {customer}, EMI installment {amount} for {doc_no} is due on {date}. Thank you.',
            'purchase_payment' => 'Payment of {amount} made against {doc_no}.',
        ] as $event => $body) {
            DB::table('sms_templates')->updateOrInsert(['business_id' => $biz->id, 'event' => $event], ['body' => $body]);
        }
        DB::table('settings')->updateOrInsert(['business_id' => $biz->id, 'key' => 'stock.allow_negative'], ['value' => '0']);
        $admin = User::firstOrCreate(['email' => 'owner@example.com'], ['name' => 'Owner', 'password' => bcrypt('change-me-now'),
            'business_id' => $biz->id, 'branch_id' => $branch->id]);
        $admin->assignRole('Business Owner');
    }
}
