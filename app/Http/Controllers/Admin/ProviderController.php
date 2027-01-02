<?php

namespace App\Http\Controllers\Admin;

use App\Ai\AiRequest;
use App\Ai\AiRouter;
use App\Ai\Catalogue as AiCatalogue;
use App\Ai\Clients\OpenAiCompatible;
use App\Ai\Clients\Schema;
use App\Ai\Prompts;
use App\Ai\ProviderFailure;
use App\Http\Controllers\Controller;
use App\Jobs\CheckAiQuality;
use App\Mail\Catalogue as MailCatalogue;
use App\Mail\FailoverTransport;
use App\Models\AdminLog;
use App\Models\ProviderCheck;
use App\Models\ServiceProvider;
use App\Pictures\Catalogue as PictureCatalogue;
use App\Pictures\PictureClient;
use App\Platform\ProviderPool;
use App\Platform\Watch;
use App\Studio\FilmCatalogue;
use App\Studio\FilmClient;
use App\Support\UserError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** The ordered AI, picture and e-mail providers. $kind is "ai", "image", "video" or "mail". */
class ProviderController extends Controller
{
    private const SERVICES = ['ai' => AiCatalogue::SERVICES, 'mail' => MailCatalogue::SERVICES, 'image' => PictureCatalogue::SERVICES, 'video' => FilmCatalogue::SERVICES];

    public function index(string $kind)
    {
        $list = ServiceProvider::where('kind', $kind)->orderBy('position')->orderBy('id')->get();
        $pool = new ProviderPool($kind);
        $usage = $pool->usage($list->modelKeys());
        $checks = $kind === 'ai' ? ProviderCheck::whereIn('id', ProviderCheck::groupBy('service_provider_id')->selectRaw('MAX(id)'))->get()->keyBy('service_provider_id')->each(fn ($c) => $c->setAttribute('outdated', $c->status === 'done' && $c->prompt_version !== Prompts::version())) : [];
        $first = $list->first(fn ($p) => $p->enabled && ! $p->resting());

        return [
            'providers' => $list->map(fn ($p) => $p->only(['id', 'driver', 'name', 'enabled', 'daily_limit', 'monthly_limit', 'minute_limit', 'monthly_budget', 'rest_reason', 'last_error', 'last_used_at']) + [
                'config' => array_diff_key($p->config, ['key' => 1, 'password' => 1]), 'resting_until' => $p->resting() ? $p->resting_until : null, 'usage' => $usage[$p->id], 'check' => $checks[$p->id] ?? null,
                'state' => ! $p->enabled ? 'off' : ($p->resting() ? 'resting' : ($p->is($first) ? 'in_use' : 'ready')),
            ]),
            'catalogue' => self::SERVICES[$kind],
            'personal_blocked' => $kind === 'ai' && Watch::personalBlocked(),
            'log' => DB::table('provider_events')->where('kind', $kind)->latest('id')->limit(15)->get(['message', 'created_at']),
        ];
    }

    /** Checks a key or login before it is saved. */
    public function test(Request $request, string $kind, AiRouter $router)
    {
        $p = $this->fill($request, $kind);

        return match ($kind) {
            'ai' => $this->testAi($p, $router), 'image' => $this->testPicture($p), 'video' => $this->testFilm($p), 'mail' => $this->testMail($p, $request->user('admin')->email),
        };
    }

    public function save(Request $request, string $kind, ?ServiceProvider $provider = null)
    {
        $this->own($kind, $provider);
        $p = $this->fill($request, $kind, $provider);
        if ($kind !== 'mail' && empty($p->config['model'])) {
            throw new UserError('Choose a model. Press Test the key to see the list.');
        }
        $p->position ??= (int) ServiceProvider::where('kind', $kind)->max('position') + 1;
        // New details deserve a fresh start.
        $p->fill(['resting_until' => null, 'rest_reason' => null, 'last_error' => null])->save();
        Watch::forget($p);
        AdminLog::record('provider.saved', $p->name, ['kind' => $kind]);

        return $this->index($kind);
    }

