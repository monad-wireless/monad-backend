<?php

namespace App\Access;

/**
 * The text inside an event QR, and the code it carries.
 *
 * The QR holds a URL, `https://monad.dubec.dev/p/<code>`, so a visitor who scans it with the
 * phone's own camera lands on a page instead of on raw text. The app accepts that URL, any other
 * URL whose last path segment is the code, or the bare code typed by hand. All three normalise to
 * the same lowercase code.
 *
 * The code is an optional readable prefix plus 20 random characters from an alphabet without
 * look-alikes (31^20, about 99 bits), so a pass cannot be guessed and can still be typed.
 */
final class AccessPassCode
{
    /** No 0/o, 1/l/i: a code read off a poster must survive being typed. */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const RANDOM_LENGTH = 20;

    public const URL_PREFIX = 'https://monad.dubec.dev/p/';

    /** A fresh code: `<prefix>-<20 random characters>`, prefix optional and slugged. */
    public static function generate(string $prefix = ''): string
    {
        $random = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::RANDOM_LENGTH; ++$i) {
            $random .= self::ALPHABET[random_int(0, $max)];
        }
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($prefix)), '-');

        return $slug === '' ? $random : substr($slug, 0, 40) . '-' . $random;
    }

    /**
     * The code inside whatever the scanner read, or null when it cannot be one.
     *
     * Accepts a URL (the last non-empty path segment is the code) or a bare code. Whitespace and
     * case are ignored. Anything outside `[a-z0-9-]{8,64}` after that is not a code.
     */
    public static function parse(string $scanned): ?string
    {
        $text = strtolower(trim($scanned));
        if ($text === '') {
            return null;
        }
        if (str_contains($text, '://')) {
            $path = (string) parse_url($text, PHP_URL_PATH);
            $segments = array_values(array_filter(explode('/', $path), static fn (string $s) => $s !== ''));
            $text = $segments === [] ? '' : $segments[count($segments) - 1];
        }

        return preg_match('/^[a-z0-9-]{8,64}$/', $text) === 1 ? $text : null;
    }

    public static function url(string $code): string
    {
        return self::URL_PREFIX . $code;
    }
}
