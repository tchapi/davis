<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Services\Diagnostics;
use App\Services\UpdateChecker;
use App\Version;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The page is only worth having if a check turns red when its condition holds, so each one is
 * driven here into the state it is meant to report.
 */
class DiagnosticsTest extends KernelTestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private function diagnosticsWith(array $overrides = []): Diagnostics
    {
        self::bootKernel();
        $container = static::getContainer();

        $arguments = array_merge([
            'connection' => $container->get('doctrine')->getConnection(),
            'migrations' => $container->get('doctrine.migrations.dependency_factory'),
            'router' => $container->get(UrlGeneratorInterface::class),
            'updateChecker' => $this->updateChecker(null),
            'environment' => 'prod',
            'debug' => false,
            'logFilePath' => sys_get_temp_dir().'/davis-diagnostics/prod.log',
            'timezoneParameter' => 'Europe/Paris',
            'authMethod' => 'Basic',
            'authRealm' => 'SabreDAV',
            'calDAVEnabled' => true,
            'cardDAVEnabled' => true,
            'webDAVEnabled' => false,
            'webdavPublicDirWritable' => false,
            'inviteAddress' => 'no-reply@example.org',
            'mailerDsn' => 'smtp://smtp.example.org:587',
            'appKeysEnabled' => true,
            'adminAuthBypass' => 'false',
        ], $overrides);

        // Only for the default, writable path: some tests deliberately point somewhere unwritable
        $directory = \dirname($arguments['logFilePath']);
        if (str_starts_with($directory, sys_get_temp_dir()) && !is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        return new Diagnostics(...$arguments);
    }

    /**
     * Off when null, otherwise on and GitHub answers with that tag (or a 503 for an empty tag).
     */
    private function updateChecker(?string $latestTag): UpdateChecker
    {
        $response = '' === $latestTag
            ? new MockResponse('', ['http_code' => 503])
            : new MockResponse(json_encode(['tag_name' => $latestTag, 'html_url' => 'https://github.com/tchapi/davis/releases/tag/'.$latestTag], JSON_THROW_ON_ERROR));

        return new UpdateChecker(new MockHttpClient($response), new ArrayAdapter(), null !== $latestTag);
    }

    /**
     * @return array<string, array<string, string|null>> keyed by check title
     */
    private function checksOf(Diagnostics $diagnostics): array
    {
        $checks = [];
        foreach ($diagnostics->buckets() as $bucket) {
            foreach ($bucket['checks'] as $check) {
                $checks[(string) $check['title']] = $check;
            }
        }

        return $checks;
    }

    private function severityOf(Diagnostics $diagnostics, string $title): string
    {
        $checks = $this->checksOf($diagnostics);
        $this->assertArrayHasKey($title, $checks);
        $this->assertNotNull($checks[$title]['severity']);

        return $checks[$title]['severity'];
    }

    public function testAHealthyInstallReportsNothingToLookAt(): void
    {
        $diagnostics = $this->diagnosticsWith();

        // The test database is built by the migrations, so none of them are pending
        $this->assertSame(Diagnostics::OK, $this->severityOf($diagnostics, 'diagnostics.migrations'));
        $this->assertSame(Diagnostics::OK, $this->severityOf($diagnostics, 'diagnostics.log_file'));
        $this->assertSame(Diagnostics::OK, $this->severityOf($diagnostics, 'diagnostics.environment'));
        $this->assertSame(Diagnostics::OK, $this->severityOf($diagnostics, 'diagnostics.timezone'));
        $this->assertSame(Diagnostics::OK, $this->severityOf($diagnostics, 'diagnostics.accounts_without_email'));
        $this->assertSame(Diagnostics::OK, $this->severityOf($diagnostics, 'diagnostics.broken_subscriptions'));
    }

    public function testAnUnwritableLogDirectoryIsReported(): void
    {
        $diagnostics = $this->diagnosticsWith(['logFilePath' => '/this/path/does/not/exist/prod.log']);

        $this->assertSame(Diagnostics::DANGER, $this->severityOf($diagnostics, 'diagnostics.log_file'));
    }

    public function testLoggingToAStreamIsNotReported(): void
    {
        $diagnostics = $this->diagnosticsWith(['logFilePath' => 'php://stderr']);

        $this->assertSame(Diagnostics::OK, $this->severityOf($diagnostics, 'diagnostics.log_file'));
    }

    public function testRunningOutsideProductionIsReported(): void
    {
        $this->assertSame(
            Diagnostics::WARNING,
            $this->severityOf($this->diagnosticsWith(['environment' => 'dev', 'debug' => true]), 'diagnostics.environment')
        );
    }

    public function testATimezoneThatIsNotOneIsReported(): void
    {
        $this->assertSame(
            Diagnostics::DANGER,
            $this->severityOf($this->diagnosticsWith(['timezoneParameter' => 'Mars/Olympus_Mons']), 'diagnostics.timezone')
        );

        $this->assertSame(
            Diagnostics::WARNING,
            $this->severityOf($this->diagnosticsWith(['timezoneParameter' => '']), 'diagnostics.timezone')
        );
    }

    public function testLdapWithoutItsExtensionIsReported(): void
    {
        if (\extension_loaded('ldap')) {
            $this->markTestSkipped('ext-ldap is loaded here, so it cannot be reported as missing');
        }

        $this->assertSame(
            Diagnostics::DANGER,
            $this->severityOf($this->diagnosticsWith(['authMethod' => 'LDAP']), 'diagnostics.auth_extension')
        );
    }

    public function testBasicAuthDoesNotAskForAnExtension(): void
    {
        $this->assertSame(
            Diagnostics::OK,
            $this->severityOf($this->diagnosticsWith(['authMethod' => 'Basic']), 'diagnostics.auth_extension')
        );
    }

    public function testSchedulingWithoutASenderAddressIsReported(): void
    {
        $this->assertSame(
            Diagnostics::WARNING,
            $this->severityOf($this->diagnosticsWith(['inviteAddress' => null]), 'diagnostics.invite_address')
        );
    }

    public function testAMissingMailTransportIsReported(): void
    {
        $this->assertSame(
            Diagnostics::WARNING,
            $this->severityOf($this->diagnosticsWith(['mailerDsn' => null]), 'diagnostics.mailer')
        );
    }

    public function testNoProtocolEnabledIsReported(): void
    {
        $this->assertSame(
            Diagnostics::DANGER,
            $this->severityOf($this->diagnosticsWith([
                'calDAVEnabled' => false,
                'cardDAVEnabled' => false,
                'webDAVEnabled' => false,
            ]), 'diagnostics.protocols')
        );
    }

    /**
     * The count on the dashboard is what tells an administrator to look at all.
     */
    public function testTheAttentionCountFollowsTheChecks(): void
    {
        // Relative to the baseline: on SQLite the engine check warns on its own, by design.
        $baseline = $this->diagnosticsWith()->attentionCount();

        $this->assertSame($baseline + 1, $this->diagnosticsWith([
            'environment' => 'dev',
            'debug' => true,
        ])->attentionCount());

        $this->assertSame($baseline + 2, $this->diagnosticsWith([
            'environment' => 'dev',
            'debug' => true,
            'inviteAddress' => null,
        ])->attentionCount());
    }

    /**
     * Whatever the state, the page must not put a credential on screen.
     */
    public function testTheMailTransportNeverShowsItsCredentials(): void
    {
        $checks = $this->checksOf($this->diagnosticsWith([
            'mailerDsn' => 'smtp://someone:hunter2@smtp.example.org:587',
        ]));

        $this->assertStringNotContainsString('hunter2', (string) $checks['diagnostics.mailer']['value']);
        $this->assertStringNotContainsString('someone', (string) $checks['diagnostics.mailer']['value']);
        $this->assertSame('smtp://smtp.example.org', $checks['diagnostics.mailer']['value']);
    }

    public function testActiveAppKeysAreCounted(): void
    {
        // The fixtures hold one active key and one revoked key
        $check = $this->checksOf($this->diagnosticsWith())['diagnostics.app_keys'];

        $this->assertSame('1', $check['value']);
        $this->assertSame(Diagnostics::INFO, $check['severity']);
        $this->assertSame('/app-keys/', $check['link']);
        $this->assertStringNotContainsString('app-secret', json_encode($check, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('$2y$', json_encode($check, JSON_THROW_ON_ERROR));
    }

    public function testAppKeysTurnedOff(): void
    {
        $check = $this->checksOf($this->diagnosticsWith(['appKeysEnabled' => false]))['diagnostics.app_keys'];

        $this->assertSame('diagnostics.value.disabled', $check['value']);
        $this->assertSame('APP_KEYS_ENABLED=true', $check['command']);
        $this->assertNull($check['link'], 'There is no page to link to');
    }

    public function testTheAuthBypassIsShownWhenOn(): void
    {
        $diagnostics = $this->diagnosticsWith(['adminAuthBypass' => 'true']);
        $check = $this->checksOf($diagnostics)['diagnostics.admin_auth_bypass'];

        $this->assertSame('diagnostics.value.enabled', $check['value']);
        $this->assertSame(Diagnostics::INFO, $check['severity'], 'A deliberate setup behind a proxy is nothing to fix');
        // Relative to the baseline: on SQLite the engine check warns on its own, by design.
        $this->assertSame($this->diagnosticsWith()->attentionCount(), $diagnostics->attentionCount());
    }

    public function testAnAuthBypassValueThatIsIgnoredIsReported(): void
    {
        // The access rule compares to the exact string "true"
        foreach (['True', '1', 'yes'] as $value) {
            $check = $this->checksOf($this->diagnosticsWith(['adminAuthBypass' => $value]))['diagnostics.admin_auth_bypass'];

            $this->assertSame(Diagnostics::WARNING, $check['severity'], $value);
            $this->assertSame($value, $check['value']);
        }
    }

    public function testTheUpdateCheckIsOffByDefaultAndSaysHowToTurnItOn(): void
    {
        $check = $this->checksOf($this->diagnosticsWith())['diagnostics.update'];

        $this->assertSame(Diagnostics::INFO, $check['severity']);
        $this->assertSame('diagnostics.value.disabled', $check['value']);
        $this->assertSame('UPDATE_CHECK_ENABLED=true', $check['command']);
        $this->assertSame(UpdateChecker::RELEASES_URL, $check['link'], 'Releases are discoverable even with the check off');
    }

    public function testANewerReleaseIsSomethingToLookAt(): void
    {
        $diagnostics = $this->diagnosticsWith(['updateChecker' => $this->updateChecker('v99.0.0')]);
        $check = $this->checksOf($diagnostics)['diagnostics.update'];

        $this->assertSame(Diagnostics::WARNING, $check['severity']);
        $this->assertSame('v'.Version::VERSION.' → v99.0.0', $check['value']);
        $this->assertSame('https://github.com/tchapi/davis/releases/tag/v99.0.0', $check['link'], 'The link goes to the release notes');
        $this->assertSame($this->diagnosticsWith()->attentionCount() + 1, $diagnostics->attentionCount());
    }

    public function testTheCurrentReleaseIsFine(): void
    {
        $diagnostics = $this->diagnosticsWith(['updateChecker' => $this->updateChecker('v'.Version::VERSION)]);
        $check = $this->checksOf($diagnostics)['diagnostics.update'];

        $this->assertSame(Diagnostics::OK, $check['severity']);
        $this->assertSame('v'.Version::VERSION, $check['value']);
        $this->assertSame($this->diagnosticsWith()->attentionCount(), $diagnostics->attentionCount());
    }

    /**
     * No network must not turn into a red line, nor take the page down.
     */
    public function testGithubBeingUnreachableIsOnlyInformation(): void
    {
        $diagnostics = $this->diagnosticsWith(['updateChecker' => $this->updateChecker('')]);
        $check = $this->checksOf($diagnostics)['diagnostics.update'];

        $this->assertSame(Diagnostics::INFO, $check['severity']);
        $this->assertSame('diagnostics.value.unknown', $check['value']);
        $this->assertSame(UpdateChecker::RELEASES_URL, $check['link']);
        $this->assertSame($this->diagnosticsWith()->attentionCount(), $diagnostics->attentionCount());
    }
}
