<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Auth\Session;
use Edict\Content\Authors;
use Edict\Http\Middleware\CsrfMiddleware;
use Edict\Http\Middleware\SessionMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * The names that articles from the API can appear under. An author alone gives nobody
 * access: that takes a token (ApiTokenController). All routes sit behind RequireAdmin.
 */
final readonly class AuthorController
{
    public function __construct(private Environment $twig, private Authors $authors) {}

    public function manage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->page($request, $response);
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        ['name' => $name, 'bio' => $bio, 'ai' => $isAi] = $fields = self::fields($request);
        $error = Authors::problem($name, $bio);
        if ($error === null && !$this->authors->create($name, $bio, $isAi)) {
            $error = 'There is already an author with that name, or one very like it.';
        }

        return $error === null
            ? self::back($response, 'author-saved')
            : $this->page($request, $response->withStatus(422), ['error' => $error, 'entered' => $fields]);
    }

    /**
     * @param array<string, string> $args
     */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) ($args['id'] ?? 0);
        ['name' => $name, 'bio' => $bio, 'ai' => $isAi] = $fields = self::fields($request);
        $error = Authors::problem($name, $bio);
        if ($error !== null) {
            return $this->page($request, $response->withStatus(422), ['error' => $error, 'editing' => $id, 'entered' => $fields]);
        }
        $this->authors->update($id, $name, $bio, $isAi);

        return self::back($response, 'author-saved');
    }

    /**
     * @param array<string, string> $args
     */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return self::back($response, $this->authors->delete((int) ($args['id'] ?? 0)) ? 'author-deleted' : 'author-in-use');
    }

    /**
     * @return array{name: string, bio: string, ai: bool}
     */
    private static function fields(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();

        return [
            'name' => AdminAuthController::credential($body, 'name'),
            'bio' => AdminAuthController::credential($body, 'bio'),
            'ai' => is_array($body) && ($body['ai'] ?? null) === 'yes',
        ];
    }

    private static function back(ResponseInterface $response, string $notice): ResponseInterface
    {
        return $response->withStatus(303)->withHeader('Location', '/admin/authors?notice=' . $notice);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function page(ServerRequestInterface $request, ResponseInterface $response, array $data = []): ResponseInterface
    {
        $session = $request->getAttribute(SessionMiddleware::ATTRIBUTE);
        if (!$session instanceof Session) {
            throw new \LogicException('Authors must sit behind RequireAdmin');
        }
        $response->getBody()->write($this->twig->render('admin/authors.html.twig', $data + [
            'authors' => $this->authors->all(),
            'notice' => Notices::fromRequest($request),
            'error' => null,
            'editing' => null,
            'entered' => ['name' => '', 'bio' => '', 'ai' => true],
            'name_length' => Authors::MAX_NAME_LENGTH,
            'bio_length' => Authors::MAX_BIO_LENGTH,
            'csrf_field' => CsrfMiddleware::FIELD,
            'csrf_token' => $session->csrfToken,
        ]));

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
