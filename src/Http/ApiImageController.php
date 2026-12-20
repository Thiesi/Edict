<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Auth\ApiToken;
use Edict\Http\Middleware\RequireApiToken;
use Edict\Media\ApiImages;
use Edict\Media\MediaError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Images for articles written from outside (docs/API.md), behind RequireApiToken.
 */
final readonly class ApiImageController
{
    public function __construct(private ApiImages $images) {}

    /**
     * The file is the request's body, as it is. PUT, because PHP limits the size of a POST
     * before this code could say what is wrong.
     */
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $name = $request->getQueryParams()['name'] ?? null;
        $declared = $request->getHeaderLine('Content-Length');
        $body = $request->getBody()->detach();
        $stream = fopen('php://temp', 'w+b');
        if (!is_resource($body) || $stream === false) {
            return self::json($response->withStatus(400), ['error' => 'The image could not be read. Please send it again.']);
        }
        // Sent as a form or as JSON, which some clients do by default, it has been read once already.
        rewind($body);
        // Counted while reading, since the body doesn't know its size before. One byte too many is enough to tell.
        $size = (int) stream_copy_to_stream($body, $stream, ApiImages::MAX_BYTES + 1);
        if ($size === 0) {
            return self::json($response->withStatus(400), ['error' => 'Please send the image file as the request’s body.']);
        }
        if ($size <= ApiImages::MAX_BYTES && ctype_digit($declared) && (int) $declared !== $size) {
            return self::json($response->withStatus(400), ['error' => 'The image arrived incomplete. Please send it again.']);
        }
        rewind($stream);

        try {
            return self::image($response->withStatus(201), $this->images->store(is_string($name) ? $name : 'image', $size, $stream, self::token($request)->authorId));
        } catch (MediaError $e) {
            return self::json($response->withStatus(422), ['error' => $e->getMessage()]);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $media = $this->images->find((int) ($args['id'] ?? 0), self::token($request)->authorId);

        return $media === null
            ? self::json($response->withStatus(404), ['error' => 'There is no such image among those this token can use.'])
            : self::image($response, $media);
    }

    /**
     * @param array<string, mixed> $media
     */
    private static function image(ResponseInterface $response, array $media): ResponseInterface
    {
        return self::json($response, [
            'id' => $media['id'],
            'status' => $media['status'],
            'error' => $media['error'],
            'width' => $media['width'],
            'height' => $media['height'],
        ]);
    }

    private static function token(ServerRequestInterface $request): ApiToken
    {
        $token = $request->getAttribute(RequireApiToken::ATTRIBUTE);

        return $token instanceof ApiToken ? $token : throw new \LogicException('The API must sit behind RequireApiToken');
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(ResponseInterface $response, array $data): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
