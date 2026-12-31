<?php

// Fills the load-test database: 20 workspaces with 500 products, 1,000 customers and 300 texts each.
use App\Models\Contact;
use App\Models\ContentItem;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\Workspaces;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! str_ends_with((string) DB::connection()->getDatabaseName(), '_load')) {
    exit("Refused: the database name must end with _load.\n");
}
$password = bcrypt('load-test-1');
$now = now();
foreach (range(1, 20) as $n) {
    $user = new User(['name' => "Load {$n}", 'email' => "load{$n}@example.com"]);
    $user->setRawAttributes($user->getAttributes() + ['password' => $password, 'email_verified_at' => $now])->save();
    $tenant = app(Workspaces::class)->create($user, "Load {$n}");
    app(TenantContext::class)->run($tenant, function () use ($tenant, $now) {
        $store = Store::create(['platform' => 'csv', 'name' => 'S']);
        $base = ['tenant_id' => $tenant->id, 'created_at' => $now, 'updated_at' => $now];
        $rows = fn (int $count, Closure $row) => array_chunk(array_map(fn ($i) => $base + $row($i), range(1, $count)), 250);
        foreach ($rows(500, fn ($i) => ['store_id' => $store->id, 'external_id' => $i, 'title' => "Product {$i}", 'description' => str_repeat('Soft cotton. ', 20), 'price' => 100 + $i, 'score' => $i % 100, 'images' => '[]', 'specs' => '[]']) as $part) {
            Product::insert($part);
        }
        foreach ($rows(1000, fn ($i) => ['email' => "c{$i}@example.com", 'name' => "Person {$i}", 'country' => ['India', 'Germany', 'France'][$i % 3], 'status' => $i % 2 ? 'subscribed' : 'no_consent', 'orders' => $i % 4]) as $part) {
            Contact::insert($part);
        }
        foreach ($rows(300, fn ($i) => ['type' => 'social_caption', 'title' => "Post {$i}", 'body' => 'Text', 'status' => 'draft', 'meta' => '{}']) as $part) {
            ContentItem::insert($part);
        }
    });
}
echo "Ready\n";
