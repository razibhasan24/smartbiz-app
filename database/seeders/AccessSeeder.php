<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class AccessSeeder extends Seeder
{
    private const MODULES = [
        'product' => ['view', 'create', 'edit', 'delete'],
        'sales' => ['view', 'create', 'edit', 'approve', 'cancel', 'return'],
        'purchase' => ['view', 'create', 'approve', 'cancel', 'return'],
        'stock' => ['view', 'adjust', 'transfer', 'opening'],
        'advance' => ['view', 'create', 'refund'],
        'accounts' => ['view'], 'voucher' => ['post', 'reverse'],
        'emi' => ['view', 'pay'], 'service' => ['manage'], 'reports' => ['view'], 'audit' => ['view'], 'settings' => ['manage'],
    ];

    private const ROLES = [
        'Business Owner' => '*',
        'Branch Manager' => ['emi.*', 'product.*', 'sales.*', 'purchase.*', 'stock.*', 'advance.*', 'service.*', 'reports.view'],
        'Accountant' => ['emi.*', 'accounts.view', 'voucher.*', 'reports.view', 'audit.view', 'advance.view'],
        'Cashier' => ['sales.view', 'sales.create', 'advance.view', 'advance.create', 'emi.view', 'emi.pay'],
        'Store Manager' => ['stock.*', 'product.view', 'purchase.view'],
        'Inventory Manager' => ['stock.*', 'product.*'],
        'Sales Executive' => ['sales.view', 'sales.create', 'sales.return', 'product.view'],
        'Purchase Manager' => ['purchase.*', 'product.view', 'advance.view', 'advance.create'],
        'Service Manager' => ['service.manage', 'sales.view'],
    ];

    public function run(): void
    {
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        $all = [];
        foreach (self::MODULES as $module => $actions) {
            foreach ($actions as $a) {
                $all[] = Permission::findOrCreate("{$module}.{$a}")->name;
            }
        }
        Role::findOrCreate('Super Admin')->syncPermissions($all);
        foreach (self::ROLES as $role => $grants) {
            $names = $grants === '*' ? $all : collect($all)->filter(fn ($p) => collect($grants)->contains(
                fn ($g) => $g === $p || (str_ends_with($g, '.*') && str_starts_with($p, substr($g, 0, -1)))))->all();
            Role::findOrCreate($role)->syncPermissions($names);
        }
    }
}
