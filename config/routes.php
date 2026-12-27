<?php

declare(strict_types=1);

use Edict\Content\PreviewLinks;
use Edict\Http\AccountController;
use Edict\Http\AdminAuthController;
use Edict\Http\ApiImageController;
use Edict\Http\ApiTokenController;
use Edict\Http\ArticleAdminController;
use Edict\Http\ArticleApiController;
use Edict\Http\AuthorController;
use Edict\Http\CommentController;
use Edict\Http\FeedController;
use Edict\Http\HealthAction;
use Edict\Http\MediaController;
use Edict\Http\MediaLibraryController;
use Edict\Http\Middleware\RequireAdmin;
use Edict\Http\Middleware\RequireApiToken;
use Edict\Http\Middleware\RequireLogin;
use Edict\Http\Middleware\SilentLogin;
use Edict\Http\OAuthController;
use Edict\Http\PasskeyController;
use Edict\Http\PreviewLinkController;
use Edict\Http\PublicController;
use Edict\Http\SecurityEventController;
use Edict\Http\SiteController;
use Edict\Http\ThemeController;
use Edict\Http\VoteController;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return static function (App $app): void {
    // The public pages, where a reader signed in at the central login is signed in here too.
    $app->get('/', [PublicController::class, 'home'])->add(SilentLogin::class);
    $app->get('/archive', [PublicController::class, 'archive'])->add(SilentLogin::class);
    $app->get('/search', [PublicController::class, 'search'])->add(SilentLogin::class);
    $app->get('/feed.atom', [FeedController::class, 'site']);
    $app->get('/tag/{slug:[a-z0-9-]+}/feed.atom', [FeedController::class, 'tag']);
    $app->get('/sitemap.xml', [FeedController::class, 'sitemap']);
    $app->get('/robots.txt', [FeedController::class, 'robots']);
    $app->get('/tag/{slug:[a-z0-9-]+}', [PublicController::class, 'tag'])->add(SilentLogin::class);
    $app->get('/author/{slug:[a-z0-9-]+}', [PublicController::class, 'author'])->add(SilentLogin::class);
    $app->get('/healthz', HealthAction::class);
    $app->get('/preview/{token:' . PreviewLinks::TOKEN_PATTERN . '}', [PreviewLinkController::class, 'show']);

    $app->post('/votes/{id:[0-9]+}', [VoteController::class, 'like']);
    $app->post('/comments/{id:[0-9]+}', [CommentController::class, 'post']);

    $app->get('/login', [OAuthController::class, 'showLogin']);
    $app->get('/accent.css', [SiteController::class, 'accentCss']);
    $app->get('/themes/{id:[a-z][a-z0-9-]+}/{revision:[0-9a-f]{16}}/{path:[A-Za-z0-9._/-]+}', [ThemeController::class, 'file']);
    $app->get('/auth/{provider}', [OAuthController::class, 'start']);
    $app->get('/auth/{provider}/callback', [OAuthController::class, 'callback']);
    // Google's Cross-Account Protection posts here when a Google account is at risk.
    $app->post('/auth/google/security-events', [SecurityEventController::class, 'google']);

    // Not static: Slim binds group callables to the container.
    $app->group('/account', function (RouteCollectorProxy $group): void {
        $group->get('', [AccountController::class, 'show']);
        $group->post('/name', [AccountController::class, 'rename']);
        $group->post('/link/{provider}', [OAuthController::class, 'startLink']);
        $group->post('/combine/{provider}', [OAuthController::class, 'startCombine']);
        $group->post('/unlink/{provider}', [AccountController::class, 'unlink']);
        $group->post('/admin-logins', [OAuthController::class, 'adminLogins']);
        $group->post('/admin-email', [AccountController::class, 'adminEmail']);
        $group->post('/logout', [AccountController::class, 'logout']);
        $group->post('/logout-everywhere', [AccountController::class, 'logoutEverywhere']);
        $group->post('/delete', [AccountController::class, 'delete']);
        $group->post('/comments/{id:[0-9]+}/delete', [CommentController::class, 'deleteOwn']);
        $group->post('/comments/{id:[0-9]+}/report', [CommentController::class, 'report']);
    })->add(RequireLogin::class);

    $app->get('/admin/login', [AdminAuthController::class, 'showLogin'])->add(SilentLogin::class);
    $app->post('/admin/login', [AdminAuthController::class, 'login']);
    $app->post('/admin/passkey/options', [PasskeyController::class, 'loginOptions']);
    $app->post('/admin/passkey/login', [PasskeyController::class, 'login']);

    $app->group('/admin', function (RouteCollectorProxy $group): void {
        $group->get('', [AdminAuthController::class, 'dashboard']);
        $group->post('/logout', [AdminAuthController::class, 'logout']);
        $group->post('/logout-everywhere', [AdminAuthController::class, 'logoutEverywhere']);
        $group->get('/passkeys', [PasskeyController::class, 'manage']);
        $group->post('/passkeys', [PasskeyController::class, 'register']);
        $group->post('/passkeys/options', [PasskeyController::class, 'registerOptions']);
        $group->post('/passkeys/{id}/rename', [PasskeyController::class, 'rename']);
        $group->post('/passkeys/{id}/remove', [PasskeyController::class, 'remove']);

        $group->get('/tokens', [ApiTokenController::class, 'manage']);
        $group->post('/tokens', [ApiTokenController::class, 'create']);
        $group->post('/tokens/{id:[0-9]+}/revoke', [ApiTokenController::class, 'revoke']);

        $group->get('/authors', [AuthorController::class, 'manage']);
        $group->post('/authors', [AuthorController::class, 'create']);
        $group->post('/authors/{id:[0-9]{1,18}}', [AuthorController::class, 'update']);
        $group->post('/authors/{id:[0-9]{1,18}}/delete', [AuthorController::class, 'delete']);

        $group->post('/uploads', [MediaController::class, 'begin']);
        $group->get('/uploads/{id}', [MediaController::class, 'status']);
        $group->put('/uploads/{id}', [MediaController::class, 'chunk']);
        $group->post('/uploads/{id}/complete', [MediaController::class, 'complete']);
        $group->delete('/uploads/{id}', [MediaController::class, 'abort']);
        $group->get('/media', [MediaController::class, 'index']);
        $group->get('/media/{id:[0-9]+}', [MediaController::class, 'show']);
        $group->post('/media/{id:[0-9]+}/poster', [MediaController::class, 'poster']);
        $group->get('/media-library', [MediaLibraryController::class, 'index']);
        $group->post('/media-library/{id:[0-9]+}/delete', [MediaLibraryController::class, 'delete']);

        $group->get('/csrf', [ArticleAdminController::class, 'csrf']);
        $group->get('/articles', [ArticleAdminController::class, 'index']);
        $group->post('/articles', [ArticleAdminController::class, 'create']);
        $group->get('/articles/{id:[0-9]+}', [ArticleAdminController::class, 'edit']);
        $group->post('/articles/{id:[0-9]+}/autosave', [ArticleAdminController::class, 'autosave']);
        $group->get('/articles/{id:[0-9]+}/preview', [ArticleAdminController::class, 'preview']);
        $group->get('/articles/{id:[0-9]+}/changes', [ArticleAdminController::class, 'changes']);
        $group->post('/articles/{id:[0-9]+}/changes/discard', [ArticleAdminController::class, 'discardChanges']);
        $group->post('/articles/{id:[0-9]+}/preview-link', [PreviewLinkController::class, 'create']);
        $group->post('/articles/{id:[0-9]+}/preview-link/stop', [PreviewLinkController::class, 'stop']);
        $group->post('/articles/{id:[0-9]+}/publish', [ArticleAdminController::class, 'publish']);
        $group->post('/articles/{id:[0-9]+}/unpublish', [ArticleAdminController::class, 'unpublish']);
        $group->post('/articles/{id:[0-9]+}/translation', [ArticleAdminController::class, 'translation']);
        $group->post('/articles/{id:[0-9]+}/trash', [ArticleAdminController::class, 'trash']);
        $group->post('/articles/{id:[0-9]+}/restore', [ArticleAdminController::class, 'restore']);
        $group->post('/articles/{id:[0-9]+}/delete', [ArticleAdminController::class, 'delete']);
        $group->post('/articles/{id:[0-9]+}/revisions/{revision:[0-9]+}/restore', [ArticleAdminController::class, 'restoreRevision']);
        $group->get('/export', [ArticleAdminController::class, 'export']);
        $group->post('/restore', [AdminAuthController::class, 'restore']);
        $group->get('/tags', [ArticleAdminController::class, 'tags']);
        $group->post('/tags/{slug:[a-z0-9-]+}', [ArticleAdminController::class, 'renameTag']);
        $group->post('/tags/{slug:[a-z0-9-]+}/delete', [ArticleAdminController::class, 'deleteTag']);
        $group->post('/articles/{id:[0-9]+}/votes', [VoteController::class, 'adjust']);

        $group->get('/comments', [CommentController::class, 'queue']);
        $group->post('/comments/rules', [CommentController::class, 'saveRules']);
        $group->post('/comments/{id:[0-9]+}/{action:[a-z-]+}', [CommentController::class, 'moderate']);
        $group->post('/articles/{id:[0-9]+}/comments', [CommentController::class, 'mode']);
        $group->post('/users/{id:[0-9]+}/unban', [CommentController::class, 'unban']);

        $group->get('/themes', [SiteController::class, 'themes']);
        $group->post('/themes', [SiteController::class, 'applyTheme']);
        $group->post('/themes/look', [SiteController::class, 'saveLook']);
        $group->post('/themes/upload', [SiteController::class, 'uploadTheme']);
        $group->post('/themes/remove', [SiteController::class, 'removeTheme']);
        $group->get('/site', [SiteController::class, 'show']);
        $group->post('/site', [SiteController::class, 'save']);
        $group->post('/site/legal/{which:imprint|privacy}', [SiteController::class, 'legalDraft']);
    })->add(RequireAdmin::class);

    // Articles written from outside, with a token instead of a session (docs/API.md).
    $app->group('/api/articles', function (RouteCollectorProxy $group): void {
        $group->get('', [ArticleApiController::class, 'index']);
        $group->post('', [ArticleApiController::class, 'create']);
        $group->get('/{id:[0-9]{1,18}}', [ArticleApiController::class, 'show']);
        $group->patch('/{id:[0-9]{1,18}}', [ArticleApiController::class, 'update']);
        $group->post('/{id:[0-9]{1,18}}/preview', [ArticleApiController::class, 'preview']);
        $group->post('/{id:[0-9]{1,18}}/publish', [ArticleApiController::class, 'publish']);
        $group->post('/{id:[0-9]{1,18}}/unpublish', [ArticleApiController::class, 'unpublish']);
    })->add(RequireApiToken::class);

    $app->group('/api/images', function (RouteCollectorProxy $group): void {
        $group->put('', [ApiImageController::class, 'store']);
        $group->get('/{id:[0-9]{1,18}}', [ApiImageController::class, 'show']);
    })->add(RequireApiToken::class);

    // Apache serves /media/ directly when deployed. This is for local development.
    $app->get('/media/{path:.+}', [MediaController::class, 'serve']);

    // Last, and only for valid slugs: anything else never reaches the database.
    $app->get('/{slug:[a-z0-9]+(?:-[a-z0-9]+)*}', [PublicController::class, 'article'])->add(SilentLogin::class);
};
