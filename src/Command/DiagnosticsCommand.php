<?php

namespace App\Command;

use App\Services\Diagnostics;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(
    name: 'davis:diagnostics',
    description: 'Print the checks of the Diagnostics page, to paste in a bug report',
)]
class DiagnosticsCommand extends Command
{
    private const LABELS = [
        Diagnostics::DANGER => '<fg=red;options=bold>[DANGER] </>',
        Diagnostics::WARNING => '<fg=yellow;options=bold>[WARNING]</>',
        Diagnostics::OK => '<fg=green>[OK]     </>',
        Diagnostics::INFO => '<fg=cyan>[INFO]   </>',
    ];

    public function __construct(
        private Diagnostics $diagnostics,
        private TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            This command prints what the Diagnostics page of the dashboard shows, as plain text, so that
            it can be pasted in a bug report. It works when the dashboard does not.

            No password or secret is printed: the mail transport is reduced to its scheme and host, and
            the database URL is not shown. Have a look at the hostnames and addresses before posting it
            publicly anyway.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<options=bold>Davis diagnostics</>');

        foreach ($this->diagnostics->buckets() as $bucket) {
            $output->writeln(['', '<options=bold>'.$this->text($bucket['title']).'</>']);

            foreach ($bucket['checks'] as $check) {
                // The URL is built from the current request, and there is none here: it would
                // always read http://localhost/dav/
                if ('diagnostics.dav_endpoint' === $check['title']) {
                    continue;
                }

                $value = (string) $check['value'];
                $output->writeln(sprintf(
                    '  %s %s: %s',
                    self::LABELS[(string) $check['severity']] ?? '[?]      ',
                    $this->text((string) $check['title']),
                    str_starts_with($value, 'diagnostics.') ? $this->text($value) : OutputFormatter::escape($value),
                ));

                // What to do about it, only where there is something to do. `command` is the
                // command to run, or the error message when the check itself failed.
                if (in_array($check['severity'], [Diagnostics::DANGER, Diagnostics::WARNING], true)) {
                    if (null !== $check['fix']) {
                        $output->writeln('            '.$this->text($check['fix']));
                    }
                    if (null !== $check['command']) {
                        $output->writeln('            <fg=gray>> '.OutputFormatter::escape($check['command']).'</>');
                    }
                }
            }
        }

        $output->writeln([
            '',
            'Run from the command line: the PHP version and the permissions on the log directory are those of this user, which can differ from what the web server runs with.',
        ]);

        return self::SUCCESS;
    }

    /**
     * Always in English, whatever the locale of the install: these reports are read by someone else.
     */
    private function text(string $key): string
    {
        return OutputFormatter::escape($this->translator->trans($key, [], null, 'en'));
    }
}
