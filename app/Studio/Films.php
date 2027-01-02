<?php

namespace App\Studio;

use App\Ai\AiException;
use App\Ai\AiRouter;
use App\Ai\Prompts;
use App\Approvals\Approvals;
use App\Billing\PlanLimits;
use App\Guard\Rules;
use App\Jobs\MakeFilm;
use App\Models\AiUsage;
use App\Models\ContentItem;
use App\Models\ServiceProvider;
use App\Models\Tenant;
use App\Pictures\Resizer;
use App\Platform\Features;
use App\Platform\ProviderPool;
use App\Support\Audit;
use App\Support\SafeHttp;
use App\Support\UserError;
use Illuminate\Support\Str;

/** Makes the film for a video script with AI. It takes some minutes, so a worker does it. */
class Films
{
    public const SECONDS = [5, 10, 15];

    public const QUESTION = 'The AI film shows nothing that is untrue about your product';

    /** A worker is stopped after 300 seconds. */
    private const WAIT = 270;

    public function __construct(private AiRouter $ai, private Prompts $prompts, private PlanLimits $limits, private Videos $videos, private Approvals $approvals, private Rules $rules) {}

    public static function ready(Tenant $tenant): bool
    {
        return Features::on('film', $tenant) && (new ProviderPool('video'))->configured();
    }

    public static function credits(int $seconds): int
    {
        return (int) ceil($seconds / 5) * (int) config('growvia.ai.film_credits');
    }

    /** What the editor shows. */
    public function of(ContentItem $item): array
    {
        $scenes = array_filter(array_column($item->meta['scenes'] ?? [], 'picture'));

        return ['credits' => (int) config('growvia.ai.film_credits'), 'idea' => Str::limit(implode(' Then: ', array_slice($scenes, 0, 3)) ?: $item->title, 900, ''), 'photo' => $this->photo($item) !== null, 'state' => $item->meta['film'] ?? null];
    }

    private function photo(ContentItem $item): ?string
    {
        return array_find($item->product?->images ?? [], fn ($i) => is_string($i) && str_starts_with($i, 'http'));
    }

    /** @param array{idea: string, shape: string, seconds: int, photo: bool} $wish */
    public function request(ContentItem $item, array $wish): void
    {
        $this->rules->assertRunning();
        $this->videos->assertFree($item);
        $this->videos->assertRoom($item);
        if (($item->meta['film']['status'] ?? '') === 'making') {
            if (now()->subHour()->lt($item->meta['film']['at'])) {
                throw new UserError('A film is already being made for this script.');
            }
            // The work for it was lost, for example while the workspace was paused.
            $this->failed($item, 'The film was not ready in time.');
            $item->refresh();
        }
        $usage = $this->limits->spend(self::credits($wish['seconds']), ['user_id' => Audit::userId(), 'task' => 'film']);
        $item->update(['meta' => ['film' => ['status' => 'making', 'usage' => $usage->id, 'at' => now()->toIso8601String()] + $wish] + ($item->meta ?? [])]);
        MakeFilm::dispatch($item->id, $item->tenant_id)->afterCommit();
    }

    public function make(ContentItem $item): void
    {
        $wish = $item->meta['film'] ?? [];
        if (($wish['status'] ?? '') !== 'making') {
            return;
        }
        $until = time() + self::WAIT;
        try {
            $photo = $wish['photo'] && ($url = $this->photo($item)) ? $this->read($url) : null;
            $prompt = $this->prompts->film($item, $wish['idea'], $photo !== null);
            [$bytes, $provider] = $this->ai->film(fn (ServiceProvider $p) => app(FilmClient::class)->make($p, $prompt, $wish['shape'], $wish['seconds'], $photo, $until), $wish['seconds']);
            // Much can happen in some minutes.
            $item = ContentItem::find($item->id);
            if (! $item || ($item->meta['film']['usage'] ?? null) !== $wish['usage']) {
                $this->limits->refund(AiUsage::findOrFail($wish['usage']));

                return;
            }
            $this->approvals->withdraw($item);
            $this->videos->keep($item, $bytes, Str::limit($item->title, 100, '').'.mp4');
            AiUsage::whereKey($wish['usage'])->update(['status' => 'succeeded', 'provider' => $provider->name, 'model' => $provider->config['model'], 'cost' => ($provider->config['price'] ?? 0) * $wish['seconds']]);
            $questions = array_values(array_filter($item->questions ?? [], fn ($q) => ($q['kind'] ?? null) !== 'film'));
            $item->update(['status' => 'draft', 'questions' => [...$questions, ['text' => self::QUESTION, 'answer' => null, 'kind' => 'film']], 'meta' => array_diff_key($item->meta, ['film' => 1])]);
            Audit::log('film.made', $item->title);
            Audit::alert("Your film is ready: {$item->title}", 'info', "/studio/{$item->id}");
        } catch (\Throwable $e) {
            $known = $e instanceof UserError || $e instanceof AiException;
            $known || report($e);
            $this->failed($item, $known ? $e->getMessage() : 'Something went wrong on our side. Try again later.');
        }
    }

    /** The credits come back, and the script says what happened. */
    public function failed(ContentItem $item, string $why): void
    {
        $item = ContentItem::find($item->id);
        $film = $item?->meta['film'] ?? null;
        if (($film['status'] ?? '') !== 'making') {
            return;
        }
        if ($usage = AiUsage::whereKey($film['usage'])->where('status', '!=', 'succeeded')->first()) {
            $this->limits->refund($usage);
        }
        $item->update(['meta' => ['film' => ['status' => 'failed', 'error' => $why] + $film] + $item->meta]);
        Audit::alert("The film could not be made: {$item->title}. Your credits are back.", 'warning', "/studio/{$item->id}");
    }

    private function read(string $url): string
    {
        [, $response] = SafeHttp::get($url, 'image/*', 15_000_000);
        if (! $response->successful() || ! Resizer::readable($response->body())) {
            throw new UserError('The photo of the product could not be read. Make the film without it, or add another photo in your shop.');
        }

        return Resizer::all($response->body(), crop: false)['1080x1080'];
    }
}
