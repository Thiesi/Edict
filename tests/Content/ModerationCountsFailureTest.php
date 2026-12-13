<?php

declare(strict_types=1);

namespace Edict\Tests\Content;

use DI\ContainerBuilder;
use Edict\Cli\ModerationCountsCommand;
use Edict\Content\Moderation;
use Edict\Services;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A Roanoke job reads the counts every few minutes and must never take a failure for
 * zero counts: nothing on stdout, a message on stderr, a non-zero exit.
 */
final class ModerationCountsFailureTest extends TestCase
{
    public function testAnUnreachableDatabaseFailsLoudlyAndPrintsNothing(): void
    {
        $container = (new ContainerBuilder())->addDefinitions([
            Moderation::class => static fn(): Moderation => throw new \PDOException('SQLSTATE[08006] could not connect to server'),
        ])->build();
        $tester = new CommandTester(new ModerationCountsCommand(new Services($container)));

        $code = $tester->execute(['--days' => '1', '--json' => true], ['capture_stderr_separately' => true]);

        self::assertSame(1, $code);
        self::assertSame('', $tester->getDisplay());
        self::assertSame('moderation:counts: the database could not be read (PDOException)' . PHP_EOL, $tester->getErrorOutput());
    }

    public function testABadWindowIsRefusedOnStderr(): void
    {
        $tester = new CommandTester(new ModerationCountsCommand(new Services((new ContainerBuilder())->build())));

        self::assertSame(2, $tester->execute(['--days' => '0', '--json' => true], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('--days must be a whole number', $tester->getErrorOutput());
    }
}
