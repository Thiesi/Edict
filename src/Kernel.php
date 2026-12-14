<?php

declare(strict_types=1);

namespace Edict;

use DI\Container;
use DI\ContainerBuilder;
use Dotenv\Dotenv;
use Edict\Auth\Session;
use Edict\Http\ErrorPage;
use Edict\Http\Middleware\CsrfMiddleware;
use Edict\Http\Middleware\RawCookieMiddleware;
use Edict\Http\Middleware\SecurityHeadersMiddleware;
use Edict\Http\Middleware\SessionMiddleware;
use Edict\Http\Middleware\SitePreviewMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Exception\HttpException;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Handlers\ErrorHandler;
use Slim\Interfaces\ErrorHandlerInterface;

/**
 * Builds the Slim application: environment, container, middleware, routes.
 */
final class Kernel
{
    /**
     * @param array<string, string> $env overrides (tests); merged over the real environment
     * @param array<string, mixed> $definitions container overrides (tests)
     *
     * @return App<Container>
     */
    public static function boot(string $projectDir, array $env = [], array $definitions = []): App
    {
        if (is_file($projectDir . '/.env')) {
            Dotenv::createImmutable($projectDir)->safeLoad();
        }

        $config = Config::fromEnvironment($projectDir, $env + $_ENV + getenv());

        $builder = new ContainerBuilder();
        $builder->addDefinitions(require $projectDir . '/config/container.php');
        $builder->addDefinitions([Config::class => $config]);
        $builder->addDefinitions($definitions);
        $container = $builder->build();

        $app = AppFactory::createFromContainer($container);

        (require $projectDir . '/config/routes.php')($app);

        // Slim runs the last-added middleware first: errors, routing, body parsing, raw cookies, session, CSRF.
        $app->add(SitePreviewMiddleware::class);
        $app->add(CsrfMiddleware::class);
        $app->add(SessionMiddleware::class);
        $app->add(RawCookieMiddleware::class);
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        // Errors are logged except in tests, where log output would make tests risky.
        $errors = $app->addErrorMiddleware($config->debug, $config->env !== 'test', true);

        // Scanners probe for files all day. A 404 or 405 is an answer, not an error
        // worth a stack trace in the log, so these use the default handler unlogged.
        // So is a 403: a stale form or a reader at an admin address.
        $default = $errors->getDefaultErrorHandler();
        if ($default instanceof ErrorHandler) {
            $default->registerErrorRenderer('text/html', ErrorPage::class);
            // Also for requests without an Accept header (curl, some bots), which would
            // otherwise get Slim's own page.
            $default->setDefaultErrorRenderer('text/html', ErrorPage::class);
        }
        if ($default instanceof ErrorHandlerInterface) {
            $errors->setErrorHandler(
                [HttpNotFoundException::class, HttpMethodNotAllowedException::class, HttpForbiddenException::class],
                // Not static: Slim binds handlers to the container.
                // A page that shows who is signed in is for that browser only, never for a shared cache.
                fn(ServerRequestInterface $request, \Throwable $error, bool $display): ResponseInterface => $error instanceof HttpException
                    && $error->getRequest()->getAttribute(SessionMiddleware::ATTRIBUTE) instanceof Session
                    ? $default($request, $error, $display, false, false)->withHeader('Cache-Control', 'private, no-store')
                    : $default($request, $error, $display, false, false),
                // Edict's own FormExpiredException is a 403 too.
                handleSubclasses: true,
            );
        }

        // Outermost, so error pages get the headers too.
        $app->add(SecurityHeadersMiddleware::class);

        return $app;
    }
}
