<?php

namespace App\Ai\Clients;

use Anthropic\Client as Sdk;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Ai\AiRequest;
use App\Ai\AiResult;
use App\Ai\ProviderFailure;

class Anthropic implements Client
{
    public function generate(AiRequest $request, string $name, array $config): AiResult
    {
        $message = $this->send($config, [
            'system' => $request->system,
            'messages' => [['role' => 'user', 'content' => $request->prompt]],
            'outputConfig' => ['effort' => $config['effort'] ?? 'medium', 'format' => ['type' => 'json_schema', 'schema' => $request->schema]],
        ]);
        if ($message->stopReason !== 'end_turn') {
            throw new ProviderFailure($message->stopReason === 'refusal' ? 'The provider declined this request.' : 'The answer was incomplete.', 'answer');
        }
        $text = implode('', array_map(fn ($b) => $b->type === 'text' ? $b->text : '', $message->content));
        $data = json_decode($text, true);
        if (! is_array($data) || ! Schema::matches($data, $request->schema)) {
            throw new ProviderFailure('The answer did not have the requested form.', 'answer');
        }
        $usage = $message->usage;
        $in = $usage->inputTokens + ($usage->cacheCreationInputTokens ?? 0) + ($usage->cacheReadInputTokens ?? 0);

        return new AiResult($data, $name, (string) $message->model, $in, $usage->outputTokens, self::cost($config, $in, $usage->outputTokens));
    }

    /**
     * Searches the web with the provider's own tool.
     *
     * @return array{results: list<array{url: string, title: string}>, cost: float}
     */
    public function search(string $query, array $config): array
    {
        $message = $this->send($config, [
            'messages' => [['role' => 'user', 'content' => "Search the web once for: {$query}\nThen reply with the word done."]],
            'tools' => [['type' => 'web_search_20260318', 'name' => 'web_search', 'maxUses' => 1, 'allowedCallers' => ['direct']]],
            'outputConfig' => ['effort' => 'low'],
        ]);
        $found = [];
        foreach ($message->content as $block) {
            if ($block->type === 'web_search_tool_result' && is_array($block->content)) {
                foreach ($block->content as $r) {
                    $found[] = ['url' => $r->url, 'title' => $r->title];
                }
            }
        }
        // Searches are billed separately at $10 per 1,000.
        $searches = $message->usage->serverToolUse->webSearchRequests ?? 0;

        return ['results' => $found, 'cost' => self::cost($config, $message->usage->inputTokens, $message->usage->outputTokens) + $searches * 0.01];
    }

    private function send(array $config, array $params): object
    {
        // A declined request is retried by the provider on another model, where the model supports that.
        if (preg_match('/^claude-(opus|sonnet|fable)-5/', $config['model'])) {
            $params += ['fallbacks' => 'default', 'betas' => ['server-side-fallback-2026-07-01']];
        }
        try {
            return (new Sdk(apiKey: $config['key']))->beta->messages->create(...$params, model: $config['model'], maxTokens: 16000);
        } catch (APIStatusException $e) {
            throw ProviderFailure::fromStatus($e->status ?? 500, $e->getMessage());
        } catch (APIConnectionException) {
            throw new ProviderFailure('The service did not answer in time.', 'outage');
        }
    }

    private static function cost(array $config, int $in, int $out): float
    {
        return ($in * ($config['price_in'] ?? 0) + $out * ($config['price_out'] ?? 0)) / 1_000_000;
    }
}
