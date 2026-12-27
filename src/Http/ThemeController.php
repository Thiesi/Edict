<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Site\Package\InstalledThemes;
use Edict\Site\Package\ThemePackage;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/**
 * The files of an uploaded theme, for everyone. The address names the revision, so a
 * browser may keep what it got for good.
 */
final readonly class ThemeController
{
    public function __construct(private InstalledThemes $themes) {}

    /**
     * @param array<string, string> $args
     */
    public function file(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $path = $args['path'] ?? '';
        $type = ThemePackage::TYPES[pathinfo($path, PATHINFO_EXTENSION)] ?? null;
        $content = $type === null ? null : $this->themes->file($args['id'] ?? '', $args['revision'] ?? '', $path);
        if ($type === null || $content === null) {
            throw new HttpNotFoundException($request);
        }
        $response->getBody()->write($content);

        return $response
            ->withHeader('Content-Type', $type)
            ->withHeader('Cache-Control', 'public, max-age=31536000, immutable')
            // An SVG opened by itself is a page. This one can do nothing but be drawn.
            ->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cross-Origin-Resource-Policy', 'same-origin');
    }
}
