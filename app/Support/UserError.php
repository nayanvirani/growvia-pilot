<?php

namespace App\Support;

use RuntimeException;

/** A problem whose message is written for the person using the app. Shown as is, never logged as a fault. */
class UserError extends RuntimeException {}
