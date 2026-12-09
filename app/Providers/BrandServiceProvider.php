<?php

namespace App\Providers;

use App\Services\Brand;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/** Register in bootstrap/providers.php. Shares $brand with every view and adds @brandcss / @money(). */
class BrandServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        View::composer('*', fn ($view) => $view->with('brand', Brand::all()));
        Blade::directive('brandcss', fn () => '<style><?php echo \App\Services\Brand::css(); ?></style>');
        Blade::directive('money', fn ($e) => "<?php echo \\App\\Services\\Brand::money((float) ({$e})); ?>");
        config(['app.name' => Brand::get('app_name', config('app.name'))]);
    }
}
