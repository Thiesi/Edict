<?php

declare(strict_types=1);

namespace Edict\Site\Package;

/**
 * An uploaded theme can't be used, with everything that is wrong with it, so it can be
 * fixed in one pass. The messages may quote the package: show them as text only.
 */
final class ThemeRefused extends \RuntimeException
{
    private const MAX_PROBLEMS = 20;

    /** @var list<string> */
    public readonly array $problems;

    /**
     * @param list<string> $problems
     */
    public function __construct(array $problems)
    {
        $more = count($problems) - self::MAX_PROBLEMS;
        $this->problems = $more > 0 ? [...array_slice($problems, 0, self::MAX_PROBLEMS), "And $more more."] : $problems;
        parent::__construct(implode(' ', $this->problems));
    }
}
