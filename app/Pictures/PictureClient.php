<?php

namespace App\Pictures;

use App\Ai\Clients\OpenAiCompatible;
use App\Ai\ProviderFailure;
use App\Models\ServiceProvider;
use Illuminate\Http\Client\ConnectionException;

/** Asks one provider for one picture and returns its bytes. */
class PictureClient
{
    /** @param 'square'|'tall'|'wide' $shape */
    public function make(ServiceProvider $provider, string $prompt, string $shape): string
    {
        $c = $provider->config;
        $ratio = ['square' => '1:1', 'tall' => '2:3', 'wide' => '3:2'][$shape];
        $size = ['square' => '1024x1024', 'tall' => '1024x1536', 'wide' => '1536x1024'][$shape];
        $body = ['model' => $c['model'], 'n' => 1] + match ($provider->driver) {
            'openai' => ['size' => $size, 'output_format' => 'jpeg'],
            'xai' => ['aspect_ratio' => $ratio, 'response_format' => 'b64_json'],
            // Its compatible address documents no size, so the shape is asked for in words and cut to size here.
            'gemini' => ['response_format' => 'b64_json', 'prompt' => "{$prompt}\nThe picture has the aspect ratio {$ratio}."],
            default => ['size' => $size, 'response_format' => 'b64_json'],
        } + ['prompt' => $prompt];
        try {
            $response = OpenAiCompatible::http($c, 150)->post(rtrim($c['url'], '/').'/images/generations', $body);
        } catch (ConnectionException) {
            throw new ProviderFailure('The service did not answer in time.', 'outage');
        }
        if (! $response->successful()) {
            throw OpenAiCompatible::failure($response);
        }
        $bytes = base64_decode((string) $response->json('data.0.b64_json'), true);
        if (! $bytes || ! Resizer::readable($bytes)) {
            throw new ProviderFailure('The answer was not a picture.', 'answer');
        }

        return $bytes;
    }
}
