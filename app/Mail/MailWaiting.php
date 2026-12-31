<?php

namespace App\Mail;

use Symfony\Component\Mailer\Exception\TransportException;

/** Every e-mail provider is resting. The queued message is tried again later. */
class MailWaiting extends TransportException {}
