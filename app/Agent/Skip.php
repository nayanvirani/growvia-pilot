<?php

namespace App\Agent;

use App\Support\UserError;

/** A step had nothing to do or lacks something. The other steps go on and the owner reads why. */
class Skip extends UserError {}
