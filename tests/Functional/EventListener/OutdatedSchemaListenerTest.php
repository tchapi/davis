<?php

namespace App\Tests\Functional\EventListener;

use App\EventListener\OutdatedSchemaListener;
use App\Tests\Functional\DavRequestTrait;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * These tests point Davis at throw-away SQLite databases, whatever engine the suite runs on:
 * the env() parameters are resolved again on every request (see WebDavTest).
 */
class OutdatedSchemaListenerTest extends WebTestCase
{
    use DavRequestTrait;

    private string $database;

    /** @var array<non-empty-string, string|false> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        $this->database = sys_get_temp_dir().'/davis-schema-'.bin2hex(random_bytes(4)).'.db';

        $this->setEnv('DATABASE_DRIVER', 'sqlite');
        $this->setEnv('DATABASE_URL', 'sqlite:///'.$this->database);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->previousEnv as $name => $value) {
            if (false === $value) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);
            } else {
                $_ENV[$name] = $_SERVER[$name] = $value;
                putenv($name.'='.$value);
            }
        }

        @unlink($this->database);
    }

    /**
     * @param non-empty-string $name
     */
    private function setEnv(string $name, string $value): void
    {
        $this->previousEnv[$name] ??= getenv($name);
        $_ENV[$name] = $_SERVER[$name] = $value;
        putenv($name.'='.$value);
    }

    /**
     * What a DAV client or curl gets: they don't ask for HTML.
     */
    private function assertTellsToMigrate(KernelBrowser $client): void
    {
        $this->assertResponseStatusCodeSame(503);
        $this->assertResponseHeaderSame('Content-Type', 'text/plain; charset=utf-8');
        $this->assertSame(OutdatedSchemaListener::MESSAGE, $client->getResponse()->getContent());
        $this->assertStringContainsString('bin/console doctrine:migrations:migrate', OutdatedSchemaListener::MESSAGE);
    }

    public function testAnEmptyDatabaseTellsToRunTheMigrations(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/', [], [], ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']);
        $this->assertResponseStatusCodeSame(503);
        $this->assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        $this->assertSelectorTextContains('.alert-danger .alert-heading', 'The database is not up to date');
        $this->assertSame('bin/console doctrine:migrations:migrate', $crawler->filter('.alert-danger pre code')->first()->text());

        // No Accept header, or one without HTML in it
        $client->request('GET', '/');
        $this->assertTellsToMigrate($client);

        $client->request('GET', '/', [], [], ['HTTP_ACCEPT' => '*/*']);
        $this->assertTellsToMigrate($client);

        static::requestDav($client, 'PROPFIND', '/dav/', 'test_user:password');
        $this->assertTellsToMigrate($client);
    }

    /**
     * sabre/dav catches what its backends throw and answers with a 500 of its own. Here the
     * schema is complete except for a table only sabre reads, and only once the user is logged in.
     */
    public function testATableMissingInsideSabreTellsToRunTheMigrationsToo(): void
    {
        passthru(sprintf('APP_ENV=test php "%s/bin/console" doctrine:migrations:migrate --no-interaction --quiet', dirname(__DIR__, 3)), $exitCode);
        $this->assertSame(0, $exitCode, 'The migrations must run on the throw-away database');

        $pdo = new \PDO('sqlite:'.$this->database);
        $pdo->prepare('INSERT INTO users (username, digesta1) VALUES (?, ?)')->execute(['someone', password_hash('secret', PASSWORD_DEFAULT)]);
        $pdo->prepare('INSERT INTO principals (uri, email, displayname, is_main, is_admin) VALUES (?, ?, ?, 1, 0)')->execute(['principals/someone', 'someone@example.org', 'Someone']);

        $client = static::createClient();

        static::requestDav($client, 'PROPFIND', '/dav/calendars/someone/', 'someone:secret');
        $this->assertResponseStatusCodeSame(207);

        $pdo->exec('DROP TABLE calendarinstances');

        static::requestDav($client, 'PROPFIND', '/dav/calendars/someone/', 'someone:secret');
        $this->assertTellsToMigrate($client);

        // Not being logged in is still a 401: nothing has touched the missing table yet
        static::requestDav($client, 'PROPFIND', '/dav/calendars/someone/');
        $this->assertResponseStatusCodeSame(401);
    }

    /**
     * @dataProvider exceptions
     */
    public function testWhichErrorsMeanAnOutdatedSchema(string $kind, string $sqlState, string $message, bool $expected): void
    {
        $pdo = new \PDOException($message);
        // PDO sets the SQLSTATE as a string code, which the constructor does not accept
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($pdo, $sqlState);
        $exception = match ($kind) {
            'pdo' => $pdo,
            'dbal table' => self::dbalException(TableNotFoundException::class),
            'dbal column' => self::dbalException(InvalidFieldNameException::class),
            'dbal connection' => self::dbalException(ConnectionException::class),
            'wrapped' => new \RuntimeException('Wrapped', 0, self::dbalException(TableNotFoundException::class)),
            default => new \RuntimeException($message),
        };

        $this->assertSame($expected, OutdatedSchemaListener::isOutdatedSchema($exception));
    }

    /**
     * DBAL's exceptions are built by the driver, their constructor is internal.
     *
     * @template T of \Throwable
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function dbalException(string $class): \Throwable
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    /**
     * Scalars only: with process isolation the data has to be serialised, and exceptions cannot be.
     */
    public static function exceptions(): iterable
    {
        yield 'DBAL, missing table' => ['dbal table', '', 'whatever', true];
        yield 'DBAL, missing column' => ['dbal column', '', 'whatever', true];
        yield 'wrapped in another exception' => ['wrapped', '', 'whatever', true];
        yield 'MySQL, missing table' => ['pdo', '42S02', "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'davis.calendars' doesn't exist", true];
        yield 'MySQL, missing column' => ['pdo', '42S22', "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x' in 'field list'", true];
        yield 'PostgreSQL, missing table' => ['pdo', '42P01', 'SQLSTATE[42P01]: Undefined table: 7 ERROR: relation "calendars" does not exist', true];
        yield 'PostgreSQL, missing column' => ['pdo', '42703', 'SQLSTATE[42703]: Undefined column: 7 ERROR: column "x" does not exist', true];
        yield 'SQLite, missing table' => ['pdo', 'HY000', 'SQLSTATE[HY000]: General error: 1 no such table: calendars', true];
        yield 'SQLite, missing column' => ['pdo', 'HY000', 'SQLSTATE[HY000]: General error: 1 no such column: x', true];

        yield 'database unreachable' => ['dbal connection', '', 'whatever', false];
        yield 'duplicate key' => ['pdo', '23000', 'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry', false];
        yield 'SQLite, other general error' => ['pdo', 'HY000', 'SQLSTATE[HY000]: General error: 5 database is locked', false];
        yield 'anything else' => ['other', '', 'Nope', false];
    }
}
