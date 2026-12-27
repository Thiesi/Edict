<?php

declare(strict_types=1);

namespace Edict\Site;

/**
 * Site settings in the `setting` table, read once per request. The admin can look at
 * another theme without applying it; only they see it.
 */
final class Settings
{
    public const MAX_LINKS = 12;
    private const MAX_LABEL = 60;
    private const MAX_URL = 500;
    private const MAX_TITLE = 100;
    private const MAX_DESCRIPTION = 300;

    public const MAX_WORDS = 500;
    private const MAX_AUTO_CLOSE_DAYS = 3650;

    /**
     * Every setting the export carries, with the type it must have. None is a secret:
     * credentials and keys live in .env and the admin tables, never here.
     */
    private const EXPORTED = [
        'title' => 'string',
        'description' => 'string',
        'menu' => 'links',
        'footer' => 'links',
        'theme' => 'string',
        'accent' => 'string',
        'logo' => 'int',
        'logo_only' => 'bool',
        'favicon' => 'int',
        'imprint' => 'string',
        'privacy' => 'string',
        'imprint_en' => 'string',
        'privacy_en' => 'string',
        'terms' => 'string',
        'terms_en' => 'string',
        'comment_default' => 'string',
        'comment_auto_close_days' => 'int',
        'comment_words' => 'strings',
        'comment_word_action' => 'string',
        'comment_alerts' => 'bool',
    ];

    private ?SiteSettings $loaded = null;
    private ?string $preview = null;
    /** @var array<string, mixed>|null */
    private ?array $values = null;

    public function __construct(private readonly \PDO $pdo, private readonly ThemeCatalog $themes) {}

    public function site(): SiteSettings
    {
        if ($this->loaded === null) {
            $values = $this->values();
            $theme = is_string($values['theme'] ?? null) && $this->themes->exists($values['theme']) ? $values['theme'] : Themes::DEFAULT;
            $this->loaded = new SiteSettings(
                $theme,
                self::text($values['title'] ?? null, 'Edict'),
                self::text($values['description'] ?? null, ''),
                self::links($values['menu'] ?? null),
                self::links($values['footer'] ?? null),
                self::text($values['imprint'] ?? null, ''),
                self::text($values['privacy'] ?? null, ''),
                Accent::parse(self::text($values['accent'] ?? null, '')) ?? '',
                is_int($values['logo'] ?? null) ? $values['logo'] : 0,
                ($values['logo_only'] ?? false) === true,
                is_int($values['favicon'] ?? null) ? $values['favicon'] : 0,
                self::text($values['imprint_en'] ?? null, ''),
                self::text($values['privacy_en'] ?? null, ''),
                self::text($values['terms'] ?? null, ''),
                self::text($values['terms_en'] ?? null, ''),
            );
        }

        return $this->preview === null ? $this->loaded : $this->loaded->withTheme($this->preview);
    }

    public function commentRules(): CommentRules
    {
        $values = $this->values();
        $words = [];
        foreach (is_array($values['comment_words'] ?? null) ? $values['comment_words'] : [] as $word) {
            if (is_string($word) && $word !== '') {
                $words[] = $word;
            }
        }
        $days = $values['comment_auto_close_days'] ?? 0;

        return new CommentRules(
            ($values['comment_default'] ?? null) === 'hold' ? 'hold' : 'open',
            is_int($days) && $days > 0 ? $days : 0,
            $words,
            ($values['comment_word_action'] ?? null) === 'reject' ? 'reject' : 'hold',
            ($values['comment_alerts'] ?? true) !== false,
        );
    }

    /**
     * The comment settings form.
     *
     * @param array<mixed> $form
     *
     * @return array<string, string> what is wrong, by field; nothing is stored then
     */
    public function saveCommentRules(array $form): array
    {
        $errors = [];
        $mode = self::field($form, 'comment_default');
        $action = self::field($form, 'comment_word_action');
        $days = trim(self::field($form, 'comment_auto_close_days'));
        if ($days === '') {
            $days = '0';
        }
        if (preg_match('~^[0-9]{1,4}$~D', $days) !== 1 || (int) $days > self::MAX_AUTO_CLOSE_DAYS) {
            $errors['comment_auto_close_days'] = 'Please enter a number of days up to ' . self::MAX_AUTO_CLOSE_DAYS . ', or 0 for never.';
        }
        $words = [];
        foreach (preg_split('~\R~u', self::field($form, 'comment_words')) ?: [] as $line) {
            $word = mb_strtolower(trim($line));
            if ($word !== '' && !in_array($word, $words, true)) {
                $words[] = mb_substr($word, 0, 100);
            }
        }
        if (count($words) > self::MAX_WORDS) {
            $errors['comment_words'] = 'Up to ' . self::MAX_WORDS . ' words or phrases.';
        }
        if ($errors === []) {
            $this->store([
                'comment_default' => $mode === 'hold' ? 'hold' : 'open',
                'comment_auto_close_days' => (int) $days,
                'comment_words' => $words,
                'comment_word_action' => $action === 'reject' ? 'reject' : 'hold',
                'comment_alerts' => self::field($form, 'comment_alerts') === '1',
            ]);
        }

        return $errors;
    }

