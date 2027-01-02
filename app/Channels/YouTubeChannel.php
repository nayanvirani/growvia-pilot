<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;
use App\Studio\Videos;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Uploads a finished video to a YouTube channel. */
class YouTubeChannel implements Channel, ShowsResults
{
    use ApiCalls;

    private const API = 'https://www.googleapis.com';

    private const SCOPES = 'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly';

    /** YouTube wants parts that can be divided by 256 KB. */
    private const PART = 8 * 1024 * 1024;

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query(['client_id' => config('growvia.youtube.client_id'), 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => self::SCOPES, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state]);
    }

    public function connect(string $code, string $redirect, string $verifier = ''): array
    {
        $tokens = $this->grant(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        $channel = $this->channels($tokens['credentials']['access_token'])[0] ?? throw new ConnectorException('This Google account has no YouTube channel. Create one at YouTube first.', 'validation');

        return ['external_id' => $channel['id'], 'name' => $channel['name']] + $tokens;
    }

    public function options(ChannelAccount $account): array
    {
        return ['publish' => $this->channels($this->accessToken($account))];
    }

    public function metrics(ChannelAccount $account): array
    {
        $this->accessToken($account); // So that a connection somebody ended is noticed.

        return [];
    }

    public function publish(ChannelAccount $account, array $post): ?string
    {
        $video = $post['video'] ?? throw new ConnectorException('There is no video to upload.', 'validation');
        $path = Videos::path($account->tenant_id, $video) ?? throw new ConnectorException('The video file is no longer here. Add it again.', 'validation');
        $size = filesize($path);
        $token = $this->accessToken($account);
        $clean = fn (string $text, int $max) => mb_strcut(str_replace(['<', '>'], '', $text), 0, $max);
        $place = null;
        $this->call('YouTube', function ($http) use ($token, $post, $video, $size, $clean, &$place): Response {
            $response = $http->withToken($token)->withHeaders(['X-Upload-Content-Type' => $video['mime'], 'X-Upload-Content-Length' => (string) $size])->post(self::API.'/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status', [
                'snippet' => ['title' => mb_substr($clean($post['title'], 400), 0, 100), 'description' => $clean($post['body'].($post['link'] ? "\n\n{$post['link']}" : ''), 5000)],
                'status' => ['privacyStatus' => $video['privacy'], 'selfDeclaredMadeForKids' => $video['kids'], 'containsSyntheticMedia' => $video['synthetic']],
            ]);
            $place = $response->header('Location');

            return $response;
        });
        if (! $place || ! str_starts_with($place, 'https://') || ! str_ends_with('.'.parse_url($place, PHP_URL_HOST), '.googleapis.com')) {
            throw new ConnectorException('YouTube did not accept the video.', 'validation');
        }
        $id = $this->upload($place, $token, $path, $size, $video['mime'])['id'] ?? null;

        return $id ? 'https://www.youtube.com/watch?v='.rawurlencode($id) : null;
    }

    public function figures(ChannelAccount $account, array $posts): array
    {
        $ids = [];
        foreach ($posts as $p) {
            if (preg_match('#^https://www\.youtube\.com/watch\?v=([\w-]{6,20})$#D', $p['url'], $m)) {
                $ids[$m[1]] = $p['url'];
            }
        }
        $items = $ids ? $this->call('YouTube', fn ($http) => $http->withToken($this->accessToken($account))->get(self::API.'/youtube/v3/videos', ['part' => 'statistics', 'id' => implode(',', array_keys($ids))]))['items'] ?? [] : [];
        $list = [];
        foreach ($items as $v) {
            $s = $v['statistics'] ?? [];
            if (isset($ids[$v['id']])) {
                // A channel can hide its likes or close the comments. YouTube then sends no number.
                $list[$ids[$v['id']]] = ['likes' => (int) ($s['likeCount'] ?? 0), 'comments' => (int) ($s['commentCount'] ?? 0), 'shares' => 0, 'reach' => isset($s['viewCount']) ? (int) $s['viewCount'] : null];
            }
        }

        return $list;
    }

    /** Sends the file in parts. After a broken part YouTube is asked how far it came, so nothing starts over. */
    private function upload(string $place, string $token, string $path, int $size, string $mime): array
    {
        $file = fopen($path, 'rb') ?: throw new ConnectorException('The video file could not be read.', 'validation');
        try {
            for ($from = $broken = 0; ;) {
                fseek($file, $from);
                $part = $broken ? '' : (string) fread($file, self::PART);
                $range = $part === '' ? "bytes */{$size}" : "bytes {$from}-".($from + strlen($part) - 1)."/{$size}";
                try {
                    $response = Http::timeout(120)->connectTimeout(10)->withoutRedirecting()->withToken($token)->withHeaders(['Content-Range' => $range])->withBody($part, $mime)->put($place);
                } catch (ConnectionException) {
                    $response = null;
                }
                if ($response?->successful()) {
                    return $response->json() ?? [];
                }
                if ($response?->status() === 308) { // More is expected.
                    $from = preg_match('/-(\d+)$/', $response->header('Range'), $m) ? (int) $m[1] + 1 : 0;
                    $broken = 0;

                    continue;
                }
                if (++$broken > 4 || ($response && $response->status() < 500)) {
                    throw $response ? ConnectorException::fromResponse('YouTube', $response) : new ConnectorException('YouTube did not respond.', 'retryable');
                }
                Sleep::for(2 ** $broken)->seconds();
            }
        } finally {
            fclose($file);
        }
    }

    /** @return list<array{id: string, name: string}> */
    private function channels(string $token): array
    {
        return array_map(fn ($c) => ['id' => $c['id'], 'name' => $c['snippet']['title']], $this->call('YouTube', fn ($http) => $http->withToken($token)->get(self::API.'/youtube/v3/channels', ['part' => 'snippet', 'mine' => 'true']))['items'] ?? []);
    }

    private function accessToken(ChannelAccount $account): string
    {
        return $this->token($account, fn ($refresh) => $this->grant(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]));
    }

    private function grant(array $params): array
    {
        return $this->tokens($this->call('YouTube', fn ($http) => $http->asForm()->post('https://oauth2.googleapis.com/token', $params + ['client_id' => config('growvia.youtube.client_id'), 'client_secret' => config('growvia.youtube.client_secret')])));
    }
}
