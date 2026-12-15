<?php
declare(strict_types=1);

/*
 * php-scoper configuration for the PDF runtime library (scripts/build-vendor.sh).
 *
 * Nextcloud apps share one class space: another app shipping a different tc-lib-pdf would collide
 * with ours. Every class of the library is therefore moved under OCA\Learning\Vendor\. The working
 * directory is the composer project (vendor-bin/pdf) after `composer install --no-dev`.
 *
 * Global constants stay as they are (the library reads K_PATH_FONTS and K_PATH_CACHE only when
 * they are defined); the app never defines them and passes the font files explicitly instead.
 */

use Isolated\Symfony\Component\Finder\Finder;

$skip = '#(^|/)(test|tests|util|examples|doc|resources)/#';

return [
    'prefix' => 'OCA\\Learning\\Vendor',
    'finders' => [
        Finder::create()->files()->in('vendor/tecnickcom')->notPath($skip)
            ->notName(['README.md', 'SECURITY.md', 'context7.json', 'Makefile', '*.xml', '*.dist', '.*']),
    ],
    'expose-global-constants' => true,
    'expose-global-classes' => false,
    'expose-global-functions' => false,
];
