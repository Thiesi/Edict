<?php

declare(strict_types=1);

namespace Edict\Tests\Auth;

use Edict\Auth\Accounts;
use Edict\Auth\OAuth\ProviderIdentity;
use Edict\Auth\SessionStore;
use Edict\Cli\LoginForgetCommand;
use Edict\Services;
use Edict\Tests\DbTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * login:forget, which Roanoke calls when a station account is deleted there.
 */
final class LoginForgetTest extends DbTestCase
{
    private const SUB = '6f1c0d52-0b7e-4a39-9d1e-3a2f5c1b7e44';

    /**
     * @return array{0: int, 1: string}
     */
    private function forget(string $provider = 'networkxxiii', string $id = self::SUB): array
    {
        $tester = new CommandTester(new LoginForgetCommand($this->service(Services::class)));
        $code = $tester->execute(['provider' => $provider, 'id' => $id]);

        return [$code, $tester->getDisplay()];
    }

    private function reader(string $provider = 'networkxxiii', string $subject = self::SUB): int
    {
        $id = $this->service(Accounts::class)->findOrCreate(new ProviderIdentity($provider, $subject, 'Ada'))['id'];
        $this->service(SessionStore::class)->create($id, SessionStore::READER_TTL);

        return $id;
    }

    private function rows(string $table, int $userId): int
    {
        $stmt = $this->pdo->prepare("SELECT count(*) FROM $table WHERE user_id = ?");
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function user(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT display_name, is_admin, deleted_at IS NOT NULL AS deleted FROM app_user WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    public function testAnAccountWithNoOtherLoginIsDeletedLikeSelfDeletion(): void
    {
        $id = $this->reader();

        [$code, $output] = $this->forget();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('networkxxiii ' . self::SUB . ': the account had no other login and was deleted', $output);
        self::assertSame(['display_name' => Accounts::DELETED_NAME, 'is_admin' => false, 'deleted' => true], $this->user($id));
        self::assertSame(0, $this->rows('user_identity', $id));
        self::assertSame(0, $this->rows('session', $id));
    }

    public function testAnAccountWithAnotherLoginKeepsItButLosesItsSessions(): void
    {
        $id = $this->reader();
        self::assertSame('linked', $this->service(Accounts::class)->link($id, new ProviderIdentity('google', 'g-1', 'Ada')));

        [$code, $output] = $this->forget();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('login removed, the account keeps its other logins', $output);
        self::assertSame(['display_name' => 'Ada', 'is_admin' => false, 'deleted' => false], $this->user($id));
        self::assertSame([['provider' => 'google', 'subject' => 'g-1']], $this->service(Accounts::class)->identities($id));
        self::assertSame(0, $this->rows('session', $id));
    }

    public function testTheAdminOnlyLosesTheLogin(): void
    {
        $insert = $this->pdo->query("INSERT INTO app_user (display_name, is_admin) VALUES ('owner', true) RETURNING id");
        self::assertNotFalse($insert);
        $admin = (int) $insert->fetchColumn();
        self::assertSame('added', $this->service(Accounts::class)->allowForAdmin('networkxxiii', self::SUB));
        $this->service(SessionStore::class)->create($admin, SessionStore::ADMIN_TTL);

        [$code, $output] = $this->forget();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('login removed from the admin account', $output);
        self::assertSame(['display_name' => 'owner', 'is_admin' => true, 'deleted' => false], $this->user($admin));
        self::assertSame([], $this->service(Accounts::class)->adminIdentities());
        self::assertSame(0, $this->rows('session', $admin));
    }

    public function testRepeatingItOrAnUnknownAccountIsNothingToDo(): void
    {
        $other = $this->reader('networkxxiii', 'someone-else');
        $this->reader();
        self::assertSame(Command::SUCCESS, $this->forget()[0]);

        [$code, $output] = $this->forget();

        self::assertSame(Command::SUCCESS, $code, 'so the host can retry a call safely');
        self::assertStringContainsString('not known here, nothing to do', $output);
        self::assertSame(1, $this->rows('user_identity', $other));
    }

    public function testItRefusesAnUnknownProvider(): void
    {
        self::assertSame(Command::INVALID, $this->forget('facebook')[0]);
        self::assertSame(Command::INVALID, $this->forget('networkxxiii', '')[0]);
    }
}