    /**
     * This request only, and only for the admin: see SitePreviewMiddleware.
     */
    public function preview(?string $theme): void
    {
        $this->preview = $theme !== null && $this->themes->exists($theme) ? $theme : null;
    }

    /**
     * The accent colour, logo and icon. A null image leaves it as it is, 0 removes it.
     *
     * @param array<mixed> $form
     *
     * @return array<string, string> what is wrong, by field; nothing is stored then
     */
    public function saveLook(array $form, ?int $logo, ?int $favicon): array
    {
        $accent = '';
        if (self::field($form, 'accent_mode') === 'own') {
            $accent = Accent::parse(self::field($form, 'accent')) ?? '';
            if ($accent === '') {
                return ['accent' => 'Please choose a colour, such as #1a56db.'];
            }
        }
        $values = ['accent' => $accent, 'logo_only' => self::field($form, 'logo_only') === '1'];
        if ($logo !== null) {
            $values['logo'] = $logo;
        }
        if ($favicon !== null) {
            $values['favicon'] = $favicon;
        }
        $this->store($values);

        return [];
    }

    public function applyTheme(string $theme): bool
    {
        if (!$this->themes->exists($theme)) {
            return false;
        }
        $this->store(['theme' => $theme]);

        return true;
    }

    /**
     * Checks and stores the form on the site settings page.
     *
     * @param array<mixed> $form
     *
     * @return array<string, string> what is wrong, by field; nothing is stored then
     */
    public function save(array $form): array
    {
        $errors = [];
        $title = trim(self::field($form, 'title'));
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            $errors['title'] = 'Please enter a site name of up to ' . self::MAX_TITLE . ' characters.';
        }
        $description = trim(self::field($form, 'description'));
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            $errors['description'] = 'The description can have up to ' . self::MAX_DESCRIPTION . ' characters.';
        }
        $values = ['title' => $title, 'description' => $description];
        foreach (['menu', 'footer'] as $name) {
            $parsed = self::parseLinks(self::field($form, $name));
            if (is_string($parsed)) {
                $errors[$name] = $parsed;
            } else {
                $values[$name] = $parsed;
            }
        }
        foreach (['imprint', 'privacy', 'terms'] as $name) {
            // An address elsewhere wins over a page here: it's typed on purpose.
            $address = trim(self::field($form, $name . '_url'));
            if ($address !== '') {
                if (!SiteSettings::isLegalAddress($address)) {
                    $errors[$name] = 'An address elsewhere starts with https://.';
                }
                $values[$name] = $address;
            } else {
                $slug = self::field($form, $name);
                if ($slug !== '' && preg_match('~^[a-z0-9]+(?:-[a-z0-9]+)*$~D', $slug) !== 1) {
                    $errors[$name] = 'Please choose one of the pages.';
                }
                $values[$name] = $slug;
            }

            // The English version: an address elsewhere, or the path of a page here.
            $english = trim(self::field($form, $name . '_en'));
            $problem = 'The English version is an https:// address or the path of a page here, such as /imprint.';
            if (str_starts_with($english, '/')) {
                $english = substr($english, 1);
                if (preg_match('~^[a-z0-9]+(?:-[a-z0-9]+)*$~D', $english) !== 1) {
                    $errors[$name . '_en'] = $problem;
                }
            } elseif ($english !== '' && !SiteSettings::isLegalAddress($english)) {
                $errors[$name . '_en'] = $problem;
            }
            $values[$name . '_en'] = $english;
        }

        if ($errors === []) {
            $this->store($values);
        }

        return $errors;
    }

    /**
     * The stored settings, for the export. Only what was ever saved: anything else
     * keeps its default after a restore, too.
     *
     * @return array<string, mixed>
     */
    public function export(): array
    {
        return array_intersect_key($this->values(), self::EXPORTED);
    }

    /**
     * Checks settings from an export before anything is written. Keys this version
     * doesn't know are ignored, so an export from a newer version still restores.
     *
     * @param array<mixed> $values
     *
     * @return string|null what is wrong, or null
     */
    public static function importProblem(array $values): ?string
    {
        foreach (self::EXPORTED as $key => $type) {
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $value = $values[$key];
            $ok = match ($type) {
                'string' => is_string($value),
                'int' => is_int($value) && $value >= 0,
                'bool' => is_bool($value),
                'strings' => is_array($value) && array_is_list($value) && array_filter($value, static fn(mixed $item): bool => !is_string($item)) === [],
                default => is_array($value) && array_is_list($value) && array_filter(
                    $value,
                    static fn(mixed $link): bool => !is_array($link) || !is_string($link['label'] ?? null) || !is_string($link['url'] ?? null),
                ) === [],
            };
            if (!$ok) {
                return "The setting \"$key\" has the wrong type.";
            }
        }

        return null;
    }

    /**
     * Stores settings checked by importProblem(), replacing those of the same name.
     *
     * @param array<mixed> $values
     */
    public function import(array $values): void
    {
        $known = [];
        foreach (array_keys(self::EXPORTED) as $key) {
            if (array_key_exists($key, $values)) {
                $known[$key] = $key === 'menu' || $key === 'footer' ? self::links($values[$key]) : $values[$key];
            }
        }
        $this->store($known);
    }

    /**
     * Links as the form shows them: one per line, "Label | address".
     *
     * @param list<array{label: string, url: string}> $links
     */
    public static function linesOf(array $links): string
    {
        return implode("\n", array_map(static fn(array $link): string => $link['label'] . ' | ' . $link['url'], $links));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function store(array $values): void
    {
        $upsert = $this->pdo->prepare('INSERT INTO setting (key, value) VALUES (?, ?::jsonb) ON CONFLICT (key) DO UPDATE SET value = excluded.value');
        foreach ($values as $key => $value) {
            $upsert->execute([$key, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        }
        $this->loaded = null;
        $this->values = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        if ($this->values === null) {
            $this->values = [];
            $stmt = $this->pdo->query('SELECT key, value::text AS value FROM setting');
            foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
                if (is_array($row) && is_string($row['key'] ?? null) && is_string($row['value'] ?? null)) {
                    $this->values[$row['key']] = json_decode($row['value'], true);
                }
            }
        }

        return $this->values;
    }

    /**
     * @return list<array{label: string, url: string}>|string the links, or what is wrong
     */
    private static function parseLinks(string $text): array|string
    {
        $links = [];
        foreach (preg_split('~\R~u', $text) ?: [] as $number => $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = explode('|', $line, 2);
            $label = trim($parts[0]);
            $url = trim($parts[1] ?? '');
            if ($label === '' || $url === '' || mb_strlen($label) > self::MAX_LABEL || strlen($url) > self::MAX_URL) {
                return 'Line ' . ($number + 1) . ': write "Label | address", with a label of up to ' . self::MAX_LABEL . ' characters.';
            }
            if (!self::isSafeUrl($url)) {
                return 'Line ' . ($number + 1) . ': an address starts with / or https://, or is a mailto: link.';
            }
            $links[] = ['label' => $label, 'url' => $url];
        }
        if (count($links) > self::MAX_LINKS) {
            return 'Up to ' . self::MAX_LINKS . ' links.';
        }

        return $links;
    }

    private static function isSafeUrl(string $url): bool
    {
        return preg_match('~^(/(?!/)\S*|https?://[^\s/]+\S*|mailto:\S+)$~iD', $url) === 1;
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    private static function links(mixed $value): array
    {
        $links = [];
        foreach (is_array($value) ? $value : [] as $link) {
            if (is_array($link) && is_string($link['label'] ?? null) && is_string($link['url'] ?? null) && self::isSafeUrl($link['url'])) {
                $links[] = ['label' => $link['label'], 'url' => $link['url']];
            }
        }

        return $links;
    }

    private static function text(mixed $value, string $default): string
    {
        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * @param array<mixed> $form
     */
    private static function field(array $form, string $name): string
    {
        $value = $form[$name] ?? null;

        return is_string($value) ? str_replace("\0", '', $value) : '';
    }
}
