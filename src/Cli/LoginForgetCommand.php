<?php

declare(strict_types=1);

namespace Edict\Cli;

use Edict\Auth\Accounts;
use Edict\Auth\OAuth\ProviderRegistry;
use Edict\Mail\SecurityNotice;
use Edict\Services;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Called by the host when a provider account is deleted there, above all a
 * station account (nx-account on Roanoke). Safe to repeat: an account Edict
 * doesn't know is "nothing to do", so a failed call can simply be retried.
 */
#[AsCommand(name: 'login:forget', description: 'Forget a provider account deleted at the provider; deletes the Edict account if that was its only login')]
final class LoginForgetCommand extends Command
{
    public function __construct(private readonly Services $services)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('provider', InputArgument::REQUIRED, implode(' or ', ProviderRegistry::NAMES))
            ->addArgument('id', InputArgument::REQUIRED, 'The account\'s provider ID (the ID token\'s "sub")');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $provider = $input->getArgument('provider');
        $id = $input->getArgument('id');
        if (!is_string($provider) || !is_string($id) || !in_array($provider, ProviderRegistry::NAMES, true) || $id === '') {
            $output->writeln('<error>Usage: login:forget <' . implode('|', ProviderRegistry::NAMES) . '> <id></error>');

            return self::INVALID;
        }

        $result = $this->services->get(Accounts::class)->forget($provider, $id);
        if ($result === 'admin') {
            $this->services->get(SecurityNotice::class)->record(
                "The admin's $provider login was removed because the account was deleted at the provider, and every admin session ended",
            );
        }

        $output->writeln("$provider $id: " . match ($result) {
            'unknown' => 'not known here, nothing to do',
            'deleted' => 'the account had no other login and was deleted',
            'unlinked' => 'login removed, the account keeps its other logins; its sessions ended',
            'admin' => 'login removed from the admin account; all admin sessions ended',
        });

        return self::SUCCESS;
    }
}
