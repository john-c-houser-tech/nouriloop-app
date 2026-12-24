<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Whether a stored or sent path can be redirected to without leaving the site.
 *
 * It must start with a single "/". Browsers read "//" and "/\" as the start of another
 * site's address, and drop tabs and newlines before looking, so "/<tab>/" is one too.
 */
final class InternalPath
{
    public static function isSafe(?string $path): bool
    {
        return $path !== null && preg_match('#^/(?![/\\\\])[^\x00-\x1F\x7F]*$#D', $path) === 1;
    }
}
