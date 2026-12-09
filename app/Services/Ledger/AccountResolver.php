<?php

namespace App\Services\Ledger;

use App\Enums\MapKey;
use App\Models\Account;
use App\Support\BusinessContext;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Looks up the account behind a logical role. Per business, cached per request. */
class AccountResolver
{
    private array $memo = [];

    public function for(MapKey $key): int
    {
        $biz = BusinessContext::requireBusinessId();
        return $this->memo[$biz][$key->value] ??= (int) (DB::table('account_mappings')
            ->where('business_id', $biz)->where('map_key', $key->value)->value('account_id') ?? $this->create($biz, $key->value));
    }

    private function create(int $biz, string $key): int
    {
        [$name, $type] = MapKey::defaults()[$key] ?? throw new DomainException("Account mapping '{$key}' is not configured.");
        $group = DB::table('account_groups')->where('business_id', $biz)->where('type', $type)->value('id')
            ?? DB::table('account_groups')->insertGetId(['business_id' => $biz, 'name' => ucfirst($type), 'type' => $type, 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('accounts')->insertGetId(['business_id' => $biz, 'group_id' => $group, 'name' => $name, 'type' => $type,
            'is_cash_or_bank' => $key === 'cash_in_hand', 'is_system' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('account_mappings')->insert(['business_id' => $biz, 'map_key' => $key, 'account_id' => $id]);
        return $id;
    }

    /** Create the default chart for a business and map every role (used by the seeder / business onboarding). */
    public function bootstrap(int $businessId): void
    {
        foreach (MapKey::defaults() as $key => [$name, $type]) {
            $group = DB::table('account_groups')->where('business_id', $businessId)->where('type', $type)->value('id')
                ?? DB::table('account_groups')->insertGetId(['business_id' => $businessId, 'name' => ucfirst($type), 'type' => $type,
                    'created_at' => now(), 'updated_at' => now()]);
            $accountId = DB::table('accounts')->insertGetId(['business_id' => $businessId, 'group_id' => $group, 'name' => $name, 'type' => $type,
                'is_cash_or_bank' => $key === 'cash_in_hand', 'is_system' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('account_mappings')->insert(['business_id' => $businessId, 'map_key' => $key, 'account_id' => $accountId]);
        }
        $this->memo = [];
    }
}