    /** Runs the platform's own tasks through this model and checks the answers by fixed rules. */
    public function check(string $kind, ServiceProvider $provider)
    {
        abort_unless($kind === 'ai' && $provider->kind === 'ai', 404);
        if (ProviderCheck::where('service_provider_id', $provider->id)->where('status', 'running')->where('created_at', '>', now()->subMinutes(15))->exists()) {
            throw new UserError('A check is already running.');
        }
        $check = ProviderCheck::create(['service_provider_id' => $provider->id, 'model' => $provider->config['model'] ?? null]);
        CheckAiQuality::dispatch($check->id);
        AdminLog::record('provider.checked', $provider->name);

        return $this->index($kind);
    }

    public function toggle(Request $request, string $kind, ServiceProvider $provider)
    {
        $this->own($kind, $provider);
        $on = $request->validate(['enabled' => 'required|boolean'])['enabled'];
        $provider->update(['enabled' => $on] + ($on ? ['resting_until' => null, 'rest_reason' => null] : []));
        Watch::forget($provider);
        AdminLog::record($on ? 'provider.switched_on' : 'provider.switched_off', $provider->name, ['kind' => $kind]);

        return $this->index($kind);
    }

    public function order(Request $request, string $kind)
    {
        $ids = $request->validate(['ids' => 'required|array', 'ids.*' => 'integer'])['ids'];
        DB::transaction(function () use ($ids, $kind) {
            foreach ($ids as $i => $id) {
                ServiceProvider::where('kind', $kind)->whereKey($id)->update(['position' => $i + 1]);
            }
        });
        AdminLog::record('provider.order_changed', $kind);

        return $this->index($kind);
    }

    public function destroy(string $kind, ServiceProvider $provider)
    {
        $this->own($kind, $provider);
        $provider->update(['config' => [], 'enabled' => false]);
        $provider->delete();
        AdminLog::record('provider.removed', $provider->name, ['kind' => $kind]);

        return $this->index($kind);
    }

    /** Sends one test through every e-mail provider, whatever its place in the list. */
    public function testAll(Request $request, string $kind)
    {
        abort_unless($kind === 'mail', 404);
        $out = [];
        foreach (ServiceProvider::where('kind', 'mail')->where('enabled', true)->orderBy('position')->get() as $p) {
            try {
                $out[] = ['name' => $p->name, 'ok' => true, 'message' => $this->testMail($p, $request->user('admin')->email)['message']];
                (new ProviderPool('mail'))->count($p);
            } catch (UserError $e) {
                $out[] = ['name' => $p->name, 'ok' => false, 'message' => $e->getMessage()];
            }
        }

        return $out;
    }

    private function own(string $kind, ?ServiceProvider $provider): void
    {
        abort_if($provider?->exists && $provider->kind !== $kind, 404);
    }

    private function fill(Request $request, string $kind, ?ServiceProvider $provider = null): ServiceProvider
    {
        $services = self::SERVICES[$kind];
        $provider = $provider?->exists ? $provider : (($id = $request->integer('id')) ? ServiceProvider::where('kind', $kind)->findOrFail($id) : new ServiceProvider(['kind' => $kind]));
        $known = $provider->config ?? [];
        $limit = 'nullable|integer|min:1|max:100000000';
        $data = $request->validate([
            'driver' => ['required', Rule::in(array_keys($services))], 'name' => 'nullable|string|max:80', 'daily_limit' => $limit, 'monthly_limit' => $limit, 'minute_limit' => $limit, 'monthly_budget' => 'nullable|numeric|min:0|max:1000000', 'config' => 'required|array',
            ...($kind === 'ai' ? [
                'config.key' => [empty($known['key']) ? 'required' : 'nullable', 'string', 'max:500'], 'config.url' => [Rule::requiredIf($request->input('driver') !== 'anthropic'), 'nullable', 'url:https', 'max:255'], 'config.model' => 'nullable|string|max:150',
                'config.price_in' => 'nullable|numeric|min:0|max:10000', 'config.price_out' => 'nullable|numeric|min:0|max:10000', 'config.trains' => 'boolean',
            ] : (in_array($kind, ['image', 'video'], true) ? [
                'config.key' => [empty($known['key']) ? 'required' : 'nullable', 'string', 'max:500'], 'config.url' => 'required|url:https|max:255', 'config.model' => 'nullable|string|max:150', 'config.price' => 'nullable|numeric|min:0|max:1000',
            ] : [
                'config.host' => 'required|string|max:190|regex:/^[a-z0-9.-]+$/i', 'config.port' => 'required|integer|in:25,465,587,2525', 'config.username' => 'nullable|string|max:190', 'config.password' => 'nullable|string|max:500',
            ])),
        ]);
        $config = array_filter($data['config'], fn ($v) => $v !== null && $v !== '') + array_intersect_key($known, ['key' => 1, 'password' => 1]);
        // A saved secret is only ever sent to the address it was entered for.
        $place = fn (array $c) => $c['url'] ?? $c['host'] ?? '';
        if (empty($data['config']['key']) && empty($data['config']['password']) && $known && $place($known) !== $place($config)) {
            throw new UserError('You changed the address. Enter the key or password again.');
        }

        return $provider->fill(['driver' => $data['driver'], 'name' => ($data['name'] ?? null) ?: $services[$data['driver']]['name'], 'config' => $config] + array_intersect_key($data, array_flip(['daily_limit', 'monthly_limit', 'minute_limit', 'monthly_budget'])));
    }

