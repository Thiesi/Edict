<?php

declare(strict_types=1);

namespace Edict\Content;

/**
 * Who an article is by, if it isn't the admin's own. Not an account: an author can't
 * sign in, comment or be anyone's login.
 */
final readonly class Author
{
    public function __construct(
        public int $id,
        public string $slug,
        public string $name,
        public string $bio,
        public bool $isAi,
    ) {}

    /**
     * The mark of an AI author, in the article's language. It belongs wherever the name is.
     */
    public function mark(string $lang = 'en'): ?string
    {
        return $this->isAi ? ($lang === 'de' ? 'KI' : 'AI') : null;
    }

    /**
     * The name with its mark, as plain text: "PATCH: dev (AI)".
     */
    public function label(string $lang = 'en'): string
    {
        $mark = $this->mark($lang);

        return $mark === null ? $this->name : $this->name . ' (' . $mark . ')';
    }
}
