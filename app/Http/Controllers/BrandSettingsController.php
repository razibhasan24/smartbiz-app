<?php

namespace App\Http\Controllers;

use App\Services\Brand;
use App\Services\Trade\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BrandSettingsController extends Controller
{
    public function edit()
    {
        $this->authorize('settings.manage');
        return view('settings.brand', ['values' => Brand::all()]);
    }

    public function update(Request $r)
    {
        $this->authorize('settings.manage');
        $v = $r->validate(Brand::rules());
        $old = Brand::all();
        if ($r->hasFile('logo')) {
            $v['logo_path'] = $r->file('logo')->store('brand', 'public');
        }
        unset($v['logo']);
        Brand::save(array_filter($v, fn ($x) => $x !== null));
        DB::table('businesses')->where('id', $r->user()->business_id)->update(['name' => $v['app_name'], 'currency' => $v['currency_code'] ?? $old['currency_code']]);
        Audit::log('update', 'settings', null, $old, Brand::all());
        return $r->expectsJson() ? response()->json(Brand::all()) : back()->with('ok', 'Settings saved');
    }

    public function reset(Request $r)
    {
        $this->authorize('settings.manage');
        DB::table('settings')->where('business_id', $r->user()->business_id)->where('key', 'like', 'brand.%')->delete();
        \Illuminate\Support\Facades\Cache::forget('brand.' . $r->user()->business_id);
        return back()->with('ok', 'Defaults restored');
    }
}
