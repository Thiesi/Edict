<?php

declare(strict_types=1);

namespace Edict\Content;

/**
 * Markdown that Edict's own format can't hold. The message says what to change.
 */
final class MarkdownProblem extends \RuntimeException {}
