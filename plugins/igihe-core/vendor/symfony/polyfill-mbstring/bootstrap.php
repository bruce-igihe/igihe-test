<?php

/*
 * This file is part of the Symfony Polyfill package.
 *
 * (c) Nicolas Grekas <p@tchwork.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Include the Mbstring class manually
require_once __DIR__ . '/Mbstring.php';

use Symfony\Polyfill\Mbstring\Mbstring;

if (!function_exists('mb_strtolower')) {
    function mb_strtolower($string, $encoding = null)
    {
        return Mbstring::mb_strtolower($string, $encoding);
    }
}

// Additional mbstring functions can be polyfilled here if needed.
