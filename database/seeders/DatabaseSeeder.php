<?php

namespace Database\Seeders;

use App\Agent\Agent;
use App\Catalog\Catalog;
use App\Leads\Leads;
use App\Models\Admin;
use App\Models\Icp;
use App\Models\Store;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\Workspaces;
use Illuminate\Database\Seeder;

/** Sample accounts for local development only. All names and addresses are made up. */
class DatabaseSeeder extends Seeder
{
    public function run(Workspaces $workspaces, TenantContext $context): void
    {
        if (! app()->environment('local', 'testing') || User::where('email', 'demo@growvia-pilot.test')->exists()) {
            $this->command?->warn('Sample data skipped: not a local environment, or it already exists.');

            return;
        }
        Admin::firstOrCreate(['email' => 'admin@growvia-pilot.test'], ['name' => 'Super admin', 'password' => 'admin12345']);
        $user = User::create(['name' => 'Demo Owner', 'email' => 'demo@growvia-pilot.test', 'password' => 'demo1234']);
        $user->markEmailAsVerified();
        $tenant = $workspaces->create($user, 'Demo Textiles');

        // The agent's own steps run at once instead of in the background, and nothing is mailed.
        config(['queue.default' => 'sync', 'mail.default' => 'array']);
        $context->run($tenant, function () {
            $this->products();
            $icp = Icp::create(['name' => 'German home stores', 'product_category' => 'Home textiles', 'keywords' => ['textile', 'home', 'cotton'], 'countries' => ['Germany'], 'business_types' => ['Interior decoration', 'Gift shops']]);
            $leads = app(Leads::class);
            $leads->add(['company' => 'Sample Home Store', 'country' => 'Germany', 'business_type' => 'Interior decoration', 'description' => 'Sells home and cotton textile goods.'], 'https://directory.example/home-store', 'manual', $icp);
            $leads->add(['company' => 'Muster Geschenke', 'country' => 'Germany', 'business_type' => 'Gift shops', 'description' => 'Gifts for the home.'], 'https://directory.example/muster-geschenke', 'manual', $icp);
            $leads->add(['company' => 'Sample Garden Shop', 'country' => 'France', 'business_type' => 'Garden centres'], 'https://directory.example/garden', 'manual', $icp);
            app(Agent::class)->setup(['about' => 'Cotton home textiles, block printed and woven by hand']);
        });
    }

    private function products(): void
    {
        $store = Store::create(['platform' => 'csv', 'name' => 'Sample catalogue', 'currency' => 'INR', 'status' => 'connected', 'last_synced_at' => now()]);
        $long = 'Woven from soft cotton with a fine texture. Machine washable at low temperature. The colour comes from low-impact dyes, so small differences between pieces are normal. Folds flat for storage.';
        app(Catalog::class)->saveProducts($store, array_map(fn ($p) => array_combine(['external_id', 'sku', 'title', 'description', 'price', 'stock'], [$p[0], ...$p]) + ['specs' => [['name' => 'Material', 'value' => 'Cotton']]], [
            ['T-01', 'Block print cotton table runner', $long, 899, 24], ['T-02', 'Cushion cover', '', 349, 3], ['T-03', 'Handloom cotton throw blanket, indigo', $long, 1899, 12],
            ['T-04', 'Napkins', 'Set of six.', 499, 40], ['T-05', 'Striped kitchen towel set of three', $long, 449, 0], ['T-06', 'Table cloth', 'Cotton table cloth.', 1299, 15],
        ]), quiet: true);
    }
}
