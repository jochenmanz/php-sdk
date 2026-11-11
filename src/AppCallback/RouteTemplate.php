<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use InvalidArgumentException;

// @mago-expect lint:cyclomatic-complexity — one small parser and matcher; splitting it would scatter the template rules
/**
 * A parsed route path such as `/actors/{actorType}/{actorId}`. Every placeholder fills one whole, non-empty segment.
 *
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
     * Splits a request path into raw segments.
     *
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
     * A literal segment matches when it is equal after percent-decoding, so `a%3Ab` and `a:b` are the same segment.
     *
     * @param list<string> $requested raw segments from {@see self::splitRequestPath()}
     *
     * @return array<string, string>|null percent-decoded parameters, or null when the path does not fit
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
                // Decoded on both sides: a sidecar or proxy may send `:` where a route was declared as `%3A`.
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
     * One spelling for every encoding of a literal segment, so `/t/a%3Ab` and `/t/a:b` count as the same route. It also
     * cannot contain braces, so it never collides with the `{}` placeholder mark.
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
