<?php

declare(strict_types=1);

namespace Edict\Auth\OAuth;

/**
 * A security event token that is not from Google, not for this site, or not
 * readable. The message goes to the log and never contains the token.
 */
final class SecurityEventRejected extends \RuntimeException {}
