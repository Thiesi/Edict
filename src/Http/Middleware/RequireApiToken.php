<?php

declare(strict_types=1);

namespace Edict\Http\Middleware;

use Edict\Auth\ApiTokens;
use Edict\Auth\LoginThrottle;
use Edict\Services;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Guards /api/: a token in the X-Edict-Token header, and nothing else. A session doesn't
 * count, so no web page can use the API through the admin's browser. The header is
 * Edict's own because Apache doesn't hand "Authorization" to PHP unless told to.
 */
final readonly class RequireApiToken implements MiddlewareInterface
{
    public const HEADER = 'X-Edict-Token';
    public const ATTRIBUTE = 'api_token';

    public function __construct(private Services $services, private ResponseFactoryInterface $responses) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $sent = $request->getHeaderLine(self::HEADER);
        if ($sent === '') {
            return $this->refuse(401, 'Please send an API token in the ' . self::HEADER . ' header.');
        }

        $remote = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        $ip = is_string($remote) ? $remote : 'unknown';
        $throttle = $this->services->get(LoginThrottle::class);
        if ($throttle->isApiBlocked($ip)) {
            return $this->refuse(429, 'Too many failed attempts. Please try again later.')->withHeader('Retry-After', (string) LoginThrottle::WINDOW);
        }
        $token = $this->services->get(ApiTokens::class)->use($sent);
        if ($token === null) {
            $throttle->recordApiFailure($ip);

            return $this->refuse(401, 'This API token doesn’t work: it is wrong, revoked or expired.');
        }

        if ($request->getMethod() !== 'GET') {
            $isUpload = str_starts_with($request->getUri()->getPath(), '/api/images');
            if ($isUpload ? $throttle->isApiUploadBlocked($token->id) : $throttle->isApiWriteBlocked($token->id)) {
                return $this->refuse(429, ($isUpload ? 'Too many images' : 'Too many changes') . ' with this token in a short time. Please try again later.')->withHeader('Retry-After', (string) LoginThrottle::WINDOW);
            }
            $isUpload ? $throttle->recordApiUpload($token->id) : $throttle->recordApiWrite($token->id);
        }

        return $handler->handle($request->withAttribute(self::ATTRIBUTE, $token))->withHeader('Cache-Control', 'no-store');
    }

    private function refuse(int $status, string $error): ResponseInterface
    {
        $response = $this->responses->createResponse($status);
        $response->getBody()->write(json_encode(['error' => $error], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }
}
