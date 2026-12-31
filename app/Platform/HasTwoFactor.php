<?php

namespace App\Platform;

trait HasTwoFactor
{
    public function initializeHasTwoFactor(): void
    {
        $this->mergeHidden(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step']);
        $this->mergeCasts(['two_factor_secret' => 'encrypted', 'two_factor_recovery_codes' => 'encrypted:array', 'two_factor_confirmed_at' => 'datetime']);
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }
}
