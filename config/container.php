<?php

declare(strict_types=1);

use Edict\Auth\Accounts;
use Edict\Auth\OAuth\HttpClient;
use Edict\Auth\OAuth\StreamHttpClient;
use Edict\Auth\SecretBox;
use Edict\Clock;
use Edict\Config;
use Edict\Content\Article;
use Edict\Content\ArticleDate;
use Edict\Content\Articles;
use Edict\Content\BodyRenderer;
use Edict\Content\Comments;
use Edict\Content\CommentText;
use Edict\Content\StructuredData;
use Edict\Database\ConnectionFactory;
use Edict\Database\Migrator;
use Edict\Services;
use Edict\Site\Look;
use Edict\Site\Settings;
use Edict\Site\SiteSettings;
use Edict\Site\ThemeCatalog;
use Edict\SystemClock;
use Psr\Http\Message\ResponseFactoryInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

return [
    Clock::class => DI\autowire(SystemClock::class),

    HttpClient::class => DI\autowire(StreamHttpClient::class),

    ResponseFactoryInterface::class => DI\autowire(ResponseFactory::class),

    // Resolved lazily: requests without a session cookie never open a connection.
    PDO::class => static function (Config $config): PDO {
        if ($config->databaseUrl === null) {
            throw new RuntimeException('DATABASE_URL is not configured');
        }

        return ConnectionFactory::fromUrl($config->databaseUrl);
    },

    SecretBox::class => static fn(Config $config): SecretBox => new SecretBox($config->appSecret),

    Migrator::class => static fn(PDO $pdo, Config $config): Migrator => new Migrator($pdo, $config->projectDir . '/migrations'),

    // PHP-DI injects factory parameters by type.
    // The explicit root path keeps Twig's cache keys independent of the working
    // directory, which differs between the deploy (cache:warmup) and php-fpm.
    Environment::class => static function (Config $config, Services $services): Environment {
        $cache = $config->cacheDir();

        $twig = new Environment(new FilesystemLoader($config->projectDir . '/templates', $config->projectDir), [
            'cache' => $cache === null ? false : $cache . '/twig',
            'debug' => $config->debug,
            'strict_variables' => $config->debug,
            'autoescape' => 'html',
        ]);
        $twig->addGlobal('tested_commit', $config->testedCommit());
        $twig->addGlobal('asset_version', $config->release());
        $twig->addGlobal('app_url', $config->appUrl);
        $twig->addFunction(new TwigFunction(
            'share_image',
            static fn(Article $article): ?array => $services->get(BodyRenderer::class)->shareImage($article, $config->appUrl),
        ));
        // Structured data for search engines, as a script element for the head. Safe:
        // StructuredData encodes with flags that escape every character that could end it.
        $twig->addFunction(new TwigFunction(
            'structured_data_article',
            static fn(Article $article): string => StructuredData::script(StructuredData::article(
                $article,
                $services->get(Settings::class)->site(),
                $config->appUrl,
                $services->get(BodyRenderer::class)->shareImage($article, $config->appUrl),
                $services->get(Accounts::class)->adminAuthorName(),
            )),
            ['is_safe' => ['html']],
        ));
        $twig->addFunction(new TwigFunction(
            'structured_data_website',
            static fn(): string => StructuredData::script(StructuredData::website(
                $services->get(Settings::class)->site(),
                $config->appUrl,
                $services->get(Articles::class)->publicLanguages(),
            )),
            ['is_safe' => ['html']],
        ));
        // The theme, name, menu and footer. Read only by pages that show them.
        $twig->addFunction(new TwigFunction('site', static fn(): SiteSettings => $services->get(Settings::class)->site()));
        $twig->addFunction(new TwigFunction('site_look', static fn(): Look => $services->get(Look::class)));
        // For the admin menu's badge. Asked only by admin pages, so nobody else pays for the query.
        $twig->addFunction(new TwigFunction('admin_held_comments', static fn(): int => $services->get(Comments::class)->heldCount()));
        $twig->addFunction(new TwigFunction('theme_stylesheet', static fn(string $id): string => $services->get(ThemeCatalog::class)->stylesheet($id)));
        $twig->addFunction(new TwigFunction('theme_icons', static fn(string $id): ?array => $services->get(ThemeCatalog::class)->icons($id)));
        $twig->addFunction(new TwigFunction('theme_mark', static fn(string $id): ?array => $services->get(ThemeCatalog::class)->mark($id)));
        $twig->addFunction(new TwigFunction('theme_name', static fn(string $id): string => $services->get(ThemeCatalog::class)->name($id)));
        $twig->addFilter(new TwigFilter('article_date', ArticleDate::format(...)));
        $twig->addFilter(new TwigFilter('article_iso', ArticleDate::iso(...)));
        $twig->addFilter(new TwigFilter('admin_datetime', ArticleDate::adminDateTime(...)));
        // Safe: CommentText escapes everything and adds only <p>, <br> and links.
        $twig->addFilter(new TwigFilter('comment_html', CommentText::html(...), ['is_safe' => ['html']]));
        // Safe because BodyRenderer and Body build HTML from fixed tags and escape all values.
        // Resolved only when used, so pages without an article open no database connection.
        $twig->addFilter(new TwigFilter(
            'body_html',
            static fn(string $json): string => $services->get(BodyRenderer::class)->html($json),
            ['is_safe' => ['html']],
        ));
        $twig->addFunction(new TwigFunction(
            'article_cover',
            static fn(Article $article, bool $inListing = false): string => $services->get(BodyRenderer::class)->cover($article, $inListing),
            ['is_safe' => ['html']],
        ));

        return $twig;
    },
];
