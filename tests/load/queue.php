<?php

// How many small workspace jobs one background worker finishes in a second.
use App\Jobs\TenantJob;
use App\Models\Product;
use App\Models\Tenant;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! str_ends_with((string) DB::connection()->getDatabaseName(), '_load')) {
    exit("Refused: the database name must end with _load.\n");
}
class LoadJob extends TenantJob
{
    protected function process(): void
    {
        Product::where('id', '>', $this->recordId)->orderBy('id')->first()?->update(['sku' => uniqid()]);
    }
}
$jobs = 1000;
$tenants = Tenant::pluck('id')->all();
$at = microtime(true);
foreach (range(1, $jobs) as $i) {
    LoadJob::dispatch($i, $tenants[$i % count($tenants)])->onConnection('database')->onQueue('load');
}
printf("Queued %d jobs in %.1f s\n", $jobs, microtime(true) - $at);
$at = microtime(true);
Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'load', '--stop-when-empty' => true, '--quiet' => true]);
$time = microtime(true) - $at;
printf("One worker: %.0f jobs a second, %d failed, %d left\n", $jobs / $time, DB::table('failed_jobs')->count(), DB::table('jobs')->where('queue', 'load')->count());
