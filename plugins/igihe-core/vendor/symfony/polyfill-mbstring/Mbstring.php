<?php

/*
 * This file is part of the Symfony Polyfill package.
 *
 * (c) Nicolas Grekas <p@tchwork.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Polyfill\Mbstring;

final class Mbstring
{
    public static function mb_strtolower($string, $encoding = null)
    {
        if (null === $encoding) {
            $encoding = 'UTF-8';
        }

        // Custom implementation for lowercase conversion
        $string = html_entity_decode($string, ENT_QUOTES | ENT_HTML5, $encoding);
        $string = preg_replace_callback('/[^\x00-\x7F]/u', function ($match) {
            return strtolower($match[0]);
        }, $string);

        return strtolower($string);
    }

    // Additional mbstring functions can be added here if needed.
}
