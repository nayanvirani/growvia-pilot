<?php

namespace App\Platform;

use App\Models\Admin;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

/** Authenticator-app codes with single-use recovery codes, for workspace users and super admins alike. */
class TwoFactor
{
    public function __construct(private Google2FA $engine) {}

    /** @return array{secret: string, qr: string} */
    public function start(User|Admin $account): array
    {
        if ($account->hasTwoFactor()) {
            throw ValidationException::withMessages(['code' => 'Two-step sign-in is already on.']);
        }
        $secret = $this->engine->generateSecretKey(32);
        $account->forceFill(['two_factor_secret' => $secret, 'two_factor_last_step' => null])->save();
        $uri = $this->engine->getQRCodeUrl(config('app.name'), $account->email.($account instanceof Admin ? ' (admin)' : ''), $secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd)))->writeString($uri);

        return ['secret' => $secret, 'qr' => 'data:image/svg+xml;base64,'.base64_encode($svg)];
    }

    /** @return list<string> Recovery codes, shown once. */
    public function confirm(User|Admin $account, string $code): array
    {
        if ($account->hasTwoFactor() || ! $account->two_factor_secret || ! $this->verify($account, $code)) {
            throw ValidationException::withMessages(['code' => 'That code is not valid. Check the time on your phone and try the next code.']);
        }

        return $this->newCodes($account, ['two_factor_confirmed_at' => now()]);
    }

    /** @return list<string> */
    public function newCodes(User|Admin $account, array $also = []): array
    {
        $codes = array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, 8));
        $account->forceFill($also + ['two_factor_recovery_codes' => array_map(fn ($c) => hash('sha256', $c), $codes)])->save();

        return $codes;
    }

    /** Accepts each authenticator code and each recovery code once. */
    public function verify(User|Admin $account, string $code): bool
    {
        return DB::transaction(function () use ($account, $code) {
            $row = $account->newQuery()->lockForUpdate()->findOrFail($account->id);
            $code = Str::lower(trim($code));
            $digits = preg_replace('/\s+/', '', $code);
            if (preg_match('/^\d{6}$/', $digits)) {
                $step = $this->engine->verifyKeyNewer($row->two_factor_secret, $digits, $row->two_factor_last_step ?? 0);
                if ($step === false) {
                    return false;
                }
                $row->forceFill(['two_factor_last_step' => $step === true ? $this->engine->getTimestamp() : $step])->save();
            } else {
                $hash = hash('sha256', $code);
                $codes = $row->two_factor_recovery_codes ?? [];
                if (! in_array($hash, $codes, true)) {
                    return false;
                }
                $row->forceFill(['two_factor_recovery_codes' => array_values(array_diff($codes, [$hash]))])->save();
            }
            $account->refresh();

            return true;
        });
    }

    public function disable(User|Admin $account): void
    {
        $account->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
    }
}
