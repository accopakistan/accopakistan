<?php

namespace App\LiveEditor;

class HtmlRisk
{
    /** Does any string in the value contain markup that can run code or embed other sites? */
    public static function found(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::found($item)) {
                    return true;
                }
            }

            return false;
        }

        if (! is_string($value)) {
            return false;
        }

        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
        $compact = preg_replace('/[\x00-\x20]+/', '', $decoded);

        return preg_match('~<\s*/?\s*(script|iframe|object|embed|applet|form|input|button|style|link|meta|base|svg|math|template)\b~i', $decoded)
            || preg_match('~<[^>]*[\s/"\']on[a-z]+\s*=~i', $decoded)
            || preg_match('~(javascript|vbscript):|data:text/html~i', $compact);
    }
}
