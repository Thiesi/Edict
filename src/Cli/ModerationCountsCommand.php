<?php

declare(strict_types=1);

namespace Edict\Cli;

use Edict\Content\Moderation;
use Edict\Services;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What the filters, reports and the admin noticed per reader account, for the
 * network's automatic sign-up: link-held, word-held, word-rejected, reported, removed,
 * banned. Until the network settles how it reads them, this is the way to.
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
            ->addOption('json', null, InputOption::VALUE_NONE, 'One JSON document, for scripts');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getOption('days');
        if (!is_string($days) || !ctype_digit($days) || (int) $days < 1 || (int) $days > Moderation::KEEP_DAYS) {
            $output->writeln('<error>--days must be a whole number from 1 to ' . Moderation::KEEP_DAYS . '.</error>');

            return self::INVALID;
        }
        $centralId = $input->getOption('central-id');
        $accounts = $this->services->get(Moderation::class)->counts((int) $days, is_string($centralId) && $centralId !== '' ? $centralId : null);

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