    private function testAi(ServiceProvider $p, AiRouter $router): array
    {
        try {
            $models = $p->driver === 'anthropic' ? [] : app(OpenAiCompatible::class)->models($p->config);
        } catch (ProviderFailure $e) {
            if ($e->type === 'auth') {
                throw $this->explain($e);
            }
            $models = []; // Not every service lists its models.
        }
        if (empty($p->config['model'])) {
            return $models ? ['ok' => false, 'models' => $models, 'message' => 'The key works. Now choose a model and test again.'] : throw new UserError('Enter the name of a model, then test again.');
        }
        try {
            $answer = $router->client($p)->generate(new AiRequest('test', 'Answer in the requested form.', 'Set ok to true.', Schema::from(['ok' => 'boolean']), fn () => []), $p->name, $p->config);
        } catch (ProviderFailure $e) {
            throw $this->explain($e);
        }

        return ['ok' => true, 'models' => $models, 'message' => "Working. {$answer->model} answered."];
    }

    /** Makes one real picture, because a list of models does not show whether the account may make pictures. */
    private function testPicture(ServiceProvider $p): array
    {
        if (empty($p->config['model'])) {
            throw new UserError('Enter the name of the model.');
        }
        try {
            app(PictureClient::class)->make($p, 'A plain white ceramic cup on a wooden table in daylight.', 'square');
        } catch (ProviderFailure $e) {
            throw $this->explain($e);
        }

        return ['ok' => true, 'message' => 'Working. It made a test picture.'];
    }

    /** Makes the shortest film. The page warns that it costs a little. */
    private function testFilm(ServiceProvider $p): array
    {
        if (empty($p->config['model'])) {
            throw new UserError('Enter the name of the model.');
        }
        try {
            app(FilmClient::class)->make($p, 'A plain white ceramic cup on a wooden table in daylight. The camera moves slowly closer. No speech.', 'wide', 3, null, time() + 100);
        } catch (ProviderFailure $e) {
            throw $this->explain($e);
        }

        return ['ok' => true, 'message' => 'Working. It made a test film.'];
    }

    private function explain(ProviderFailure $e): UserError
    {
        $why = ['auth' => 'The key was refused. Check that you copied all of it.', 'credit' => 'The account has no credit.', 'limit' => 'The limit for today is used up.', 'minute' => 'Too many requests. Wait a minute.', 'outage' => 'The service did not answer.', 'answer' => 'The service answered, but not in a usable way. Check the model name or choose another model.'][$e->type];

        return new UserError("{$why} ({$e->getMessage()})");
    }

    private function testMail(ServiceProvider $p, string $to): array
    {
        $mail = (new Email)->from(new Address(config('mail.from.address'), (string) config('mail.from.name')))->to($to)->subject(config('app.name').": test through {$p->name}")->text("This e-mail came through {$p->name}. It works.");
        try {
            FailoverTransport::build($p)->send($mail);
        } catch (TransportExceptionInterface $e) {
            throw new UserError('Not sent. '.mb_substr($e->getMessage(), 0, 300));
        }

        return ['ok' => true, 'message' => "Sent to {$to}. Check that it arrived."];
    }
}
