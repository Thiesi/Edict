<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Auth\OAuth\OAuthException;
use Edict\Auth\OAuth\ProviderRegistry;
use Edict\Auth\OAuth\SecurityEventRejected;
use Edict\Auth\OAuth\SecurityEventVerifier;
use Edict\Auth\SecurityEvents;
use Edict\Config;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/**
 * Receives Google's Cross-Account Protection events: a POST from Google with a
 * signed token as its body. 202 once it's handled, 400 for a token that isn't
 * acceptable, 503 when Google's keys can't be fetched, so that Google tries again.
 * No CSRF token is needed: Google sends no cookie and no Origin header.
 */
final readonly class SecurityEventController
{
    public function __construct(
        private ProviderRegistry $providers,
        private SecurityEventVerifier $verifier,
        private SecurityEvents $events,
        private Config $config,
    ) {}

    public function google(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $google = $this->providers->get('google') ?? throw new HttpNotFoundException($request);
        $body = $request->getBody();
        $size = $body->getSize();
        $token = $size !== null && $size > SecurityEventVerifier::MAX_TOKEN_BYTES ? '' : trim((string) $body);

        try {
            $done = $this->events->handle($this->verifier->verify($token, $google->clientId));
        } catch (SecurityEventRejected $e) {
            $this->log('rejected, ' . $e->getMessage());

            return self::text($response->withStatus(400), 'Not an acceptable security event token.');
        } catch (OAuthException $e) {
            $this->log('not checked, ' . $e->getMessage());

            return self::text($response->withStatus(503), 'Please try again later.')->withHeader('Retry-After', '300');
        }

        foreach ($done as $line) {
            $this->log($line);
        }

        return $response->withStatus(202);
    }

    private function log(string $line): void
    {
        if ($this->config->env !== 'test') {
            error_log('Google security event: ' . $line);
        }
    }

    private static function text(ResponseInterface $response, string $text): ResponseInterface
    {
        $response->getBody()->write($text);

        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
}
