<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Config;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The silent sign-in check with the NETWORK XXIII central login (see SilentLogin).
 *
 * The central login sets `nx_sso_hint=1` for all of networkxxiii.de while someone is
 * signed in there. It names nobody and can be stale, so it only decides whether a
 * check is worth a redirect. Our own marker says this browser session already had its
 * one check, or that its reader signed out here: it holds nothing but "1" and goes
 * when the browser closes. It is set before the check leaves, so a check that never
 * comes back can't start another one.
 */
final readonly class SilentLoginCookie
{
    public const HINT = 'nx_sso_hint';

    public function __construct(private Config $config) {}

    public function name(): string
    {
        return $this->config->secureCookies() ? '__Host-edict_sso_tried' : 'edict_sso_tried';
    }

    public static function hinted(ServerRequestInterface $request): bool
    {
        return ($request->getCookieParams()[self::HINT] ?? null) === '1';
    }

    public function tried(ServerRequestInterface $request): bool
    {
        return isset($request->getCookieParams()[$this->name()]);
    }

    public function set(ResponseInterface $response): ResponseInterface
    {
        // No Max-Age: a session cookie, gone when the browser closes.
        return $response->withAddedHeader('Set-Cookie', sprintf(
            '%s=1; Path=/; HttpOnly; SameSite=Lax%s',
            $this->name(),
            $this->config->secureCookies() ? '; Secure' : '',
        ));
    }
}
