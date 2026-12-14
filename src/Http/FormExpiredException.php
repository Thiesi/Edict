<?php

declare(strict_types=1);

namespace Edict\Http;

use Slim\Exception\HttpForbiddenException;

/**
 * A form failed the CSRF check. Mostly it was open while the session changed, after
 * signing in again or "sign out everywhere", so the page says how to carry on.
 */
final class FormExpiredException extends HttpForbiddenException
{
    /** @var string */
    protected $message = 'The form was open too long. Go back and reload.';

    protected string $title = 'Please reload the form';
    protected string $description = 'The form was open too long. Go back and reload.';
}
