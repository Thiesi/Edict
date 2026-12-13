<?php

declare(strict_types=1);

namespace Edict\Tests\Content;

use Edict\Auth\Accounts;
use Edict\Auth\AdminAccount;
use Edict\Auth\OAuth\ProviderIdentity;
use Edict\Auth\SessionStore;
use Edict\Cli\ModerationCountsCommand;
use Edict\Content\Body;
use Edict\Content\Moderation;
use Edict\Services;
use Edict\Tests\DbTestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Against link spam from new accounts: links from young accounts wait, readers report,
 * and what was noticed is counted per account.
 */
final class ModerationFlowTest extends DbTestCase
{
    private const SESSION = 'edict_session';
    private const CENTRAL_ID = '6f1c0d52-0b7e-4a39-9d1e-3a2f5c1b7e44';

    private int $article;

    protected function setUp(): void
    {
        parent::setUp();
        $stmt = $this->pdo->prepare(
            "INSERT INTO article (kind, slug, lang, title, body_json, status, published_at, created_at, updated_at)
             VALUES ('article', 'talk', 'en', 'Talk', ?, 'published', to_timestamp(?), now(), now()) RETURNING id",
        );
        $stmt->execute([Body::EMPTY, $this->clock->now() - 86400]);
        $this->article = (int) $stmt->fetchColumn();
    }

    /**
     * @return array{id: int, cookies: array<string, string>, csrf: string}
     */
    private function reader(string $name, int $ageDays = 30): array
    {
        $insert = $this->pdo->prepare('INSERT INTO app_user (display_name, created_at) VALUES (?, to_timestamp(?)) RETURNING id');
        $insert->execute([$name, $this->clock->now() - $ageDays * 86400]);

        return $this->signIn((int) $insert->fetchColumn());
    }

    /**
     * @return array{id: int, cookies: array<string, string>, csrf: string}
     */
    private function admin(): array
    {
        $this->service(AdminAccount::class)->create('sovereign', 'correct horse battery');
        $id = $this->pdo->query('SELECT id FROM app_user WHERE is_admin');
        self::assertNotFalse($id);

        return $this->signIn((int) $id->fetchColumn());
    }

    /**
     * @return array{id: int, cookies: array<string, string>, csrf: string}
     */
    private function signIn(int $userId): array
    {
        $sessions = $this->service(SessionStore::class);
        $token = $sessions->create($userId, 365 * 86400);
        $session = $sessions->load($token);
        self::assertNotNull($session);

        return ['id' => $userId, 'cookies' => [self::SESSION => $token], 'csrf' => $session->csrfToken];
    }

    /**
     * @param array{id: int, cookies: array<string, string>, csrf: string} $who
     */
    private function posted(array $who, string $body): int
    {
        $response = $this->post("/comments/{$this->article}", ['body' => $body, '_csrf' => $who['csrf']], $who['cookies']);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(1, preg_match('~#comment-([0-9]+)$~', $response->getHeaderLine('Location'), $match));

        return (int) ($match[1] ?? 0);
    }

    /**
     * @param array{id: int, cookies: array<string, string>, csrf: string} $who
     */
    private function report(array $who, int $comment): ResponseInterface
    {
        return $this->post("/account/comments/$comment/report", ['_csrf' => $who['csrf']], $who['cookies']);
    }

    /**
     * @param array{id: int, cookies: array<string, string>, csrf: string} $admin
     */
    private function moderate(array $admin, int $id, string $action): ResponseInterface
    {
        return $this->post("/admin/comments/$id/$action", ['_csrf' => $admin['csrf'], 'back' => 'queue'], $admin['cookies']);
    }

    private function state(int $comment): string
    {
        $stmt = $this->pdo->prepare('SELECT state FROM comment WHERE id = ?');
        $stmt->execute([$comment]);

        return (string) $stmt->fetchColumn();
    }

