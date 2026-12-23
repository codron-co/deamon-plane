<?php

namespace App\Services\Comail;

use App\Models\MailServer;

/**
 * Asks the mail server whether a mailbox and password belong together: one IMAP sign-in over TLS.
 * mailcow's API has no such question. The password is sent to the mail server only, never stored
 * or logged. App passwords of the mailbox pass too; IMAP does not tell them apart.
 */
class MailboxPasswordCheck
{
    private const TIMEOUT_SECONDS = 8;

    private const PASSWORD_MAX = 255;

    /**
     * @throws ComailException `mail_unavailable` when the server gave no clear answer
     */
    public function matches(string $address, #[\SensitiveParameter] string $password): bool
    {
        if ($password === '' || strlen($password) > self::PASSWORD_MAX || str_contains($password.$address, "\0")) {
            return false;
        }

        $host = (string) MailServer::comail()?->comailHostname();
        if ($host === '') {
            throw self::unavailable();
        }

        $stream = @stream_socket_client('ssl://'.$host.':993', $code, $message, self::TIMEOUT_SECONDS, STREAM_CLIENT_CONNECT, stream_context_create([
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true],
        ]));
        if ($stream === false) {
            throw self::unavailable();
        }

        try {
            return $this->ask($stream, $address, $password);
        } finally {
            fclose($stream);
        }
    }

    /**
     * The IMAP conversation. AUTHENTICATE PLAIN carries the credentials in base64, so no character
     * of a password can end the line or start a command.
     *
     * @param  resource  $stream
     *
     * @throws ComailException
     */
    public function ask($stream, string $address, #[\SensitiveParameter] string $password): bool
    {
        stream_set_timeout($stream, self::TIMEOUT_SECONDS);

        if (! str_starts_with($this->line($stream), '* OK')) {
            throw self::unavailable();
        }
        $this->send($stream, 'a1 AUTHENTICATE PLAIN');
        if (! str_starts_with($this->line($stream), '+')) {
            throw self::unavailable();
        }
        $this->send($stream, base64_encode("\0".$address."\0".$password));

        // Untagged lines (capabilities) may come before the answer.
        for ($i = 0; $i < 20; $i++) {
            $line = $this->line($stream);
            if (str_starts_with($line, 'a1 OK')) {
                $this->send($stream, 'a2 LOGOUT');

                return true;
            }
            if (str_starts_with($line, 'a1 NO')) {
                // Any other code ([UNAVAILABLE], [LIMIT], …) says nothing about the password.
                if (preg_match('/^a1 NO \[(?!AUTHENTICATIONFAILED\]|AUTHORIZATIONFAILED\]|EXPIRED\])/i', $line) === 1) {
                    throw self::unavailable();
                }

                return false;
            }
            if (! str_starts_with($line, '* ') || str_starts_with($line, '* BYE')) {
                break;
            }
        }

        throw self::unavailable();
    }

    /**
     * @param  resource  $stream
     */
    private function line($stream): string
    {
        $line = fgets($stream, 8192);

        return is_string($line) ? rtrim($line, "\r\n") : throw self::unavailable();
    }

    /**
     * @param  resource  $stream
     */
    private function send($stream, #[\SensitiveParameter] string $line): void
    {
        if (@fwrite($stream, $line."\r\n") === false) {
            throw self::unavailable();
        }
    }

    public static function unavailable(): ComailException
    {
        return new ComailException('mail_unavailable', 'Posta sunucusuna şu an ulaşılamıyor. Birkaç dakika sonra yeniden deneyin.', 503);
    }
}
