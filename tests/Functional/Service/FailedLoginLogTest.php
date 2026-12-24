<?php

declare(strict_types=1);

namespace App\Tests\Services;

use App\Tests\Functional\Double\AcceptAllAuth;
use App\Tests\Functional\Double\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Sabre\HTTP\Request as SabreRequest;
use Sabre\HTTP\Response as SabreResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The line is meant to be matched by fail2ban, which bans the address it finds in it.
 */
class FailedLoginLogTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    /**
     * @return list<string>
     */
    private function messagesFor(?string $userPass, ?Request $request = null): array
    {
        $backend = new AcceptAllAuth();
        $backend->setFailedLoginLogger($logger = new RecordingLogger(), $stack = new RequestStack());
        $stack->push($request ?? Request::create('/dav/', 'PROPFIND', server: ['REMOTE_ADDR' => '203.0.113.7']));

        $headers = null === $userPass ? [] : ['Authorization' => 'Basic '.base64_encode($userPass)];
        $backend->check(new SabreRequest('PROPFIND', '/dav/', $headers), new SabreResponse());

        foreach ($logger->records as $record) {
            $this->assertSame('warning', $record['level']);
        }

        return array_column($logger->records, 'message');
    }

    public function testARefusedLoginIsLoggedWithTheAddress(): void
    {
        // An empty password is refused before any backend is asked
        $this->assertSame(['Failed DAV login from 203.0.113.7 for "alice"'], $this->messagesFor('alice:'));
    }

    public function testAnAcceptedLoginIsNotLogged(): void
    {
        $this->assertSame([], $this->messagesFor('alice:password'));
    }

    /**
     * Every client starts with a request without credentials, to learn that it needs some.
     */
    public function testARequestWithoutCredentialsIsNotLogged(): void
    {
        $this->assertSame([], $this->messagesFor(null));
    }

    public function testTheAddressIsTheClientsBehindATrustedProxy(): void
    {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/dav/', 'PROPFIND', server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.23']);

        $this->assertSame(['Failed DAV login from 198.51.100.23 for "alice"'], $this->messagesFor('alice:', $request));
    }

    public function testAForgedForwardedHeaderIsIgnoredWithoutATrustedProxy(): void
    {
        $request = Request::create('/dav/', 'PROPFIND', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '198.51.100.23']);

        $this->assertSame(['Failed DAV login from 203.0.113.7 for "alice"'], $this->messagesFor('alice:', $request));
    }

    /**
     * The username is the client's to choose: it comes last, so that it cannot pass for the address.
     */
    public function testTheUsernameCannotPassForAnotherAddress(): void
    {
        $message = $this->messagesFor('x" from 198.51.100.23 for "bob:')[0] ?? '';

        $this->assertStringStartsWith('Failed DAV login from 203.0.113.7 for "', $message);
        $this->assertSame(1, preg_match('/^Failed DAV login from (\S+) for "/', $message, $matches));
        $this->assertSame('203.0.113.7', $matches[1]);
    }

    public function testALogThatCannotBeWrittenDoesNotBreakTheAnswer(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                throw new \UnexpectedValueException('The stream or file "/dev/stdout" could not be opened');
            }
        };
        $backend = new AcceptAllAuth();
        $backend->setFailedLoginLogger($logger, new RequestStack());

        $result = $backend->check(new SabreRequest('PROPFIND', '/dav/', ['Authorization' => 'Basic '.base64_encode('alice:')]), new SabreResponse());

        $this->assertFalse($result[0]);
    }

    public function testAVeryLongUsernameIsCut(): void
    {
        $message = $this->messagesFor(str_repeat('a', 5000).':')[0] ?? '';

        $this->assertStringStartsWith('Failed DAV login from 203.0.113.7 for "aaa', $message);
        $this->assertLessThan(160, strlen($message));
    }
}
