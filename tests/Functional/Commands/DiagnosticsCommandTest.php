<?php

declare(strict_types=1);

namespace App\Tests\Functional\Commands;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The output of this command is pasted in public bug reports.
 */
class DiagnosticsCommandTest extends KernelTestCase
{
    private function diagnostics(): string
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('davis:diagnostics'));
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        return $tester->getDisplay();
    }

    public function testItPrintsTheChecksOfTheDiagnosticsPage(): void
    {
        $output = $this->diagnostics();

        foreach (['Runtime', 'Database', 'Authentication', 'Scheduling and mail', 'Endpoints'] as $bucket) {
            $this->assertStringContainsString("\n".$bucket."\n", $output);
        }

        $this->assertMatchesRegularExpression('/Versions: Davis \S+ · sabre\/dav \S+ · PHP \S+/', $output);
        $this->assertStringContainsString('[OK]      Pending migrations: 0', $output);
        $this->assertStringContainsString('[INFO]    Method: Basic', $output);
        $this->assertStringContainsString('Enabled protocols: CalDAV · CardDAV', $output);

        // The test environment is not production: a warning comes with what to do about it
        $this->assertMatchesRegularExpression('/\[WARNING\] Environment: test.*\n {12}Davis is not running in production mode/', $output);
    }

    public function testEveryLabelIsTranslated(): void
    {
        $this->assertDoesNotMatchRegularExpression('/\bdiagnostics\.[a-z_.]+/', $this->diagnostics());
    }

    /**
     * There is no request on the command line, so the URL would always be http://localhost/dav/.
     */
    public function testTheDavEndpointIsLeftOut(): void
    {
        $output = $this->diagnostics();

        $this->assertStringNotContainsString('DAV endpoint', $output);
        $this->assertStringNotContainsString('http://localhost', $output);
    }

    public function testNoSecretIsPrinted(): void
    {
        $dsn = 'smtp://mailuser:s3cretMailPassword@smtp.example.org:587';
        $_ENV['MAILER_DSN'] = $_SERVER['MAILER_DSN'] = $dsn;
        putenv('MAILER_DSN='.$dsn);

        $output = $this->diagnostics();

        $this->assertStringContainsString('Mail transport: smtp://smtp.example.org', $output);
        $this->assertStringNotContainsString('s3cretMailPassword', $output);
        $this->assertStringNotContainsString('mailuser', $output);

        // Neither the database credentials (davis:davis in the CI) nor the API key or the app secret
        $this->assertStringNotContainsString('davis:davis', $output);
        $this->assertStringNotContainsString($_ENV['APP_SECRET'], $output);
        $this->assertStringNotContainsString($_ENV['API_KEY'], $output);
    }
}
