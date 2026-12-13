<?php

declare(strict_types=1);

namespace Edict\Cli;

use Edict\Content\Moderation;
use Edict\Services;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What the filters, reports and the admin noticed per reader account, for the
 * network's automatic sign-up. A Roanoke job reads it every few minutes with --json,
 * so the JSON shape below is an interface: add fields, never change or drop one.
 */
#[AsCommand(name: 'moderation:counts', description: 'Show per-account counts of filter hits, reports, removals and bans')]
final class ModerationCountsCommand extends Command
{
    public function __construct(private readonly Services $services)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Count the last this many days (at most ' . Moderation::KEEP_DAYS . ')', '30')
            ->addOption('central-id', null, InputOption::VALUE_REQUIRED, 'Only the account that signs in with this NETWORK XXIII ID (its sub)')
            ->addOption('central-only', null, InputOption::VALUE_NONE, 'Leave out accounts without a NETWORK XXIII login')
            ->addOption('json', null, InputOption::VALUE_NONE, 'One JSON document, for scripts')
            ->setHelp(<<<'HELP'
                Counts per reader account (never the admin) in the last --days days:

                  link-held      comments with a link held because the account is younger than 7 days
                  word-held      comments held by the word filter
                  word-rejected  comments refused by the word filter
                  reported       reports against the account's comments, counting only a reader's
                                 first report against this author while their reports are still open
                  removed        comments the admin removed
                  banned         bans by the admin

                Without --central-id, only accounts with something counted are listed. Events
                are kept 90 days. With --json, stdout is exactly one document:

                  {"days": 7,
                   "accounts": [{"central_id": "<NETWORK XXIII sub>" or null,
                                 "account": <Edict account ID>,
                                 "created": "<account creation, ISO 8601 UTC>",
                                 "counts": {"link-held": 0, "word-held": 0, "word-rejected": 0,
                                            "reported": 0, "removed": 0, "banned": 0}}]}

                Fields may be added, never changed or dropped. If the database can't be read,
                the exit code is 1, a short message goes to stderr, and stdout stays empty:
                use stdout only on exit code 0. Needs only the database and shared/.env.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getOption('days');
        if (!is_string($days) || !ctype_digit($days) || (int) $days < 1 || (int) $days > Moderation::KEEP_DAYS) {
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln('<error>--days must be a whole number from 1 to ' . Moderation::KEEP_DAYS . '.</error>');

            return self::INVALID;
        }
        $centralId = $input->getOption('central-id');
        try {
            $accounts = $this->services->get(Moderation::class)->counts(
                (int) $days,
                is_string($centralId) && $centralId !== '' ? $centralId : null,
                $input->getOption('central-only') === true,
            );
        } catch (\Throwable $e) {
            // Nothing on stdout: a script must not take a failure for zero counts.
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln('moderation:counts: the database could not be read (' . $e::class . ')');

            return self::FAILURE;
        }

        if ($input->getOption('json') === true) {
            $output->writeln((string) json_encode(['days' => (int) $days, 'accounts' => array_map(static fn(array $a): array => [
                'central_id' => $a['centralId'],
                'account' => $a['userId'],
                'created' => gmdate('c', $a['created']),
                'counts' => $a['counts'],
            ], $accounts)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($accounts === []) {
            $output->writeln(is_string($centralId) && $centralId !== '' ? 'No reader account signs in with that NETWORK XXIII ID.' : "Nothing counted in the last $days days.");

            return self::SUCCESS;
        }
        $output->writeln('account  central-id                            created     ' . implode('  ', Moderation::KINDS));
        foreach ($accounts as $a) {
            $counts = array_map(static fn(string $kind): string => str_pad((string) $a['counts'][$kind], strlen($kind)), Moderation::KINDS);
            $output->writeln(sprintf('%-8d %-37s %s  %s', $a['userId'], $a['centralId'] ?? '-', gmdate('Y-m-d', $a['created']), implode('  ', $counts)));
        }

        return self::SUCCESS;
    }
}
