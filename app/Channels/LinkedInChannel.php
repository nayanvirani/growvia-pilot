<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Stores\ApiCalls;
use App\Stores\ConnectorException;
use App\Support\SafeHttp;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;

/** Posts on a company Page in LinkedIn. */
class LinkedInChannel implements Channel, ShowsResults
{
    use ApiCalls;

    private const API = 'https://api.linkedin.com/rest';

    public function authorizeUrl(string $state, string $redirect, string $verifier = ''): string
    {
        return 'https://www.linkedin.com/oauth/v2/authorization?'.http_build_query(['response_type' => 'code', 'client_id' => config('growvia.linkedin.client_id'), 'redirect_uri' => $redirect, 'state' => $state, 'scope' => 'rw_organization_admin w_organization_social']);
    }

    public function connect(string $code, string $redirect, string $verifier = ''): array
    {
        $tokens = $this->grant(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        $roles = $this->roles($tokens['credentials']['access_token']);
        if (! $roles) {
            throw new ConnectorException('You are not a super admin of a LinkedIn Page. Ask for that role, or create a Page first.', 'validation');
        }

        return ['external_id' => $roles[0]['roleAssignee'], 'name' => 'LinkedIn'] + $tokens;
    }

    public function options(ChannelAccount $account): array
    {
        $token = $this->accessToken($account);

        return ['publish' => array_map(function ($role) use ($token) {
            $page = $this->call('LinkedIn', fn ($http) => $this->headers($http, $token)->get(self::API.'/organizations/'.rawurlencode(substr($role['organization'], strlen('urn:li:organization:')))));

            return ['id' => $role['organization'], 'name' => $page['localizedName'] ?? 'Page'];
        }, array_slice($this->roles($token), 0, 25))];
    }

    public function publish(ChannelAccount $account, array $post): ?string
    {
        $token = $this->accessToken($account);
        $image = $post['image_url'] ? $this->image($token, $post['target'], $post['image_url']) : null;
        // With a picture the link stands in the text, because a post has either a picture or a link card.
        $text = $post['body'].($image && $post['link'] ? "\n\n{$post['link']}" : '');
        if (mb_strlen($text) > 3000) {
            throw new ConnectorException('LinkedIn allows at most 3,000 characters. Make the text shorter.', 'validation');
        }
        $id = null;
        $this->call('LinkedIn', function ($http) use ($token, $post, $image, $text, &$id): Response {
            $response = $this->headers($http, $token)->post(self::API.'/posts', array_filter([
                'author' => $post['target'], 'commentary' => self::escape($text), 'visibility' => 'PUBLIC', 'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
                'content' => $image ? ['media' => ['id' => $image, 'altText' => mb_substr($post['title'], 0, 120)]] : ($post['link'] ? ['article' => ['source' => $post['link'], 'title' => mb_substr($post['title'], 0, 200)]] : null), 'lifecycleState' => 'PUBLISHED',
            ]) + ['isReshareDisabledByAuthor' => false]);
            $id = $response->header('x-restli-id');

            return $response;
        });

        return $id ? "https://www.linkedin.com/feed/update/{$id}/" : null;
    }

    public function metrics(ChannelAccount $account): array
    {
        $this->accessToken($account); // So that a connection that ended is noticed.

        return [];
    }

    public function figures(ChannelAccount $account, array $posts): array
    {
        $list = $pages = [];
        foreach ($posts as $p) {
            if (preg_match('#/feed/update/(urn:li:share:\d+)/?$#D', $p['url'], $m) && str_starts_with($p['target'], 'urn:li:organization:')) {
                $pages[$p['target']][$m[1]] = $p['url'];
            }
        }
        $token = $this->accessToken($account);
        foreach ($pages as $page => $shares) {
            // The brackets and commas of this address must stay as they are.
            $query = 'q=organizationalEntity&organizationalEntity='.rawurlencode($page).'&shares=List('.implode(',', array_map(rawurlencode(...), array_keys($shares))).')';
            $rows = array_column($this->call('LinkedIn', fn ($http) => $this->headers($http, $token)->get(self::API.'/organizationalEntityShareStatistics?'.$query))['elements'] ?? [], 'totalShareStatistics', 'share');
            foreach ($shares as $urn => $url) {
                $s = $rows[$urn] ?? []; // LinkedIn leaves out posts that nobody saw yet.
                $list[$url] = ['likes' => max(0, (int) ($s['likeCount'] ?? 0)), 'comments' => (int) ($s['commentCount'] ?? 0), 'shares' => (int) ($s['shareCount'] ?? 0), 'reach' => (int) ($s['uniqueImpressionsCount'] ?? $s['impressionCount'] ?? 0)];
            }
        }

        return $list;
    }

    /** LinkedIn reads some signs as commands. Hashtags have a form of their own. */
    public static function escape(string $text): string
    {
        $parts = preg_split('/(?<![\p{L}\p{N}_&\/#])(#[\p{L}\p{N}_]*[\p{L}_][\p{L}\p{N}\p{M}_]*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $plain = fn (string $t) => preg_replace('/[\\\\|{}@\[\]()<>#*_~]/', '\\\\$0', $t);

        return implode('', array_map(fn ($p, $i) => $i % 2 ? '{hashtag|\\#|'.$plain(substr($p, 1)).'}' : $plain($p), $parts, array_keys($parts)));
    }

    /** The picture is copied to LinkedIn first. */
    private function image(string $token, string $owner, string $url): string
    {
        [, $file] = SafeHttp::get($url, 'image/*', 15_000_000);
        if (! $file->successful() || ! in_array(getimagesizefromstring($file->body())['mime'] ?? '', ['image/jpeg', 'image/png', 'image/gif'], true)) {
            throw new ConnectorException('LinkedIn needs a photo as JPG, PNG or GIF. Choose another one.', 'validation');
        }
        $new = $this->call('LinkedIn', fn ($http) => $this->headers($http, $token)->post(self::API.'/images?action=initializeUpload', ['initializeUploadRequest' => ['owner' => $owner]]))['value'] ?? [];
        $host = parse_url($new['uploadUrl'] ?? '', PHP_URL_HOST) ?: '';
        if (! str_starts_with($new['uploadUrl'] ?? '', 'https://') || ! str_ends_with(".{$host}", '.linkedin.com')) {
            throw new ConnectorException('LinkedIn did not accept the photo.', 'validation');
        }
        $this->call('LinkedIn', fn ($http) => $http->withToken($token)->withBody($file->body(), 'application/octet-stream')->put($new['uploadUrl']));
        for ($try = 0; $try < 15; $try++) {
            $status = $this->call('LinkedIn', fn ($http) => $this->headers($http, $token)->get(self::API.'/images/'.rawurlencode($new['image'])))['status'] ?? '';
            if ($status === 'AVAILABLE') {
                return $new['image'];
            }
            if ($status === 'PROCESSING_FAILED') {
                break;
            }
            Sleep::for(2)->seconds();
        }
        throw new ConnectorException('LinkedIn could not use the photo. Nothing was published.', 'validation');
    }

    /** @return list<array{organization: string, roleAssignee: string}> The Pages this person manages */
    private function roles(string $token): array
    {
        $roles = $this->call('LinkedIn', fn ($http) => $this->headers($http, $token)->get(self::API.'/organizationAcls', ['q' => 'roleAssignee', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED', 'count' => 100]))['elements'] ?? [];

        return array_values(array_filter($roles, fn ($r) => str_starts_with($r['organization'] ?? '', 'urn:li:organization:') && ! empty($r['roleAssignee'])));
    }

    private function accessToken(ChannelAccount $account): string
    {
        return $this->token($account, fn ($refresh) => $this->grant(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]));
    }

    private function headers(PendingRequest $http, string $token): PendingRequest
    {
        return $http->withToken($token)->withHeaders(['Linkedin-Version' => config('growvia.linkedin.version'), 'X-Restli-Protocol-Version' => '2.0.0']);
    }

    private function grant(array $params): array
    {
        return $this->tokens($this->call('LinkedIn', fn ($http) => $http->asForm()->post('https://www.linkedin.com/oauth/v2/accessToken', $params + ['client_id' => config('growvia.linkedin.client_id'), 'client_secret' => config('growvia.linkedin.client_secret')])));
    }
}
