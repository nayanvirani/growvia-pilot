<?php

namespace App\Studio;

use App\Ai\Clients\OpenAiCompatible;
use App\Ai\ProviderFailure;
use App\Models\ServiceProvider;
use App\Support\SafeHttp;
use App\Support\UserError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Asks one provider for one short film, waits for it and returns its bytes. */
class FilmClient
{
    private const MOST = 100_000_000;

    /**
     * @param  'tall'|'wide'  $shape
     * @param  ?string  $photo  JPEG of the product
     * @param  int  $until  Time at which the waiting ends, before the worker itself is stopped
     */
    public function make(ServiceProvider $provider, string $prompt, string $shape, int $seconds, ?string $photo, int $until): string
    {
        $c = $provider->config;
        $c['url'] = rtrim($c['url'], '/');
        $ratio = $shape === 'tall' ? '9:16' : '16:9';
        $bytes = $provider->driver === 'gemini' ? $this->gemini($c, $prompt, $ratio, $seconds, $photo, $until) : $this->xai($c, $prompt, $ratio, $seconds, $photo, $until);

        return Videos::mime($bytes) ? $bytes : throw new ProviderFailure('The answer was not a film.', 'answer');
    }

    private function gemini(array $c, string $prompt, string $ratio, int $seconds, ?string $photo, int $until): string
    {
        $http = fn (int $timeout = 30) => Http::withHeaders(['x-goog-api-key' => $c['key']])->timeout($timeout)->connectTimeout(8)->withoutRedirecting();
        $made = $this->send(fn () => $http(max(10, $until - time()))->acceptJson()->post("{$c['url']}/interactions", [
            'model' => $c['model'], 'input' => [...($photo ? [['type' => 'image', 'data' => base64_encode($photo), 'mime_type' => 'image/jpeg']] : []), ['type' => 'text', 'text' => $prompt]],
            'response_format' => ['type' => 'video', 'aspect_ratio' => $ratio, 'duration' => "{$seconds}s", 'delivery' => 'uri'],
        ]))->json();
        $film = collect($made['steps'] ?? [])->where('type', 'model_output')->flatMap(fn ($s) => $s['content'] ?? [])->firstWhere('type', 'video') ?? throw new ProviderFailure('No film was made. The description may be against the rules of the service.', 'answer');
        if (! empty($film['data'])) {
            return (string) base64_decode($film['data'], true);
        }
        // Only the number is taken from the answer, so the key is never sent to another address.
        preg_match('#files/([A-Za-z0-9_-]+)#', $film['uri'] ?? '', $m) ?: throw new ProviderFailure('The answer had no film.', 'answer');
        $this->wait($until, fn () => match ($this->send(fn () => $http()->get("{$c['url']}/files/{$m[1]}"))->json('state')) {
            'ACTIVE' => true, 'FAILED' => throw new ProviderFailure('The film could not be finished.', 'answer'), default => false,
        });

        return $this->bytes(fn () => $http(60)->get("{$c['url']}/files/{$m[1]}:download", ['alt' => 'media']));
    }

    private function xai(array $c, string $prompt, string $ratio, int $seconds, ?string $photo, int $until): string
    {
        $http = fn (): PendingRequest => OpenAiCompatible::http($c, 60);
        $id = $this->send(fn () => $http()->post("{$c['url']}/videos/generations", ['model' => $c['model'], 'prompt' => $prompt, 'duration' => $seconds, 'aspect_ratio' => $ratio, 'resolution' => '720p'] + ($photo ? ['image' => ['url' => 'data:image/jpeg;base64,'.base64_encode($photo)]] : [])))->json('request_id');
        if (! is_string($id) || ! preg_match('/^[\w-]{1,100}$/D', $id)) {
            throw new ProviderFailure('The answer had no number for the film.', 'answer');
        }
        $url = null;
        $this->wait($until, function () use ($http, $c, $id, &$url) {
            $now = $this->send(fn () => $http()->get("{$c['url']}/videos/{$id}"))->json();
            $url = $now['video']['url'] ?? null;

            return match ($now['status'] ?? '') {
                'done' => $url !== null ?: throw new ProviderFailure('The film was held back by the rules of the service.', 'answer'), 'failed', 'expired' => throw new ProviderFailure('The film could not be finished.', 'answer'), default => false,
            };
        });

        return $this->fetch($url);
    }

    private function wait(int $until, callable $ready): void
    {
        while (! $ready()) {
            if (time() + 5 >= $until) {
                throw new ProviderFailure('The film was not ready in time.', 'outage');
            }
            Sleep::for(5)->seconds();
        }
    }

    private function bytes(callable $call): string
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new ProviderFailure('The film could not be loaded.', 'outage');
        }

        return match (true) {
            $response->redirect() => $this->fetch((string) $response->header('Location')), $response->successful() => $response->body(), default => throw OpenAiCompatible::failure($response),
        };
    }

    /** From an address of the provider, without our key. */
    private function fetch(string $url): string
    {
        try {
            [, $response] = SafeHttp::get($url, 'video/*', self::MOST);
        } catch (UserError) {
            throw new ProviderFailure('The film could not be loaded.', 'outage');
        }

        return $response->successful() ? $response->body() : throw new ProviderFailure('The film could not be loaded.', 'outage');
    }

    private function send(callable $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new ProviderFailure('The service did not answer in time.', 'outage');
        }

        return $response->successful() ? $response : throw OpenAiCompatible::failure($response);
    }
}
