<?php

namespace App\Guard;

use App\Support\UserError;

/** Everything was stopped while work was going on. The work is not lost: it goes on after the next start. */
class Stopped extends UserError {}
