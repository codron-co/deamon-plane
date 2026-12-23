<?php

namespace Tests\Unit\Comail;

use App\Services\Comail\ComailException;
use App\Services\Comail\MailboxPasswordCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MailboxPasswordCheckTest extends TestCase
{
    private const GREETING = "* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] ready\r\n+ \r\n";

    public function test_the_credentials_travel_as_one_base64_line(): void
    {
        [$answer, $sent] = $this->talk(self::GREETING."* CAPABILITY IMAP4rev1\r\na1 OK Logged in\r\n", "şi\"fre\r\na9 DELETE");
        $this->assertTrue($answer);
        $lines = explode("\r\n", $sent);
        $this->assertSame('a1 AUTHENTICATE PLAIN', $lines[0]);
        $this->assertSame("\0info@a.test\0şi\"fre\r\na9 DELETE", base64_decode($lines[1], true));
        $this->assertSame(['a2 LOGOUT', ''], array_slice($lines, 2));
    }

    #[DataProvider('refusals')]
    public function test_a_wrong_password_is_no(string $line): void
    {
        $this->assertFalse($this->talk(self::GREETING.$line."\r\n")[0]);
    }

    /**
     * @return list<array{string}>
     */
    public static function refusals(): array
    {
        return [['a1 NO [AUTHENTICATIONFAILED] Authentication failed.'], ['a1 NO Authentication failed.'], ['a1 NO [AUTHORIZATIONFAILED] x']];
    }

    #[DataProvider('troubles')]
    public function test_trouble_is_not_a_wrong_password(string $answer): void
    {
        $this->expectExceptionObject(MailboxPasswordCheck::unavailable());
        $this->talk($answer);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function troubles(): array
    {
        return [
            'nothing' => [''],
            'banned or full' => ["* BYE Too many connections\r\n"],
            'no plain sign-in' => ["* OK ready\r\na1 BAD Unknown command\r\n"],
            'backend down' => [self::GREETING."a1 NO [UNAVAILABLE] Temporary authentication failure.\r\n"],
            'cut off' => [self::GREETING],
            'bye after the password' => [self::GREETING."* BYE shutting down\r\n"],
        ];
    }

    public function test_an_impossible_password_is_not_sent(): void
    {
        $check = new MailboxPasswordCheck;
        foreach (['', "a\0b", str_repeat('a', 256)] as $password) {
            $this->assertFalse($check->matches('info@a.test', $password));
        }
    }

    /**
     * @return array{bool, string} the answer and what was sent
     *
     * @throws ComailException
     */
    private function talk(string $server, string $password = 'sifre'): array
    {
        [$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($theirs, $server);
        stream_socket_shutdown($theirs, STREAM_SHUT_WR);
        $answer = (new MailboxPasswordCheck)->ask($ours, 'info@a.test', $password);
        fclose($ours);

        return [$answer, (string) stream_get_contents($theirs)];
    }
}
