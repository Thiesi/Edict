<?php

declare(strict_types=1);

namespace Edict\Site;

/**
 * What every public page needs: the look, the name, and the links around the content.
 */
final readonly class SiteSettings
{
    /**
     * @param list<array{label: string, url: string}> $menu
     * @param list<array{label: string, url: string}> $footer
     */
    public function __construct(
        public string $theme,
        public string $title,
        public string $description,
        public array $menu,
        public array $footer,
        public string $imprint,
        public string $privacy,
        public string $accent = '',
        public int $logo = 0,
        public bool $logoOnly = false,
        public int $favicon = 0,
    ) {}

    /**
     * Where the Impressum link goes: a page here, an address elsewhere, or nowhere ('').
     */
    public function imprintUrl(): string
    {
        return self::legalUrl($this->imprint);
    }

    /**
     * Where the Datenschutz link goes: a page here, an address elsewhere, or nowhere ('').
     */
    public function privacyUrl(): string
    {
        return self::legalUrl($this->privacy);
    }

    /**
     * A legal page is the slug of a page here or an https:// address, for a network
     * whose Impressum and Datenschutz live on its main site. Anything else, say from
     * a hand-edited export, links nowhere instead of somewhere unsafe.
     */
    public static function legalUrl(string $value): string
    {
        if (self::isLegalAddress($value)) {
            return $value;
        }

        return preg_match('~^[a-z0-9]+(?:-[a-z0-9]+)*$~D', $value) === 1 ? '/' . $value : '';
    }

    public static function isLegalAddress(string $value): bool
    {
        return strlen($value) <= 500 && preg_match('~^https://[^\s/?#]+(?:[/?#]\S*)?$~iD', $value) === 1;
    }

    public function withTheme(string $theme): self
    {
        return new self($theme, $this->title, $this->description, $this->menu, $this->footer, $this->imprint, $this->privacy, $this->accent, $this->logo, $this->logoOnly, $this->favicon);
    }
}
