<?php

declare(strict_types=1);

namespace Edict\Auth\OAuth;

final readonly class ProviderIdentity
{
    public function __construct(
        public string $provider,
        public string $subject,
        public string $name,
        // When and how the person signed in there, if the provider says so ("auth_time" and "acr").
        public ?int $signedInAt = null,
        public string $strength = '',
    ) {}
}
