<?php

namespace App\Services\Shopify;

use InvalidArgumentException;

final class SalesTagQuery
{
    public static function build(string $input, bool $includeNotes = false): string
    {
        $tags = array_values(array_unique(array_filter(array_map('trim', explode(',', $input)), fn ($tag) => $tag !== '')));
        if (!$tags) {
            throw new InvalidArgumentException('Configura al menos una etiqueta de ventas.');
        }

        $terms = [];
        foreach ($tags as $tag) {
            $quoted = '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $tag).'"';
            $terms[] = 'tag:'.$quoted;
            if ($includeNotes) {
                $terms[] = 'note:'.$quoted;
            }
        }

        return '('.implode(' OR ', $terms).')';
    }
}
