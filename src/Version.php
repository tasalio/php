<?php

declare(strict_types=1);

namespace Tasalio;

/**
 * The package, as it names itself on the wire (`$lib`, `$lib_version`, client reports).
 *
 * Composer takes versions from tags, so this constant is the only place the version is written
 * down. The release workflow refuses a tag that disagrees with it.
 */
final class Version
{
    public const VERSION = '0.6.0';

    /** The version of the Tasalio SDK spec this package implements, sent as `$spec`. */
    public const SPEC = '1.6.0';

    public const LIB = 'tasalio-php';
}
