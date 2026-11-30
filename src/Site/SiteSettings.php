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
        public string $imprintEn = '',
        public string $privacyEn = '',
        public string $terms = '',
        public string $termsEn = '',
    ) {}

    /**
     * The footer's legal links for a page in $lang. An English page links the English
     * versions where there are any; everything else links the German ones, which are
     * the binding versions.
     *
     * @return list<array{label: string, url: string}>
     */
    public function legalLinks(?string $lang): array
    {
        $links = [];
        $all = [
            [$this->imprintLink($lang), 'Impressum', 'Legal notice'],
            [$this->privacyLink($lang), 'Datenschutz', 'Privacy'],
            [$this->termsLink($lang), 'Nutzungsbedingungen', 'Terms'],
        ];
        foreach ($all as [$link, $german, $english]) {
            if ($link !== null) {
                $links[] = ['label' => $link['lang'] === 'en' ? $english : $german, 'url' => $link['url']];
            }
        }

        return $links;
    }

    /**
     * @return array{url: string, lang: string}|null
     */
    public function imprintLink(?string $lang): ?array
    {
        return self::pick($this->imprint, $this->imprintEn, $lang);
    }

    /**
     * @return array{url: string, lang: string}|null
     */
    public function privacyLink(?string $lang): ?array
    {
        return self::pick($this->privacy, $this->privacyEn, $lang);
    }

    /**
     * @return array{url: string, lang: string}|null
     */
    public function termsLink(?string $lang): ?array
    {
        return self::pick($this->terms, $this->termsEn, $lang);
    }

    /**
     * @return array{url: string, lang: string}|null
     */
    private static function pick(string $german, string $english, ?string $lang): ?array
    {
        $url = self::legalUrl($english);
        if ($lang === 'en' && $url !== '') {
            return ['url' => $url, 'lang' => 'en'];
        }
        $url = self::legalUrl($german);

        return $url === '' ? null : ['url' => $url, 'lang' => 'de'];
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
        return new self($theme, $this->title, $this->description, $this->menu, $this->footer, $this->imprint, $this->privacy, $this->accent, $this->logo, $this->logoOnly, $this->favicon, $this->imprintEn, $this->privacyEn, $this->terms, $this->termsEn);
    }
}
