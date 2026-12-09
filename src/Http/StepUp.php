<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Auth\AdminAccount;
use Edict\Auth\LoginThrottle;
use Edict\Auth\Session;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The admin confirms a sensitive change with the password and an authenticator
 * code, on top of the session, so a stolen session alone can't change how the
 * site is secured. Throttled like the login form; each code works once.
 */
final readonly class StepUp
{
    public function __construct(private AdminAccount $admin, private LoginThrottle $throttle) {}

    /**
     * An empty password or code never verifies, so it gets its own answer and isn't
     * counted as a failure: the forms skip the browser's own check of required fields,
     * whose message a phone may show off-screen.
     *
     * @return 'ok'|'throttled'|'admin-not-confirmed'|'admin-confirm-missing'|'admin-cli' a notice key unless 'ok'
     */
    public function confirm(ServerRequestInterface $request, Session $session): string
    {
        $username = $this->admin->usernameOf($session->userId);
        if ($username === null) {
            return 'admin-cli';
        }
        $body = $request->getParsedBody();
        $password = AdminAuthController::credential($body, 'password');
        $code = AdminAuthController::credential($body, 'code');
        if ($password === '' || $code === '') {
            return 'admin-confirm-missing';
        }
        $remote = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        $ip = is_string($remote) ? $remote : 'unknown';
        if ($this->throttle->isBlocked($ip, $username)) {
            return 'throttled';
        }

        // Recorded before the slow check, so parallel requests can't all pass the limit.
        $this->throttle->recordFailure($ip, $username);
        $verified = $this->admin->verify($username, $password, $code);
        if ($verified !== $session->userId) {
            return 'admin-not-confirmed';
        }
        $this->throttle->clear($ip, $username);

        return 'ok';
    }
}
