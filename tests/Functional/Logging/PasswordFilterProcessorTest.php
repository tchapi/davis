<?php

declare(strict_types=1);

namespace App\Tests\Functional\Logging;

use App\Logging\Monolog\PasswordFilterProcessor;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * DAV exceptions are logged with their trace as context. When PHP keeps the arguments of each
 * frame (zend.exception_ignore_args off, the built-in default), the frames of the HTTP kernel
 * hold the Request, and its string form has the Authorization header and the password in it.
 */
class PasswordFilterProcessorTest extends TestCase
{
    private const PASSWORD = 's3cr3t-p4ssw0rd';

    private static function request(): Request
    {
        return Request::create('/dav/calendars/jane/default/gone.ics', 'DELETE', server: [
            'PHP_AUTH_USER' => 'jane',
            'PHP_AUTH_PW' => self::PASSWORD,
        ]);
    }

    private static function format(array $context): string
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, '[404]: Sabre\DAV\Exception\NotFound', $context);

        return (new LineFormatter())->format((new PasswordFilterProcessor())($record));
    }

    public function testTheRequestWouldLeakCredentialsIfItWereLogged(): void
    {
        // Guards the tests below: if this stops holding, they no longer prove anything
        $this->assertStringContainsString(self::PASSWORD, (string) self::request());
        $this->assertStringContainsString(base64_encode('jane:'.self::PASSWORD), (string) self::request());
    }

    public function testArgumentsAreRemovedFromEveryFrameOfATrace(): void
    {
        $trace = [
            ['file' => 'Server.php', 'line' => 253, 'function' => 'invokeMethod', 'class' => 'Sabre\DAV\Server', 'type' => '->', 'args' => ['DELETE']],
            ['file' => 'HttpKernel.php', 'line' => 183, 'function' => 'handleRaw', 'class' => 'Symfony\Component\HttpKernel\HttpKernel', 'type' => '->', 'args' => [self::request(), 1]],
            ['file' => 'Kernel.php', 'line' => 182, 'function' => 'handle', 'class' => 'Symfony\Component\HttpKernel\Kernel', 'type' => '->', 'args' => [self::request(), 1, true]],
            ['file' => 'BasicAuth.php', 'line' => 40, 'function' => 'someFutureFunction', 'args' => ['jane', self::PASSWORD]],
        ];

        $line = self::format($trace);

        $this->assertStringNotContainsString(self::PASSWORD, $line);
        $this->assertStringNotContainsString(base64_encode('jane:'.self::PASSWORD), $line);
        $this->assertStringNotContainsString('Authorization', $line);
        // The trace itself is still there to debug with
        $this->assertStringContainsString('handleRaw', $line);
        $this->assertStringContainsString('HttpKernel.php', $line);
    }

    public function testARealTraceIsRedacted(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $trace = (static fn (Request $request, string $password): array => (new \RuntimeException())->getTrace())(self::request(), self::PASSWORD);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $this->assertArrayHasKey('args', $trace[0], 'PHP was expected to record the arguments of the frame');
        $this->assertStringNotContainsString(self::PASSWORD, self::format($trace));
    }

    public function testCredentialKeysAreRedactedWhereverTheyAre(): void
    {
        $line = self::format([
            'password' => self::PASSWORD,
            'headers' => ['Authorization' => 'Basic '.base64_encode('jane:'.self::PASSWORD), 'X-Davis-API-Token' => self::PASSWORD],
            'server' => ['PHP_AUTH_USER' => 'jane', 'PHP_AUTH_PW' => self::PASSWORD, 'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('jane:'.self::PASSWORD)],
        ]);

        $this->assertStringNotContainsString(self::PASSWORD, $line);
        $this->assertStringNotContainsString(base64_encode('jane:'.self::PASSWORD), $line);
        $this->assertStringContainsString('jane', $line);
    }

    public function testAnArgsKeyOutsideOfAStackFrameIsKept(): void
    {
        $this->assertStringContainsString('--dry-run', self::format(['command' => 'davis:app-key:prune', 'args' => ['--dry-run']]));
    }
}
