<?php
declare(strict_types=1);

/**
 * Small, dependency-free UI localisation layer.
 *
 * Swedish is the source language: translation keys are the original Swedish
 * strings and the Swedish catalogue is therefore implicit. English strings
 * live in src/locales/en.json. The choice is kept in a cookie and, for signed-in
 * users, in user_settings as well.
 */
final class I18n
{
    public const COOKIE = 'idm_locale';
    public const SUPPORTED = ['sv', 'en'];
    private const DEFAULT_LOCALE = 'sv';
    private const COOKIE_TTL = 31536000;

    private static bool $booted = false;
    private static string $current = self::DEFAULT_LOCALE;
    /** @var array<string,string>|null */
    private static ?array $catalog = null;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        $requested = self::normalise(isset($_GET['lang']) ? (string)$_GET['lang'] : null);
        $user = Auth::userOrNull();
        $saved = null;
        if ($user !== null) {
            $stmt = Database::pdo()->prepare('SELECT value FROM user_settings WHERE user_id = ? AND key = ?');
            $stmt->execute([(int)$user['id'], 'locale']);
            $saved = self::normalise($stmt->fetchColumn() ?: null);
        }
        $cookie = self::normalise(isset($_COOKIE[self::COOKIE]) ? (string)$_COOKIE[self::COOKIE] : null);
        $configured = self::normalise(getenv('APP_LANGUAGE') ?: null);

