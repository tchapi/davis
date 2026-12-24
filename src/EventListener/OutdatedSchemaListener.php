<?php

namespace App\EventListener;

use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * A missing table or column means the migrations were not run, after an install or an update.
 * Instead of a bare 500, we say so and give the command.
 *
 * Browsers get a page, everything else (DAV clients, curl, health checks) gets plain text. The
 * page must not need the database, and if it cannot be rendered the plain text is sent instead.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION)]
final class OutdatedSchemaListener
{
    public const MESSAGE = <<<'TXT'
        The database schema is not up to date: a table or a column that Davis needs is missing.

        Run the migrations, then try again:

            bin/console doctrine:migrations:migrate

        With Docker:

            docker exec -it davis sh -c "APP_ENV=prod bin/console doctrine:migrations:migrate --no-interaction"

        TXT;

    public function __construct(private LoggerInterface $logger, private Environment $twig)
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        if (!self::isOutdatedSchema($exception)) {
            return;
        }

        $this->logger->critical('The database schema is not up to date, run "bin/console doctrine:migrations:migrate": '.$exception->getMessage());

        $response = new Response(self::MESSAGE, Response::HTTP_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/plain; charset=utf-8']);

        if (in_array('text/html', $event->getRequest()->getAcceptableContentTypes(), true)) {
            try {
                $response = new Response($this->twig->render('outdated_schema.html.twig'), Response::HTTP_SERVICE_UNAVAILABLE);
            } catch (\Throwable $e) {
                $this->logger->error('The "database not up to date" page could not be rendered: '.$e->getMessage());
            }
        }

        $event->setResponse($response);
    }

    public static function isOutdatedSchema(\Throwable $exception): bool
    {
        for ($e = $exception; null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof TableNotFoundException || $e instanceof InvalidFieldNameException) {
                return true;
            }

            // sabre/dav's backends use PDO directly, so theirs don't go through DBAL.
            // MySQL: 42S02 (table), 42S22 (column). PostgreSQL: 42P01, 42703. SQLite has no
            // code of its own for these (HY000), only the message.
            if ($e instanceof \PDOException && (
                in_array((string) $e->getCode(), ['42S02', '42S22', '42P01', '42703'], true)
                || 1 === preg_match('/no such (table|column)/', $e->getMessage())
            )) {
                return true;
            }
        }

        return false;
    }
}
