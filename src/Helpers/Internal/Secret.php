<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

/**
 * Hides a token or key in what `var_dump()`, `print_r()` and error reports show of the object that holds it.
 *
 * @internal
 */
final class Secret
{
    private function __construct() {}

    /**
     * @return string|null null when no secret is set, which is worth knowing
     */
    public static function hide(#[\SensitiveParameter] ?string $secret): ?string
    {
        return $secret === null ? null : '(hidden)';
    }
}
