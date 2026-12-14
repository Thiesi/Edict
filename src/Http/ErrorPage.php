<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Auth\OAuth\FlowState;
use Edict\Auth\Session;
use Edict\Config;
use Edict\Http\Middleware\SessionMiddleware;
use Edict\Services;
use Edict\Site\Settings;
use Slim\Error\Renderers\HtmlErrorRenderer;
use Slim\Exception\HttpException;
use Slim\Interfaces\ErrorRendererInterface;
use Twig\Environment;

/**
 * Error pages in the site's own look. If the theme can't be drawn, because the
 * database is the problem for instance, a plain page says the same thing.
 */
final readonly class ErrorPage implements ErrorRendererInterface
{
    public function __construct(private Services $services) {}

    public function __invoke(\Throwable $exception, bool $displayErrorDetails): string
    {
        // Developers want the stack trace for a real fault. A 404, 403 or 405 has none
        // worth reading, so those get the themed page everywhere, which also lets the
        // browser tests (in development mode) check it.
        if ($displayErrorDetails && !$exception instanceof HttpException) {
            return (new HtmlErrorRenderer())($exception, true);
        }

        $status = $exception instanceof HttpException ? $exception->getCode() : 500;
        [$title, $text] = $exception instanceof FormExpiredException ? [$exception->getTitle(), $exception->getDescription()] : match ($status) {
            404 => ['Not found', 'There is nothing at this address. It may have moved, or never existed.'],
            403 => ['Not allowed', 'This page isn’t open to you.'],
            405 => ['Not like this', 'This address doesn’t take that kind of request.'],
            default => ['Something went wrong', 'The site ran into a problem. Please try again in a moment.'],
        };

        try {
            return $this->services->get(Environment::class)->render('public/error.html.twig', [
                'status' => $status,
                'title' => $title,
                'text' => $text,
                'viewer_name' => self::viewerName($exception),
                'back' => $this->back($exception),
            ]);
        } catch (\Throwable) {
            return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
                . '<title>' . $title . '</title></head><body>'
                . '<h1>' . $title . '</h1><p>' . $text . '</p><p><a href="/">To the home page</a> · <a href="/archive">All articles</a></p></body></html>';
        } finally {
            // A theme preview the request asked for ends with its error page (see SitePreviewMiddleware).
            try {
                $this->services->get(Settings::class)->preview(null);
            } catch (\Throwable) {
                // Without a database there is no preview to end.
            }
        }
    }

    /**
     * Who is signed in, for the header's chip. Only an error raised past the session
     * middleware carries a request that knows; a 404 from routing comes before it.
     */
    private static function viewerName(\Throwable $exception): ?string
    {
        $session = $exception instanceof HttpException ? $exception->getRequest()->getAttribute(SessionMiddleware::ATTRIBUTE) : null;

        return $session instanceof Session ? $session->displayName : null;
    }

    /**
     * The page the visitor came from on this site, so a refused form has a way back.
     * Only a path of our own, never another site's address, and not this same page.
     */
    private function back(\Throwable $exception): ?string
    {
        if (!$exception instanceof HttpException) {
            return null;
        }
        $request = $exception->getRequest();
        $referer = $request->getHeaderLine('Referer');
        $appUrl = $this->services->get(Config::class)->appUrl;
        if (strncasecmp($referer, $appUrl . '/', strlen($appUrl) + 1) !== 0) {
            return null;
        }
        $path = substr($referer, strlen($appUrl));
        $uri = $request->getUri();
        $here = $uri->getPath() . ($uri->getQuery() === '' ? '' : '?' . $uri->getQuery());

        return FlowState::safeNext($path) === $path && $path !== $here ? $path : null;
    }
}
