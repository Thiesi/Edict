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
 * check is worth a redirect.
 *
 * Our own marker holds one of two words and nothing else:
 * - "tried": a check left a moment ago. The next one waits ten minutes. It is set before
 *   the check leaves, so one that never comes back can't start another at once.
 * - "out": someone signed out here on purpose. No check until the browser closes or they
 *   sign in again themselves. Browsers that restore their last session keep it for longer.
 *
 * Any other value counts as no marker. Until December 2026 it was "1" for both, without an
 * end, and such browsers kept that one for weeks.
 */
final readonly class SilentLoginCookie
{
    public const HINT = 'nx_sso_hint';
    public const RETRY_AFTER = 600;

    private const TRIED = 'tried';
    private const OUT = 'out';

    public function __construct(private Config $config) {}

    public function name(): string
    {
        return $this->config->secureCookies() ? '__Host-edict_sso_tried' : 'edict_sso_tried';
    }

    public static function hinted(ServerRequestInterface $request): bool
    {
        return ($request->getCookieParams()[self::HINT] ?? null) === '1';
    }

    /**
     * Whether a check has to wait: one ran a moment ago, or someone signed out here.
     */
    public function holdsBack(ServerRequestInterface $request): bool
    {
        return in_array($request->getCookieParams()[$this->name()] ?? null, [self::TRIED, self::OUT], true);
    }

    public function markTried(ResponseInterface $response): ResponseInterface
    {
        return $this->send($response, self::TRIED, self::RETRY_AFTER);
    }

    public function markSignedOut(ResponseInterface $response): ResponseInterface
    {
        return $this->send($response, self::OUT, null);
    }

    /**
     * For someone who signed in themselves: signing out earlier no longer counts.
     */
    public function clear(ResponseInterface $response): ResponseInterface
    {
        return $this->send($response, '', 0);
    }

    /**
     * @param int|null $maxAge null for a session cookie, gone when the browser closes
     */
    private function send(ResponseInterface $response, string $value, ?int $maxAge): ResponseInterface
    {
        return $response->withAddedHeader('Set-Cookie', sprintf(
            '%s=%s; Path=/%s; HttpOnly; SameSite=Lax%s',
            $this->name(),
            $value,
            $maxAge === null ? '' : '; Max-Age=' . $maxAge,
            $this->config->secureCookies() ? '; Secure' : '',
        ));
    }
}
