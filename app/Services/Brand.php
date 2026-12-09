<?php

namespace App\Services;

use App\Support\BusinessContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Per-business branding & configuration (name, colors, logo, currency, receipt text...).
 * Stored in `settings` under the "brand." prefix, cached, and exposed to every view as $brand.
 */
class Brand
{
    public const DEFAULTS = [
        'app_name' => 'SmartBiz', 'tagline' => '', 'logo_path' => '',
        'primary' => '#0d6efd', 'secondary' => '#6c757d', 'accent' => '#198754', 'sidebar_bg' => '#212529',
        'body_bg' => '#f8f9fa', 'text' => '#212529', 'font' => 'system-ui, sans-serif', 'radius' => '0.375rem',
        'currency_symbol' => '৳', 'currency_code' => 'BDT', 'decimals' => '2', 'date_format' => 'd-m-Y',
        'receipt_footer' => 'Thank you', 'invoice_prefix_sale' => 'INV', 'invoice_prefix_purchase' => 'PUR',
    ];

    private const COLOR_KEYS = ['primary', 'secondary', 'accent', 'sidebar_bg', 'body_bg', 'text'];

    public static function all(?int $businessId = null): array
    {
        $biz = $businessId ?? BusinessContext::businessId();
        if (!$biz) {
            return self::DEFAULTS;
        }
        return Cache::remember("brand.{$biz}", 600, function () use ($biz) {
            $rows = DB::table('settings')->where('business_id', $biz)->where('key', 'like', 'brand.%')->pluck('value', 'key');
            $out = self::DEFAULTS;
            foreach ($rows as $k => $v) {
                $out[substr($k, 6)] = $v;
            }
            return $out;
        });
    }

    public static function get(string $key, $default = null)
    {
        return self::all()[$key] ?? $default;
    }

    public static function save(array $values, ?int $businessId = null): void
    {
        $biz = $businessId ?? BusinessContext::requireBusinessId();
        foreach (array_intersect_key($values, self::DEFAULTS) as $k => $v) {
            DB::table('settings')->updateOrInsert(['business_id' => $biz, 'key' => "brand.{$k}"], ['value' => (string) $v]);
        }
        Cache::forget("brand.{$biz}");
    }

    public static function rules(): array
    {
        $color = ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'];
        return [
            'app_name' => ['required', 'string', 'max:60'], 'tagline' => ['nullable', 'string', 'max:120'],
            'primary' => $color, 'secondary' => $color, 'accent' => $color, 'sidebar_bg' => $color, 'body_bg' => $color, 'text' => $color,
            'font' => ['nullable', 'string', 'max:120', 'regex:/^[\w\s,\'"-]+$/'], 'radius' => ['nullable', 'regex:/^\d+(\.\d+)?(rem|px)$/'],
            'currency_symbol' => ['nullable', 'string', 'max:6'], 'currency_code' => ['nullable', 'string', 'max:8'],
            'decimals' => ['nullable', 'in:0,1,2,3,4'], 'date_format' => ['nullable', 'in:d-m-Y,Y-m-d,m/d/Y,d M Y'],
            'receipt_footer' => ['nullable', 'string', 'max:160'],
            'invoice_prefix_sale' => ['nullable', 'alpha_num', 'max:6'], 'invoice_prefix_purchase' => ['nullable', 'alpha_num', 'max:6'],
            'logo' => ['nullable', 'image', 'max:1024'],
        ];
    }

    /** CSS custom properties; every stylesheet/view uses var(--x) so a color change needs no code edit. */
    public static function css(): string
    {
        $b = self::all();
        $map = ['--brand-primary' => 'primary', '--brand-secondary' => 'secondary', '--brand-accent' => 'accent', '--brand-sidebar' => 'sidebar_bg',
            '--brand-bg' => 'body_bg', '--brand-text' => 'text', '--brand-font' => 'font', '--brand-radius' => 'radius'];
        $css = ':root{';
        foreach ($map as $var => $key) {
            $css .= $var . ':' . e($b[$key]) . ';';
        }
        // Bootstrap 5.3 variables follow the same palette
        $css .= '--bs-primary:' . e($b['primary']) . ';--bs-primary-rgb:' . self::rgb($b['primary']) . ';--bs-body-bg:' . e($b['body_bg']) . ';--bs-body-color:' . e($b['text']) . ';--bs-body-font-family:' . e($b['font']) . ';--bs-border-radius:' . e($b['radius']) . ';}';
        $css .= '.btn-primary{--bs-btn-bg:var(--brand-primary);--bs-btn-border-color:var(--brand-primary);--bs-btn-hover-bg:var(--brand-primary);--bs-btn-hover-border-color:var(--brand-primary);--bs-btn-active-bg:var(--brand-primary);filter:none}';
        $css .= '.btn-primary:hover{filter:brightness(.92)}.bg-success{background-color:var(--brand-accent)!important}.sidebar{background:var(--brand-sidebar)}';
        return $css;
    }

    public static function money(float $n): string
    {
        $b = self::all();
        return $b['currency_symbol'] . number_format($n, (int) $b['decimals']);
    }

    private static function rgb(string $hex): string
    {
        $h = ltrim($hex, '#');
        return hexdec(substr($h, 0, 2)) . ',' . hexdec(substr($h, 2, 2)) . ',' . hexdec(substr($h, 4, 2));
    }
}
