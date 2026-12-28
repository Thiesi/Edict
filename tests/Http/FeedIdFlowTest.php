<?php

declare(strict_types=1);

namespace Edict\Tests\Http;

use Edict\Tests\Content\Doc;
use Edict\Tests\DbTestCase;

/**
 * A site whose address changed, here only its spelling, and that keeps its feed ids.
 */
final class FeedIdFlowTest extends DbTestCase
{
    private const KEPT = 'http://LocalHost:8080';

    protected function extraEnv(): array
    {
        return ['FEED_ID_BASE' => self::KEPT];
    }

    public function testOnlyTheIdsKeepTheEarlierAddress(): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO article (kind, slug, lang, title, teaser, body_json, status, published_at, created_at, updated_at)
             VALUES ('article', 'first', 'en', 'First', '', ?, 'published', to_timestamp(?), now(), now()) RETURNING id",
        );
        $stmt->execute([Doc::text('Text.'), $this->clock->now() - 3600]);
        $id = (int) $stmt->fetchColumn();
        $this->pdo->exec("INSERT INTO tag (slug, name) VALUES ('news', 'News')");
        $this->pdo->prepare('INSERT INTO article_tag (article_id, tag_id) SELECT ?, id FROM tag')->execute([$id]);

        foreach (['/feed.atom', '/feed.atom?lang=en', '/tag/news/feed.atom'] as $path) {
            $body = (string) $this->get($path)->getBody();

            self::assertStringContainsString('<id>' . self::KEPT . $path . '</id>', $body, $path);
            self::assertStringContainsString('<id>' . self::KEPT . '/#article-' . $id . '</id>', $body, $path);
            self::assertSame(2, substr_count($body, self::KEPT), "$path: nothing but the ids");
            self::assertStringContainsString('<link rel="self" type="application/atom+xml" href="' . self::ORIGIN . $path . '"/>', $body);
            self::assertStringContainsString('<link rel="alternate" type="text/html" href="' . self::ORIGIN . '/first"/>', $body);
        }

        self::assertStringNotContainsString(self::KEPT, (string) $this->get('/sitemap.xml')->getBody());
        self::assertStringNotContainsString(self::KEPT, (string) $this->get('/first')->getBody());
    }
}
