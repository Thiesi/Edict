<?php

declare(strict_types=1);

namespace Edict\Auth;

/**
 * A working API token, as a request carries it. The token itself is never kept.
 */
final readonly class ApiToken
{
    public function __construct(
        public int $id,
        public string $name,
        public bool $mayPublish,
        // Whose articles it writes and reaches; null for the admin's.
        public ?int $authorId = null,
    ) {}

    /**
     * Who wrote a draft, in the same place as the editor's own writer ID. A draft last
     * saved by this token can be saved again without naming its version.
     */
    public function writer(): string
    {
        return 'api-token-' . $this->id;
    }
}
