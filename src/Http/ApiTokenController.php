<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Auth\Accounts;
use Edict\Auth\ApiTokens;
use Edict\Auth\OAuth\FlowState;
use Edict\Auth\OAuth\OAuthClient;
use Edict\Auth\OAuth\Provider;
use Edict\Auth\OAuth\ProviderIdentity;
use Edict\Auth\OAuth\ProviderRegistry;
use Edict\Auth\Session;
use Edict\Content\Author;
use Edict\Content\Authors;
use Edict\Http\Middleware\CsrfMiddleware;
use Edict\Http\Middleware\SessionMiddleware;
use Edict\Mail\SecurityNotice;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * The admin's API tokens. Creating one needs more than a session, because a stolen
 * session must not leave a lasting key behind: either a new sign-in at the central login
 * with a second factor, or the password and authenticator code. All routes sit behind
 * RequireAdmin, except the way back from the central login (confirmed()).
 */
final readonly class ApiTokenController
{
    /**
     * The only provider that can confirm: it honours prompt=login and reports when and how
     * the person signed in. Google and Twitch do neither reliably.
     */
    private const CONFIRMS = 'networkxxiii';
    /** What the central login reports for a sign-in with a passkey or authenticator code. */
    private const STRONG = 'mfa';

    public function __construct(
        private Environment $twig,
        private ApiTokens $tokens,
        private StepUp $stepUp,
        private SecurityNotice $notices,
        private ProviderRegistry $providers,
        private Accounts $accounts,
        private OAuthClient $client,
        private FlowCookie $flowCookie,
        private Authors $authors,
    ) {}

    public function manage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->page($request, $response);
    }

    /**
     * With the password and code, the token is on the page that answers this. Otherwise
     * the admin confirms at the central login first.
     */
    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $name = ApiTokens::cleanName(AdminAuthController::credential($body, 'name'));
        $mayPublish = is_array($body) && ($body['may_publish'] ?? null) === 'yes';
        $authorId = AdminAuthController::credential($body, 'author');
        $author = preg_match('/^[1-9][0-9]{0,17}$/D', $authorId) === 1 ? $this->authors->find((int) $authorId) : null;
        // Checked first: this costs no attempt and no code.
        $error = match (true) {
            $name === null => 'Please give the token a name of 1 to ' . ApiTokens::MAX_NAME_LENGTH . ' characters.',
            // Never quietly the admin's instead.
            $authorId !== '' && $author === null => 'That author no longer exists. Please choose another.',
            default => null,
        };
        if ($name === null || $error !== null) {
            return $this->page($request, $response->withStatus(422), [
                'error' => $error,
                'name' => $name ?? '',
                'author_id' => $author?->id,
                'may_publish' => $mayPublish,
            ]);
        }
        $session = self::session($request);
        $provider = $this->confirmingProvider($session);
        // A typed code means the password way, also when the Enter key pressed the first button.
        if ($provider !== null && AdminAuthController::credential($body, 'confirm') === $provider->name && AdminAuthController::credential($body, 'code') === '') {
            $flow = $this->flowCookie->beginTokenConfirmation($provider->name, $session->userId, $name, $mayPublish, $author?->id);

            return $this->flowCookie->set($response, $flow)
                ->withStatus(303)
                ->withHeader('Location', $this->client->authorizationUrl($provider, $flow));
        }

        $confirmed = $this->stepUp->confirm($request, $session);
        if ($confirmed !== 'ok') {
            return $this->page($request, $response->withStatus(422), [
                'error' => $confirmed === 'admin-cli' ? 'This account has no password login.' : Notices::text($confirmed),
                'name' => $name,
                'author_id' => $author?->id,
                'may_publish' => $mayPublish,
                'password_open' => true,
            ]);
        }

        return $this->createAndShow($request, $response, $session, $name, $mayPublish, $author);
    }

    /**
     * Back from the central login (see OAuthController::callback, which has checked the
     * flow and the ID token). The session must still be the admin's that asked, the account
     * must be linked to that admin, and the sign-in must be new and have a second factor.
     */
    public function confirmed(ServerRequestInterface $request, ResponseInterface $response, FlowState $flow, ProviderIdentity $identity): ResponseInterface
    {
        $session = $request->getAttribute(SessionMiddleware::ATTRIBUTE);
        if (!$session instanceof Session || !$session->isAdmin || $session->userId !== $flow->linkUserId || $flow->tokenName === null || $identity->provider !== self::CONFIRMS) {
            return self::back($response, 'expired');
        }
        $owner = $this->accounts->find($identity);
        if ($owner === null || $owner['id'] !== $session->userId) {
            return self::back($response, 'token-wrong-account');
        }
        $asked = $flow->expiresAt - FlowCookie::TTL;
        if ($identity->signedInAt === null || $identity->signedInAt < $asked || $identity->strength !== self::STRONG) {
            return self::back($response, 'token-weak-sign-in');
        }
        $author = $flow->tokenAuthorId === null ? null : $this->authors->find($flow->tokenAuthorId);
        if ($flow->tokenAuthorId !== null && $author === null) {
            return self::back($response, 'token-author-gone');
        }

        return $this->createAndShow($request, $response->withHeader('Cache-Control', 'no-store'), $session, $flow->tokenName, $flow->tokenMayPublish, $author);
    }

    /**
     * The token is on this page, and nowhere after it.
     */
    private function createAndShow(ServerRequestInterface $request, ResponseInterface $response, Session $session, string $name, bool $mayPublish, ?Author $author): ResponseInterface
    {
        $token = $this->tokens->create($session->userId, $name, $mayPublish, $author?->id);
        $this->notices->record('An API token named "' . $name . '" was created, which may ' . ($mayPublish ? 'write and publish articles' : 'write drafts')
            . ($author === null ? '' : ' as ' . $author->label()));

        return $this->page($request, $response, ['new_token' => $token, 'new_name' => $name]);
    }

    /**
     * The central login, if it is set up and linked to this admin.
     */
    private function confirmingProvider(Session $session): ?Provider
    {
        $linked = in_array(self::CONFIRMS, array_column($this->accounts->identities($session->userId), 'provider'), true);

        return $linked ? $this->providers->get(self::CONFIRMS) : null;
    }

    private static function back(ResponseInterface $response, string $notice): ResponseInterface
    {
        return $response->withStatus(303)->withHeader('Location', '/admin/tokens?notice=' . $notice);
    }

    /**
     * Needs no password: it only takes access away.
     *
     * @param array<string, string> $args
     */
    public function revoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $name = $this->tokens->revoke(self::session($request)->userId, (int) ($args['id'] ?? 0));
        if ($name !== null) {
            $this->notices->record('The API token named "' . $name . '" was revoked');
        }

        return self::back($response, 'token-revoked');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function page(ServerRequestInterface $request, ResponseInterface $response, array $data = []): ResponseInterface
    {
        $session = self::session($request);
        $response->getBody()->write($this->twig->render('admin/tokens.html.twig', $data + [
            'tokens' => $this->tokens->all($session->userId),
            'days' => ApiTokens::DAYS,
            'notice' => Notices::fromRequest($request),
            'error' => null,
            'name' => '',
            'authors' => array_column($this->authors->all(), 'author'),
            'author_id' => null,
            'may_publish' => false,
            'password_open' => false,
            'confirm_with' => $this->confirmingProvider($session),
            'new_token' => null,
            'new_name' => null,
            'csrf_field' => CsrfMiddleware::FIELD,
            'csrf_token' => $session->csrfToken,
        ]));

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private static function session(ServerRequestInterface $request): Session
    {
        $session = $request->getAttribute(SessionMiddleware::ATTRIBUTE);

        return $session instanceof Session ? $session : throw new \LogicException('Token management must sit behind RequireAdmin');
    }
}
