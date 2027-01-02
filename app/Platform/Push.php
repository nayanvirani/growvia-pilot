<?php

namespace App\Platform;

use App\Models\PlatformSetting;
use App\Models\PushDevice;
use App\Support\SafeHttp;
use Illuminate\Support\Facades\Cache;

/**
 * Messages to phones and browsers by Web Push. The message itself is empty: Google, Mozilla, Apple or Microsoft only
 * carry a knock. The phone then asks this server for the words, signed in as its owner.
 */
class Push
{
    /** Kind => name. */
    public const KINDS = ['morning' => 'Morning page, once a day', 'problems' => 'Important problems', 'approvals' => 'Something waits for my yes', 'small' => 'Small changes'];

    /** Only the push services of the browsers, never an address somebody made up. */
    private const SERVICES = '#^https://(fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|(?:[a-z0-9-]+\.)?web\.push\.apple\.com|[a-z0-9-]+\.notify\.windows\.com)/[^\s]+$#i';

    public static function known(string $endpoint): bool
    {
        return (bool) preg_match(self::SERVICES, $endpoint);
    }

    /** The key browsers need before they let this server send. It is made once, by itself. */
    public static function key(): string
    {
        return self::keys()['public'];
    }

    /** @return array{private: string, public: string} */
    private static function keys(): array
    {
        return PlatformSetting::find('push')?->values ?? Cache::lock('push:keys', 20)->block(10, function () {
            if ($made = PlatformSetting::find('push')) {
                return $made->values;
            }
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            openssl_pkey_export($key, $private);
            $ec = openssl_pkey_get_details($key)['ec'];
            $values = ['private' => $private, 'public' => self::url("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))];
            PlatformSetting::create(['group' => 'push', 'values' => $values]);

            return $values;
        });
    }

    /** False when the phone is gone for good. Then it is forgotten. */
    public static function knock(PushDevice $device): bool
    {
        if (! self::known($device->endpoint)) {
            $device->delete();

            return false;
        }
        $keys = self::keys();
        $p = parse_url($device->endpoint);
        $site = (string) config('app.url');
        $body = self::url(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])).'.'.self::url(json_encode(['aud' => "{$p['scheme']}://{$p['host']}", 'exp' => now()->addHours(6)->getTimestamp(), 'sub' => str_starts_with($site, 'https://') ? $site : 'https://example.com'], JSON_UNESCAPED_SLASHES));
        openssl_sign($body, $der, $keys['private'], OPENSSL_ALGO_SHA256);
        $answer = SafeHttp::client($device->endpoint, httpsOnly: true, maxBytes: 20000, timeout: 15)
            ->withHeaders(['Authorization' => "vapid t={$body}.".self::url(self::raw($der)).", k={$keys['public']}", 'TTL' => '43200', 'Urgency' => 'normal'])->withBody('', 'application/octet-stream')->post($device->endpoint);
        if (in_array($answer->status(), [404, 410], true)) {
            $device->delete();

            return false;
        }
        $answer->throw();

        return true;
    }

    private static function url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** OpenSSL wraps the two numbers of a signature, web tokens want them plain: 32 bytes each. */
    private static function raw(string $der): string
    {
        $at = 2;
        $out = '';
        foreach ([0, 1] as $_) {
            $length = ord($der[$at + 1]);
            $out .= str_pad(ltrim(substr($der, $at + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $at += 2 + $length;
        }

        return $out;
    }
}
