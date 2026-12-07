<?php namespace Asyntai\Chatbot\Classes;

use Throwable;

/**
 * Pages where the owner does not want the chatbot.
 *
 * The owner writes one address per line, as a path ("/checkout") or a full
 * address. "*" stands for any text, so "/account/*" covers every page under
 * /account, and /account itself.
 */
class HiddenPages
{
    const KEY = 'hidden_paths';

    /** Rules of this request, read once. */
    private static $cache = null;

    /** The saved rules, one per entry, already cleaned. */
    public static function rules(): array
    {
        if (self::$cache === null) {
            self::$cache = self::parse(State::get(self::KEY));
        }

        return self::$cache;
    }

    /** Clean the owner's text and store it. Returns the rules kept. */
    public static function save(string $text): array
    {
        $rules = self::parse($text);
        if ($rules) {
            State::set(self::KEY, implode("\n", $rules));
        }
        else {
            State::forget(self::KEY);
        }
        self::$cache = $rules;

        return $rules;
    }

    /** Whether the chatbot stays off the page being shown now. */
    public static function hiddenHere(): bool
    {
        $rules = self::rules();
        if (!$rules) {
            return false;
        }

        try {
            $path = '/' . ltrim((string) \Request::path(), '/');
        }
        catch (Throwable $e) {
            return false;
        }

        return self::matches($path, $rules);
    }

    /** Whether a path is covered by one of the rules. */
    public static function matches(string $path, array $rules): bool
    {
        $path = self::normalise($path);
        if ($path === '') {
            return false;
        }

        foreach ($rules as $rule) {
            if (strpos($rule, '*') === false) {
                if ($path === $rule) {
                    return true;
                }
                continue;
            }

            $regex = '#^' . str_replace('\*', '.*', preg_quote($rule, '#')) . '$#i';
            if (preg_match($regex, $path)) {
                return true;
            }
            // "/account/*" also covers "/account".
            if (substr($rule, -2) === '/*' && $path === (substr($rule, 0, -2) === '' ? '/' : substr($rule, 0, -2))) {
                return true;
            }
        }

        return false;
    }

    /** The owner's lines as clean rules, without repeats. */
    public static function parse(string $text): array
    {
        $rules = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $rule = self::normalise(self::toPath($line));
            if ($rule !== '' && !in_array($rule, $rules, true)) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /** A full address becomes its path on this site. */
    private static function toPath(string $line): string
    {
        $line = trim($line);
        if ($line === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $line)) {
            $line = (string) parse_url($line, PHP_URL_PATH);
            if ($line === '') {
                $line = '/';
            }
            // A site in a sub-folder: the folder is not part of the page path.
            $base = rtrim((string) parse_url(State::siteUrl(), PHP_URL_PATH), '/');
            if ($base !== '' && stripos($line, $base) === 0) {
                $line = substr($line, strlen($base));
                $line = $line === '' ? '/' : $line;
            }
        }

        return $line;
    }

    /** Lower case, one leading slash, no trailing slash, no query. */
    private static function normalise(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        $path = preg_replace('/[?#].*$/', '', $path);
        $path = rawurldecode((string) $path);
        $path = '/' . ltrim((string) $path, '/');
        $path = preg_replace('#/{2,}#', '/', $path);
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        return mb_strtolower((string) $path);
    }
}