    private function reports(int $comment): int
    {
        $stmt = $this->pdo->prepare('SELECT count(*) FROM comment_report WHERE comment_id = ?');
        $stmt->execute([$comment]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, int>
     */
    private function counted(int $userId): array
    {
        foreach ($this->service(Moderation::class)->counts(30) as $account) {
            if ($account['userId'] === $userId) {
                return array_filter($account['counts']);
            }
        }

        return [];
    }

    /**
     * @param array{id: int, cookies: array<string, string>, csrf: string}|null $who
     */
    private function page(?array $who = null): string
    {
        return (string) $this->get('/talk', $who === null ? [] : $who['cookies'])->getBody();
    }

    public function testANewAccountsLinksWaitForTheAdmin(): void
    {
        $fresh = $this->reader('Fresh', 1);
        $old = $this->reader('Old', Moderation::NEW_ACCOUNT_DAYS + 1);

        $spam = $this->posted($fresh, 'Cheap stuff at https://spam.example/buy now');
        $www = $this->posted($fresh, 'Or www.spam.example');
        $text = $this->posted($fresh, 'Just words, no address.');
        $fine = $this->posted($old, 'Source: https://example.org/paper');

        self::assertSame(['held', 'held', 'visible', 'visible'], array_map($this->state(...), [$spam, $www, $text, $fine]));
        self::assertSame(['link-held' => 2], $this->counted($fresh['id']));
        self::assertSame([], $this->counted($old['id']));
        self::assertStringContainsString('waiting for approval, only you see it', $this->page($fresh));
        self::assertStringNotContainsString('spam.example', $this->page($old));
        self::assertStringContainsString('from accounts younger than a week, they wait for approval', $this->page($fresh));
    }

    public function testAnApprovedNewAuthorsLinksAndTheAdminsAreNotHeld(): void
    {
        $fresh = $this->reader('Fresh', 0);
        $this->pdo->prepare('UPDATE app_user SET trusted = true WHERE id = ?')->execute([$fresh['id']]);
        $admin = $this->admin();

        self::assertSame('visible', $this->state($this->posted($fresh, 'https://example.org')));
        self::assertSame('visible', $this->state($this->posted($admin, 'https://example.org')));
    }

    public function testAnAccountMadeAtSignInIsNewForAWeek(): void
    {
        $account = $this->service(Accounts::class)->findOrCreate(new ProviderIdentity('google', 'g-1', 'Ada'));
        $moderation = $this->service(Moderation::class);

        self::assertTrue($moderation->isNewAccount($account['id']));
        $this->clock->advance(Moderation::NEW_ACCOUNT_DAYS * 86400 + 1);
        self::assertFalse($moderation->isNewAccount($account['id']));
    }

    public function testWordFilterHitsAreCounted(): void
    {
        $admin = $this->admin();
        $reader = $this->reader('Reader');
        $rules = ['comment_default' => 'open', 'comment_auto_close_days' => '0', 'comment_words' => 'casino', '_csrf' => $admin['csrf']];

        $this->post('/admin/comments/rules', $rules + ['comment_word_action' => 'hold'], $admin['cookies']);
        $this->posted($reader, 'casino night');
        $this->post('/admin/comments/rules', $rules + ['comment_word_action' => 'reject'], $admin['cookies']);
        self::assertSame(422, $this->post("/comments/{$this->article}", ['body' => 'casino', '_csrf' => $reader['csrf']], $reader['cookies'])->getStatusCode());

        self::assertSame(['word-held' => 1, 'word-rejected' => 1], $this->counted($reader['id']));
    }

    public function testReadersReportAndEnoughReportsHoldTheComment(): void
    {
        $author = $this->reader('Author');
        $comment = $this->posted($author, 'Buy my thing');
        $readers = [$this->reader('A'), $this->reader('B'), $this->reader('C')];
        self::assertStringContainsString('action="/account/comments/' . $comment . '/report"', $this->page($readers[0]));
        self::assertStringNotContainsString('/report"', $this->page($author), 'not one\'s own');
        self::assertStringNotContainsString('/report"', $this->page(), 'not signed out');

        $first = $this->report($readers[0], $comment);
        self::assertSame('/talk?done=comment-reported#comment-' . $comment, $first->getHeaderLine('Location'));
        self::assertStringContainsString('The comment was reported, and the admin will look at it.', (string) $this->get('/talk?done=comment-reported', $readers[0]['cookies'])->getBody());
        self::assertStringContainsString('<span class="comment-flag">reported</span>', $this->page($readers[0]));
        self::assertSame(303, $this->report($readers[0], $comment)->getStatusCode(), 'twice is fine');
        self::assertSame(1, $this->reports($comment));

        $admin = $this->admin();
        self::assertStringContainsString('reported by 1 reader', $this->page($admin));
        $queue = (string) $this->get('/admin/comments', $admin['cookies'])->getBody();
        self::assertStringContainsString('Reported by readers (1)', $queue);
        self::assertStringContainsString('action="/admin/comments/' . $comment . '/keep"', $queue);

        $this->report($readers[1], $comment);
        self::assertSame('visible', $this->state($comment));
        $this->report($readers[2], $comment);
        self::assertSame('held', $this->state($comment), Moderation::REPORTS_TO_HOLD . ' reports hold it');
        self::assertStringNotContainsString('Buy my thing', $this->page($readers[0]));
        $queue = (string) $this->get('/admin/comments', $admin['cookies'])->getBody();
        self::assertStringContainsString('Reported by readers (0)', $queue);
        self::assertStringContainsString('reported by 3 readers', $queue);
        self::assertSame(['reported' => 3], $this->counted($author['id']));

        $this->moderate($admin, $comment, 'approve');
        self::assertSame('visible', $this->state($comment));
        self::assertSame(0, $this->reports($comment), 'approving dismisses the reports');
    }

    public function testAnApprovedAuthorIsNotHeldByReports(): void
    {
        $author = $this->reader('Author');
        $this->pdo->prepare('UPDATE app_user SET trusted = true WHERE id = ?')->execute([$author['id']]);
        $comment = $this->posted($author, 'An opinion');

        foreach (['A', 'B', 'C', 'D'] as $name) {
            $this->report($this->reader($name), $comment);
        }

        self::assertSame('visible', $this->state($comment));
        self::assertSame(4, $this->reports($comment));
    }

    public function testWhatCannotBeReported(): void
    {
        $admin = $this->admin();
        $author = $this->reader('Author');
        $reader = $this->reader('Reader');
        $comment = $this->posted($author, 'Hello');
        $adminComment = $this->posted($admin, 'From the station');
        $held = $this->posted($this->reader('Fresh', 0), 'https://spam.example');

        self::assertSame(404, $this->report($author, $comment)->getStatusCode(), 'one\'s own');
        self::assertSame(404, $this->report($reader, $adminComment)->getStatusCode(), 'the admin\'s');
        self::assertSame(404, $this->report($reader, $held)->getStatusCode(), 'one not shown');
        self::assertSame(404, $this->report($reader, 999999)->getStatusCode());
        self::assertSame(404, $this->report($admin, $comment)->getStatusCode(), 'the admin removes instead');
        self::assertSame(403, $this->post("/account/comments/$comment/report", [], $reader['cookies'])->getStatusCode(), 'without the token');
        self::assertSame('/login', $this->post("/account/comments/$comment/report")->getHeaderLine('Location'));
        $this->pdo->prepare('UPDATE app_user SET banned_until = to_timestamp(?) WHERE id = ?')->execute([$this->clock->now() + 86400, $reader['id']]);
        self::assertSame(404, $this->report($reader, $comment)->getStatusCode(), 'not while banned');
        self::assertSame(0, $this->reports($comment));
    }

    public function testOneReaderReportsAtMostTwentyADay(): void
    {
        $author = $this->reader('Author');
        $reader = $this->reader('Reader');
        $comments = [];
        for ($i = 0; $i <= Moderation::REPORTS_PER_DAY; ++$i) {
            $this->clock->advance(700);
            $comments[] = $this->posted($author, "Comment $i");
        }

        foreach (array_slice($comments, 0, Moderation::REPORTS_PER_DAY) as $comment) {
            self::assertStringContainsString('done=comment-reported', $this->report($reader, $comment)->getHeaderLine('Location'));
        }
        $last = $comments[Moderation::REPORTS_PER_DAY];
        self::assertSame('/talk?done=report-limit#comment-' . $last, $this->report($reader, $last)->getHeaderLine('Location'));
        self::assertSame(0, $this->reports($last));

        $this->clock->advance(86400);
        self::assertStringContainsString('done=comment-reported', $this->report($reader, $last)->getHeaderLine('Location'));
    }

    public function testKeepRemoveAndBanAreCountedAndClearTheReports(): void
    {
        $admin = $this->admin();
        $author = $this->reader('Author');
        $reader = $this->reader('Reader');
        $kept = $this->posted($author, 'Fine');
        $removed = $this->posted($author, 'Not fine');
        $this->report($reader, $kept);
        $this->report($reader, $removed);

        self::assertSame(303, $this->moderate($admin, $kept, 'keep')->getStatusCode());
        self::assertSame(['visible', 0], [$this->state($kept), $this->reports($kept)]);
        $this->moderate($admin, $removed, 'delete');
        self::assertSame(['removed', 0], [$this->state($removed), $this->reports($removed)]);
        $this->moderate($admin, $kept, 'ban');

        self::assertSame(['reported' => 1, 'removed' => 1, 'banned' => 1], $this->counted($author['id']), 'the second report came while the first was open');
        self::assertSame([], $this->counted($admin['id']));
    }

    public function testOneReaderCountsOnceAgainstAnAuthorWhileTheirReportsAreOpen(): void
    {
        $admin = $this->admin();
        $author = $this->reader('Author');
        $other = $this->reader('Other');
        $reader = $this->reader('Reader');
        $comments = [$this->posted($author, 'One'), $this->posted($author, 'Two'), $this->posted($author, 'Three')];
        $elsewhere = $this->posted($other, 'Elsewhere');

        $this->report($reader, $comments[0]);
        $this->report($reader, $comments[1]);
        $this->report($reader, $elsewhere);
        self::assertSame(['reported' => 1], $this->counted($author['id']));
        self::assertSame(['reported' => 1], $this->counted($other['id']), 'another author counts on its own');
        self::assertSame(2, $this->reports($comments[0]) + $this->reports($comments[1]), 'both reports reach the admin');

        $this->moderate($admin, $comments[0], 'keep');
        $this->moderate($admin, $comments[1], 'keep');
        $this->report($reader, $comments[2]);
        self::assertSame(['reported' => 2], $this->counted($author['id']), 'once dealt with, a new report counts again');
        $this->report($this->reader('Second'), $comments[2]);
        self::assertSame(['reported' => 3], $this->counted($author['id']));
    }

    public function testADeletedAccountTakesItsReportsAndCountsAlong(): void
    {
        $author = $this->reader('Author');
        $reader = $this->reader('Reader');
        $comment = $this->posted($author, 'Hello');
        $this->report($reader, $comment);
        $accounts = $this->service(Accounts::class);

        $accounts->delete($reader['id']);
        self::assertSame(0, $this->reports($comment));
        $accounts->delete($author['id']);
        $stmt = $this->pdo->prepare('SELECT count(*) FROM moderation_event WHERE user_id = ?');
        $stmt->execute([$author['id']]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    /**
     * The NetWorkXXIII.de front page shows the feed's newest entries unreviewed: it
     * must only ever carry what the station wrote.
     */
    public function testReaderCommentsNeverReachTheFeed(): void
    {
        $this->posted($this->reader('Reader'), 'MARKER-7f3a https://spam.example');
        $this->posted($this->reader('Fresh', 0), 'MARKER-7f3a held');

        foreach (['/feed.atom', '/feed.atom?lang=en'] as $feed) {
            $xml = (string) $this->get($feed, [], ['Origin' => 'https://networkxxiii.de'])->getBody();
            self::assertStringContainsString('<title>Talk</title>', $xml, $feed);
            self::assertStringNotContainsString('MARKER-7f3a', $xml, $feed);
            self::assertStringNotContainsString('spam.example', $xml, $feed);
        }
    }

    public function testCountsAreKeptNinetyDaysAndReadByCentralId(): void
    {
        $account = $this->service(Accounts::class)->findOrCreate(new ProviderIdentity('networkxxiii', self::CENTRAL_ID, 'Ada'));
        $moderation = $this->service(Moderation::class);
        $moderation->record($account['id'], 'link-held');
        $this->clock->advance(40 * 86400);
        $moderation->record($account['id'], 'reported');

        $one = $moderation->counts(30, self::CENTRAL_ID);
        self::assertCount(1, $one);
        self::assertSame(['link-held' => 0, 'word-held' => 0, 'word-rejected' => 0, 'reported' => 1, 'removed' => 0, 'banned' => 0], $one[0]['counts']);
        self::assertSame(1, $moderation->counts(90, self::CENTRAL_ID)[0]['counts']['link-held']);
        self::assertSame([], $moderation->counts(30, 'someone-else'));

        $this->clock->advance(60 * 86400);
        $moderation->record($account['id'], 'removed');
        $stmt = $this->pdo->query('SELECT kind FROM moderation_event ORDER BY id');
        self::assertNotFalse($stmt);
        self::assertSame(['reported', 'removed'], $stmt->fetchAll(\PDO::FETCH_COLUMN), 'older than 90 days goes');

        $tester = new CommandTester(new ModerationCountsCommand($this->service(Services::class)));
        self::assertSame(0, $tester->execute(['--days' => '90', '--json' => true]));
        /** @var array{days: int, accounts: list<array{central_id: string|null, counts: array<string, int>}>} $json */
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(90, $json['days']);
        self::assertSame(self::CENTRAL_ID, $json['accounts'][0]['central_id']);
        self::assertSame(1, $json['accounts'][0]['counts']['removed']);
        self::assertSame(0, $tester->execute(['--central-id' => self::CENTRAL_ID]));
        self::assertStringContainsString(self::CENTRAL_ID, $tester->getDisplay());
        self::assertSame(2, $tester->execute(['--days' => '91']));

        $google = $this->service(Accounts::class)->findOrCreate(new ProviderIdentity('google', 'g-1', 'Bo'));
        $moderation->record($google['id'], 'link-held');
        self::assertSame(0, $tester->execute(['--json' => true]));
        self::assertStringContainsString('"central_id": null', $tester->getDisplay());
        self::assertSame(0, $tester->execute(['--json' => true, '--central-only' => true]));
        self::assertStringNotContainsString('"central_id": null', $tester->getDisplay());
        self::assertStringContainsString(self::CENTRAL_ID, $tester->getDisplay());
    }
}
