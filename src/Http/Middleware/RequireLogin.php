<?php

declare(strict_types=1);

namespace Edict\Http\Middleware;

use Edict\Auth\OAuth\FlowState;
use Edict\Auth\Session;
use Edict\Config;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Sends visitors to the sign-in page, and from there back to where they were. Personal
 * pages are never stored by caches.
 */
final readonly class RequireLogin implements MiddlewareInterface
{
    public function __construct(private ResponseFactoryInterface $responses, private Config $config) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$request->getAttribute(SessionMiddleware::ATTRIBUTE) instanceof Session) {
            $next = $this->next($request);

            return $this->responses->createResponse(303)
                ->withHeader('Location', '/login' . ($next === null ? '' : '?next=' . rawurlencode($next)));
        }

        return $handler->handle($request)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * A page asked for comes back after sign-in. A form sent after the session ended
     * can't be replayed, so its page does, when the browser names one of ours.
     */
    private function next(ServerRequestInterface $request): ?string
    {
        $uri = $request->getUri();
        if (in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $path = $uri->getPath() . ($uri->getQuery() === '' ? '' : '?' . $uri->getQuery());
        } else {
            $referer = $request->getHeaderLine('Referer');
            $base = $this->config->appUrl . '/';
            if (strncasecmp($referer, $base, strlen($base)) !== 0) {
                return null;
            }
            $path = substr($referer, strlen($this->config->appUrl));
        }

        // The account page is where sign-in leads anyway.
        return FlowState::safeNext($path) === $path && $path !== '/account' ? $path : null;
    }
}
