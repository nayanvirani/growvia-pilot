<?php

namespace App\Mail;

use App\Models\ServiceProvider;
use App\Platform\ProviderPool;
use Closure;
use Illuminate\Mail\Transport\LogTransport;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends through the first ready provider. A message moves on only when a provider clearly refused it; if the
 * connection broke after the message was handed over it may have arrived, so it is not sent a second time.
 */
class FailoverTransport implements TransportInterface
{
    /** @var (Closure(ServiceProvider): TransportInterface)|null Replaceable in tests. */
    public static ?Closure $factory = null;

    /** @var array<int, TransportInterface> Open connections, reused while the settings stay the same. */
    private array $open = [];

    public function __construct(private ProviderPool $pool) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (! $this->pool->configured()) {
            return (new LogTransport(Log::channel('mail')))->send($message, $envelope); // Nothing is set up yet: keep it readable.
        }
        foreach ($this->pool->available() as $p) {
            try {
                $transport = $this->transport($p);
                if ($transport instanceof EsmtpTransport) {
                    $transport->start(); // Connect and sign in first: a problem here means nothing was sent.
                }
            } catch (TransportExceptionInterface $e) {
                $this->refused($p, $e, handedOver: false);

                continue;
            }
            $this->pool->count($p);
            try {
                $sent = $transport->send($message, $envelope);
                $this->pool->succeeded($p);

                return $sent;
            } catch (UnexpectedResponseException $e) {
                if (preg_match('/^5(50|51|53)$/', (string) $e->getCode()) && preg_match('/user|recipient|mailbox|address/i', $e->getMessage()) && ! preg_match('/limit|quota|verif|domain|sender/i', $e->getMessage())) {
                    throw $e; // The recipient does not exist. Another provider cannot help.
                }
                $this->refused($p, $e, handedOver: true);
            } catch (TransportExceptionInterface $e) {
                $this->pool->rest($p, 'connection lost while sending', now()->addMinutes(5), $e->getMessage());
                $this->pool->log("{$p->name} did not confirm one e-mail. It may have arrived, so it was not sent again");

                return null;
            }
        }
        throw new MailWaiting('Every e-mail provider is resting. The message waits in line.');
    }

    public static function build(ServiceProvider $p): TransportInterface
    {
        if (self::$factory) {
            return (self::$factory)($p);
        }
        $c = $p->config;
        $port = (int) ($c['port'] ?? 587);
        $smtp = new EsmtpTransport($c['host'], $port, $port === 465);
        if (! empty($c['username'])) {
            $smtp->setUsername($c['username'])->setPassword((string) ($c['password'] ?? ''));
        }
        $stream = $smtp->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(15);
        }

        return $smtp->setRequireTls($port !== 465);
    }

    private function transport(ServiceProvider $p): TransportInterface
    {
        return $this->open[$p->id.':'.$p->updated_at?->getTimestamp()] ??= self::build($p);
    }

    private function refused(ServiceProvider $p, TransportExceptionInterface $e, bool $handedOver): void
    {
        $text = $e->getMessage();
        match (true) {
            (bool) preg_match('/limit|quota|exceed|too many/i', $text) => $this->pool->rest($p, 'limit reached', $this->pool->tomorrow(), $text),
            $e->getCode() === 535 || preg_match('/authenticat|credentials/i', $text) => $this->pool->rejected($p, $text),
            $handedOver => $this->pool->rest($p, 'refused a message', now()->addMinutes(30), $text),
            default => $this->pool->rest($p, 'cannot be reached', now()->addMinutes(10), $text),
        };
    }

    public function __toString(): string
    {
        return 'growvia';
    }
}