        if ($requested !== null) {
            $current = $requested;
        } elseif ($saved !== null) {
            $current = $saved;
        } elseif ($cookie !== null) {
            $current = $cookie;
        } elseif ($configured !== null) {
            $current = $configured;
        } else {
            $current = self::fromAcceptLanguage((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) ?? self::DEFAULT_LOCALE;
        }
        self::$current = $current;

        if (!headers_sent()) {
            header('Vary: Accept-Language, Cookie');
        }
        if ($requested !== null && $user !== null) {
            Database::pdo()->prepare(
                'INSERT INTO user_settings (user_id, key, value) VALUES (?, ?, ?)
                 ON CONFLICT(user_id, key) DO UPDATE SET value = excluded.value'
            )->execute([(int)$user['id'], 'locale', $current]);
        }
        if (!headers_sent()) {
            $path = getenv('COOKIE_PATH') ?: '/';
            setcookie(self::COOKIE, self::$current, [
                'expires' => time() + self::COOKIE_TTL,
                'path' => $path,
                'secure' => request_is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    public static function current(): string
    {
        return self::$current;
    }

    public static function isEnglish(): bool
    {
        return self::$current === 'en';
    }

    /**
     * The Swedish source string is the key. Unknown keys stay Swedish instead
     * of disappearing, which also keeps development fallbacks readable.
     */
    public static function translate(string $text, array $params = []): string
    {
        $out = $text;
        if (self::$current === 'en') {
            $out = self::catalog()[$text] ?? $text;
        }
        if ($params !== []) {
            $replacements = [];
            foreach ($params as $key => $value) {
                $replacements['{' . $key . '}'] = (string)$value;
            }
            $out = strtr($out, $replacements);
        }
        return $out;
    }

    /** @return array<string,string> */
    public static function forClient(): array
    {
        return self::$current === 'en' ? self::catalog() : [];
    }

    /**
     * Translate text nodes and user-facing attributes in a rendered HTML page.
     * Code examples, scripts, styles and textareas are intentionally untouched.
     */
    public static function localizeHtml(string $html): string
    {
        if (self::$current !== 'en' || trim($html) === '') {
            return $html;
        }
        $map = self::catalog();
        if ($map === []) {
            return $html;
        }
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = true;
        $ok = $dom->loadHTML($html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok) {
            return $html;
        }
        if ($dom->documentElement !== null) {
            $dom->documentElement->setAttribute('lang', self::$current);
        }
        $xpath = new DOMXPath($dom);
        $skip = ['script' => true, 'style' => true, 'code' => true, 'pre' => true, 'textarea' => true];
        foreach ($xpath->query('//text()') ?: [] as $node) {
            $parent = $node->parentNode;
            if ($parent !== null && isset($skip[strtolower($parent->nodeName)])) {
                continue;
            }
            $old = (string)$node->nodeValue;
            if (!preg_match('/^(\s*)(.*?)(\s*)$/su', $old, $m)) {
                continue;
            }
            $normalised = preg_replace('/\s+/u', ' ', $m[2]);
            if ($normalised === null || $normalised === '') {
                continue;
            }
            if (isset($map[$normalised])) {
                $node->nodeValue = $m[1] . $map[$normalised] . $m[3];
            }
        }
        foreach (['placeholder', 'aria-label', 'title', 'alt'] as $attribute) {
            foreach ($xpath->query('//*[@' . $attribute . ']') ?: [] as $element) {
                $old = $element->getAttribute($attribute);
                $normalised = preg_replace('/\s+/u', ' ', trim($old));
                if ($normalised !== null && isset($map[$normalised])) {
                    $element->setAttribute($attribute, $map[$normalised]);
                }
            }
        }
        $out = $dom->saveHTML();
        return $out === false ? $html : $out;
    }

    /** @return array<string,string> */
    private static function catalog(): array
    {
        if (self::$catalog === null) {
            $file = __DIR__ . '/locales/en.json';
            $loaded = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
            self::$catalog = is_array($loaded) ? $loaded : [];
        }
        return self::$catalog;
    }

    /** URL that selects a language while keeping the current query string. */
    public static function switchUrl(string $locale): string
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }
        $query = parse_url($uri, PHP_URL_QUERY);
        $params = [];
        if (is_string($query) && $query !== '') {
            parse_str($query, $params);
        }
        $params['lang'] = in_array($locale, self::SUPPORTED, true) ? $locale : self::DEFAULT_LOCALE;
        return $path . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private static function normalise(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = strtolower(trim($value));
        $value = substr($value, 0, 5);
        if (in_array($value, self::SUPPORTED, true)) {
            return $value;
        }
        // Accept values such as en-US / sv_SE from environment configuration.
        $prefix = strtolower(substr($value, 0, 2));
        return in_array($prefix, self::SUPPORTED, true) ? $prefix : null;
    }

    /** Pick the highest-quality supported language from an Accept-Language header. */
    private static function fromAcceptLanguage(string $header): ?string
    {
        if (trim($header) === '') {
            return null;
        }
        $best = null;
        $bestQ = 0.0;
        $order = 0;
        $bestOrder = PHP_INT_MAX;
        foreach (explode(',', $header) as $item) {
            $order++;
            $parts = explode(';', trim($item));
            $tag = strtolower(trim($parts[0]));
            $q = 1.0;
            foreach (array_slice($parts, 1) as $part) {
                if (preg_match('/^q=([0-9.]+)$/i', trim($part), $m)) {
                    $q = (float)$m[1];
                }
            }
            if ($q <= 0) {
                continue;
            }
            $prefix = substr($tag, 0, 2);
            if (!in_array($prefix, self::SUPPORTED, true)) {
                continue;
            }
            if ($q > $bestQ || ($q === $bestQ && $order < $bestOrder)) {
                $best = $prefix;
                $bestQ = $q;
                $bestOrder = $order;
            }
        }
        return $best;
    }
}

function t(string $text, array $params = []): string
{
    return I18n::translate($text, $params);
}

/** Compact SV/EN link group for the navbar and auth page. */
function locale_switch_links(): string
{
    $current = I18n::current();
    $out = '<div class="btn-group btn-group-sm" role="group" aria-label="' . h(t('Språk')) . '">';
    foreach (['sv' => 'SV', 'en' => 'EN'] as $code => $label) {
        $active = $current === $code;
        $out .= '<a class="btn btn-sm ' . ($active ? 'btn-secondary' : 'btn-outline-secondary') . '"'
            . ' href="' . h(I18n::switchUrl($code)) . '" hreflang="' . $code . '" lang="' . $code . '"'
            . ($active ? ' aria-current="true"' : '') . '>' . $label . '</a>';
    }
    return $out . '</div>';
}
