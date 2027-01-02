<?php

namespace App\Mail;

use App\Stores\ConnectorException;

/** Reads a mailbox over IMAP. It opens the inbox for reading only: nothing is marked as read, moved or deleted. */
class Imap
{
    private const LONGEST = 400_000;

    private int $count = 0;

    /** @param resource $stream */
    public function __construct(private $stream)
    {
        stream_set_timeout($stream, 20);
        if (! str_starts_with($this->line(), '* OK')) {
            throw $this->odd();
        }
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            @fwrite($this->stream, "Z LOGOUT\r\n");
            fclose($this->stream);
        }
    }

    /** @param string $ip The address of the host that was checked before, so DNS cannot change in between */
    public static function open(string $host, string $ip): self
    {
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true]]);
        $stream = @stream_socket_client("ssl://{$ip}:993", $no, $text, 12, STREAM_CLIENT_CONNECT, $context);

        return $stream ? new self($stream) : throw new ConnectorException("The server {$host} did not answer safely on port 993. Check the name of the server for incoming e-mail.");
    }

    public function login(string $user, string $password): void
    {
        $quoted = fn (string $s) => '"'.addcslashes(preg_replace('/[\r\n\0]/', '', $s), '"\\').'"';
        $this->command('LOGIN '.$quoted($user).' '.$quoted($password), 'The mailbox does not accept this user name or password. Many services want an app password here, not your usual one.');
    }

    /** @return array{validity: int, next: int} */
    public function inbox(): array
    {
        $text = implode("\n", array_column($this->command('EXAMINE INBOX'), 0));

        return preg_match('/\[UIDVALIDITY (\d+)\]/i', $text, $v) && preg_match('/\[UIDNEXT (\d+)\]/i', $text, $n) ? ['validity' => (int) $v[1], 'next' => (int) $n[1]] : throw $this->odd();
    }

    /** Numbers of the e-mails from this one on, oldest first. @return list<int> */
    public function since(int $uid): array
    {
        preg_match_all('/\d+/', implode(' ', array_map(fn ($a) => preg_match('/^\* SEARCH(.*)/is', $a[0], $m) ? $m[1] : '', $this->command("UID SEARCH UID {$uid}:*"))), $m);
        $all = array_filter(array_map(intval(...), $m[0]), fn ($n) => $n >= $uid); // "5:*" also names the last one when there is no 5.
        sort($all);

        return $all;
    }

    /** Only what is needed to recognise an answer. @param list<int> $uids @return array<int, string> */
    public function heads(array $uids): array
    {
        $out = [];
        foreach ($uids ? $this->command('UID FETCH '.implode(',', $uids).' (UID BODY.PEEK[HEADER.FIELDS (FROM SUBJECT IN-REPLY-TO REFERENCES AUTO-SUBMITTED X-AUTOREPLY PRECEDENCE CONTENT-TYPE)])') : [] as [$text, $parts]) {
            if ($parts && preg_match('/\bUID (\d+)/i', $text, $m)) {
                $out[(int) $m[1]] = $parts[0];
            }
        }

        return $out;
    }

    public function whole(int $uid): string
    {
        foreach ($this->command("UID FETCH {$uid} (UID BODY.PEEK[]<0.200000>)") as [$text, $parts]) {
            if ($parts) {
                return $parts[0];
            }
        }

        return '';
    }

    /** @return list<array{0: string, 1: list<string>}> Each answer as text, and the blocks of data inside it */
    private function command(string $command, ?string $no = null): array
    {
        $tag = 'A'.(++$this->count);
        if (@fwrite($this->stream, "{$tag} {$command}\r\n") === false) {
            throw $this->gone();
        }
        $answers = [];
        while (true) {
            $text = $this->line();
            $parts = [];
            while (preg_match('/\{(\d+)\}$/', $text, $m)) {
                $parts[] = $this->block((int) $m[1]);
                $text .= ' '.$this->line();
            }
            if (str_starts_with($text, "{$tag} ")) {
                if (preg_match('/^\S+ OK\b/i', $text)) {
                    return $answers;
                }
                throw $no ? new ConnectorException($no, 'revoked') : $this->odd();
            }
            $answers[] = [$text, $parts];
        }
    }

    private function line(): string
    {
        $line = fgets($this->stream, 65536);

        return $line === false ? throw $this->gone() : rtrim($line, "\r\n");
    }

    private function block(int $size): string
    {
        if ($size > self::LONGEST) {
            throw $this->odd();
        }
        $data = '';
        while (strlen($data) < $size) {
            $more = fread($this->stream, $size - strlen($data));
            if ($more === false || $more === '') {
                throw $this->gone();
            }
            $data .= $more;
        }

        return $data;
    }

    private function gone(): ConnectorException
    {
        return new ConnectorException('The server for incoming e-mail stopped answering.');
    }

    private function odd(): ConnectorException
    {
        return new ConnectorException('The server for incoming e-mail answered in a way we do not understand.');
    }
}
