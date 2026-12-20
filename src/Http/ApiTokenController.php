<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Auth\ApiTokens;
use Edict\Auth\Session;
use Edict\Http\Middleware\CsrfMiddleware;
use Edict\Http\Middleware\SessionMiddleware;
use Edict\Mail\SecurityNotice;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * The admin's API tokens. Creating one needs the password and authenticator code as well
 * as a session, as for a passkey: a stolen session must not leave a lasting key behind.
 * All routes sit behind RequireAdmin.
 */
final readonly class ApiTokenController
{
    public function __construct(
        private Environment $twig,
        private ApiTokens $tokens,
        private StepUp $stepUp,
        private SecurityNotice $notices,
    ) {}

    public function manage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->page($request, $response);
    }

    /**
     * The token is on the page that answers this, and nowhere after it.
     */
    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $name = ApiTokens::cleanName(AdminAuthController::credential($body, 'name'));
        $mayPublish = is_array($body) && ($body['may_publish'] ?? null) === 'yes';
        // Checked first: this costs no attempt and no code.
        if ($name === null) {
            return $this->page($request, $response->withStatus(422), [
                'error' => 'Please give the token a name of 1 to ' . ApiTokens::MAX_NAME_LENGTH . ' characters.',
                'may_publish' => $mayPublish,
            ]);
        }
        $session = self::session($request);
        $confirmed = $this->stepUp->confirm($request, $session);
        if ($confirmed !== 'ok') {
            return $this->page($request, $response->withStatus(422), [
                'error' => $confirmed === 'admin-cli' ? 'This account has no password login.' : Notices::text($confirmed),
                'name' => $name,
                'may_publish' => $mayPublish,
            ]);
        }

        $token = $this->tokens->create($session->userId, $name, $mayPublish);
        $this->notices->record('An API token named "' . $name . '" was created, which may ' . ($mayPublish ? 'write and publish articles' : 'write drafts'));

        return $this->page($request, $response, ['new_token' => $token, 'new_name' => $name]);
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

        return $response->withStatus(303)->withHeader('Location', '/admin/tokens?notice=token-revoked');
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
            'may_publish' => false,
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
