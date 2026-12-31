<?php

namespace App\Billing;

use App\Support\UserError;

/** The plan does not allow more. Trying again does not help before the next month or a bigger plan. */
class LimitReached extends UserError {}
