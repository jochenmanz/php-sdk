<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use InvalidArgumentException;

// @mago-expect lint:cyclomatic-complexity — one small parser and matcher; splitting it would scatter the template rules
/**
 * @internal
 */
final readonly class RouteTemplate
{
    /** @var list<string> */
    private array $segments;

    /** Placeholders replaced by `{}`, so `/a/{x}` and `/a/{y}` compare equal. */
    public string $pattern;

    /** One digit per segment, `0` for a literal and `1` for a placeholder: lower sorts first. */
    public string $specificity;

    /**
     * @throws InvalidArgumentException when the path is not a valid template
     */
    public function __construct(
        public string $path,
    ) {
        $this->segments = self::parse($path);
        $this->pattern =
            '/'
            . implode('/', array_map(static fn(string $segment): string => self::isPlaceholder($segment)
                ? '{}'
                : self::canonicalLiteral($segment), $this->segments));
        $this->specificity = implode('', array_map(static fn(string $segment): string => self::isPlaceholder($segment)
            ? '1'
            : '0', $this->segments));
    }

    /**
     * @return list<string>|null null when the path is not absolute
     */
    public static function splitRequestPath(string $path): ?array
    {
        if ($path === '') {
            $path = '/';
        }

        return str_starts_with($path, '/') ? explode('/', substr($path, 1)) : null;
    }

    /**
     * Matches literal segments after percent-decoding so `a%3Ab` and `a:b` are equivalent.
     *
     * @param list<string> $requested raw segments from {@see self::splitRequestPath()}
     *
     * @return array<string, string>|null percent-decoded parameters, or `null` if the path does not match
     */
    public function bind(array $requested): ?array
    {
        if (count($this->segments) !== count($requested)) {
            return null;
        }

        $parameters = [];
        foreach ($this->segments as $index => $segment) {
            $actual = $requested[$index];
            if (!self::isPlaceholder($segment)) {
                // Decode both sides because a sidecar or proxy may send `:` for a route declared with `%3A`.
                if ($segment !== $actual && rawurldecode($segment) !== rawurldecode($actual)) {
                    return null;
                }
                continue;
            }

            if ($actual === '') {
                return null;
            }
            $parameters[substr($segment, 1, -1)] = rawurldecode($actual);
        }

        return $parameters;
    }

    /**
     * @return list<string>
     */
    private static function parse(string $path): array
    {
        if (!str_starts_with($path, '/')) {
            throw new InvalidArgumentException("Route path '{$path}' must start with '/'");
        }

        if ($path === '/') {
            return [''];
        }

        $segments = explode('/', substr($path, 1));
        foreach ($segments as $segment) {
            $partialBrace =
                (str_contains($segment, '{') || str_contains($segment, '}')) && !self::isPlaceholder($segment);
            if ($segment === '' || $partialBrace) {
                throw new InvalidArgumentException("Route path '{$path}' has an invalid segment '{$segment}'");
            }
        }

        return $segments;
    }

    /**
     * Normalizes literal segments to a single canonical encoding (so `/t/a%3Ab` and `/t/a:b` collide) and escapes
     * braces so they cannot collide with `{}` placeholder markers.
     */
    private static function canonicalLiteral(string $segment): string
    {
        return rawurlencode(rawurldecode($segment));
    }

    private static function isPlaceholder(string $segment): bool
    {
        return preg_match('/^\{[A-Za-z_][A-Za-z0-9_]*\}$/', $segment) === 1;
    }
}
