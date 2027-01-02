<?php

namespace App\Ai;

use App\Ai\Clients\Anthropic;
use App\Ai\Clients\Client;
use App\Ai\Clients\OpenAiCompatible;
use App\Billing\PlanLimits;
use App\Models\ServiceProvider;
use App\Platform\ProviderPool;
use App\Platform\Watch;
use App\Support\Audit;
use Closure;

/**
 * Every AI call goes through here. The first ready provider does the work; when it is used up, down or
 * rejects its key, the next one takes over. The workspace pays one credit however many were tried.
 */
class AiRouter
{
    /** Set while the agent works, so its use can be counted and capped. */
    public ?int $agentRunId = null;

    private ProviderPool $pool;

    public function __construct(private PlanLimits $limits)
    {
        $this->pool = new ProviderPool('ai');
    }

    public function run(AiRequest $request): AiResult
    {
        if (config('growvia.stopped')) {
            throw new AiException('Your provider has paused all AI work for a moment. Try again later.');
        }
        $usage = $this->limits->spend($request->credits, ['user_id' => Audit::userId(), 'agent_run_id' => $this->agentRunId, 'task' => $request->task, 'prompt_version' => Prompts::version()]);
        try {
            $result = $this->answer($request);
        } catch (\Throwable $e) {
            $this->limits->refund($usage);
            throw $e;
        }
        $usage->update(['status' => 'succeeded', 'provider' => $result->provider, 'model' => $result->model, 'input_tokens' => $result->inputTokens, 'output_tokens' => $result->outputTokens, 'cost' => $result->cost]);

        return $result;
    }

    /** Lets the next provider take over until one answers. Free of plan credits: used for tests and by run(). */
    public function answer(AiRequest $request): AiResult
    {
        if (! $this->pool->configured()) {
            return new AiResult(($request->template)());
        }
        $providers = $this->pool->available();
        if ($request->personal && config('growvia.ai.protect_personal')) {
            if (Watch::personalBlocked()) {
                return new AiResult(($request->template)()); // Waiting would never end: none of them may do this.
            }
            $providers = $providers->reject(fn ($p) => $p->config['trains'] ?? false)->values();
        }
        $price = fn ($p) => (float) ($p->config['price_out'] ?? 0);
        $providers = match (config("growvia.ai.route.{$request->level()}")) {
            'cheap' => $providers->sortBy($price)->values(), 'strong' => $providers->sortByDesc($price)->values(),
            'paid' => $providers->sortBy(fn ($p) => $price($p) > 0 ? 0 : 1)->values(), default => $providers,
        };
        $answer = $this->first($providers->all(), fn ($p) => $this->client($p)->generate($request, $p->name, $p->config), fn (AiResult $r) => $r->cost);
        if ($answer) {
            return $answer;
        }
        if (config('growvia.ai.when_resting') === 'template') {
            return new AiResult(($request->template)());
        }
        throw new AiException('The AI is taking a short break because its limits are reached. It continues by itself.', $this->pool->nextFree());
    }

    /**
     * Web search with the first provider that offers it.
     *
     * @return list<array{url: string, title: string}>|null Null when no provider can search
     */
    public function search(string $query): ?array
    {
        $providers = $this->pool->available()->where('driver', 'anthropic')->all();
        $found = $this->first($providers, fn ($p) => app(Anthropic::class)->search($query, $p->config), fn ($r) => $r['cost']);

        return $found['results'] ?? null;
    }

    /**
     * One picture from the first picture provider that can make it.
     *
     * @param  Closure(ServiceProvider): string  $make
     * @return array{0: string, 1: ServiceProvider}
     */
    public function picture(Closure $make): array
    {
        $pool = new ProviderPool('image');

        return $this->first($pool->available()->all(), fn ($p) => [$make($p), $p], fn ($r) => (float) ($r[1]->config['price'] ?? 0), $pool)
            ?? throw new AiException('Every picture service is taking a short break because its limit is reached. Try again later.', $pool->nextFree());
    }

    /**
     * One film from the first video provider that can make it.
     *
     * @param  Closure(ServiceProvider): string  $make
     * @return array{0: string, 1: ServiceProvider}
     */
    public function film(Closure $make, int $seconds): array
    {
        $pool = new ProviderPool('video');

        return $this->first($pool->available()->all(), fn ($p) => [$make($p), $p], fn ($r) => (float) ($r[1]->config['price'] ?? 0) * $seconds, $pool)
            ?? throw new AiException('No film service is free right now. Try again later.', $pool->nextFree());
    }

    public function client(ServiceProvider $provider): Client
    {
        return $provider->driver === 'anthropic' ? app(Anthropic::class) : app(OpenAiCompatible::class);
    }

    /** @param list<ServiceProvider> $providers */
    private function first(array $providers, Closure $call, Closure $cost, ?ProviderPool $pool = null): mixed
    {
        $pool ??= $this->pool;
        $bad = 0;
        foreach ($providers as $p) {
            $pool->count($p);
            try {
                $answer = $call($p);
                $pool->succeeded($p, $cost($answer));

                return $answer;
            } catch (ProviderFailure $e) {
                match ($e->type) {
                    'minute' => $pool->rest($p, 'too many requests this minute', now()->addSeconds(max(5, min(3600, $e->retryAfter ?? 60))), $e->getMessage()),
                    'limit' => $pool->rest($p, 'limit reached', $e->retryAfter ? now()->addSeconds($e->retryAfter) : $pool->tomorrow(), $e->getMessage()),
                    'credit' => $pool->broke($p, $e->getMessage()),
                    'auth' => $pool->rejected($p, $e->getMessage()),
                    'outage' => $pool->rest($p, 'no answer', now()->addMinutes(5), $e->getMessage()),
                    // The provider works, it only could not handle this request. Try the next, keep this one in use.
                    'answer' => $p->update(['last_error' => mb_substr($e->getMessage(), 0, 1000)]),
                };
                $bad += $e->type === 'answer' ? 1 : 0;
            }
        }
        if ($bad > 0 && $bad === count($providers)) {
            throw new AiException('The AI could not answer this request. Try again, or change the wording.');
        }

        return null;
    }
}
