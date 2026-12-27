<?php

declare(strict_types=1);

namespace Edict\Http\Middleware;

use Edict\Auth\OAuth\OAuthClient;
use Edict\Auth\OAuth\ProviderRegistry;
use Edict\Auth\Session;
use Edict\Http\FlowCookie;
use Edict\Http\SilentLoginCookie;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Signs in a reader, or the admin, who is already signed in at the NETWORK XXIII
 * central login, without a prompt: at most every ten minutes, not after signing out here,
 * on a public page or the admin sign-in page, and only when the central login's hint
 * cookie is there. Everyone else, crawlers included, never sees a redirect. The callback (OAuthController) brings the visitor back to the same
 * page, signed in or anonymous as before, and never shows an error.
 */
final readonly class SilentLogin implements MiddlewareInterface
{
    public const PROVIDER = 'networkxxiii';

    public function __construct(
        private ResponseFactoryInterface $responses,
        private ProviderRegistry $providers,
        private OAuthClient $client,
        private FlowCookie $flowCookie,
        private SilentLoginCookie $marker,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $provider = $this->worthTrying($request) ? $this->providers->get(self::PROVIDER) : null;
        if ($provider === null) {
            return $handler->handle($request);
        }

        $uri = $request->getUri();
        $next = $uri->getPath() . ($uri->getQuery() === '' ? '' : '?' . $uri->getQuery());
        $flow = $this->flowCookie->begin($provider->name, $next, null, silent: true);
        $response = $this->responses->createResponse(303)
            ->withHeader('Location', $this->client->authorizationUrl($provider, $flow))
            ->withHeader('Cache-Control', 'no-store');

        return $this->marker->markTried($this->flowCookie->set($response, $flow));
    }

    /**
     * A page a person opened in the browser: not a prefetch, not a frame, not a script.
     * Not while a sign-in they started is under way, whose flow cookie it would replace.
     */
    private function worthTrying(ServerRequestInterface $request): bool
    {
        return $request->getMethod() === 'GET'
            && !$request->getAttribute(SessionMiddleware::ATTRIBUTE) instanceof Session
            && SilentLoginCookie::hinted($request)
            && !$this->marker->holdsBack($request)
            && $this->flowCookie->read($request) === null
            && in_array($request->getHeaderLine('Sec-Fetch-Mode'), ['', 'navigate'], true)
            && in_array($request->getHeaderLine('Sec-Fetch-Dest'), ['', 'document'], true)
            && $request->getHeaderLine('Sec-Purpose') === ''
            && $request->getHeaderLine('Purpose') === '';
    }
}
