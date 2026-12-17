<?php
function fg_search_tools(string $query, string $lang = 'en'): array
{
    $prefix = in_array($lang, ['ar','hi','zh','tr'], true) ? '/'.$lang : '';
    $catalog = json_decode(file_get_contents(__DIR__.'/tool-catalog.json'), true, 8, JSON_THROW_ON_ERROR);
    $words = array_unique(preg_split('/\s+/u', strtolower($query), -1, PREG_SPLIT_NO_EMPTY));
    $matches = [];
    foreach ($catalog as $row) {
        $text = strtolower(implode(' ', $row));
        foreach ($words as $word) {
            if (!str_contains($text, $word)) {
                continue 2;
            }
        }
        $matches[] = ['name' => $row[$lang === 'ar' ? 2 : 1], 'url' => 'https://frugaldomain.site'.$prefix.'/'.$row[0]];
    }
    return $matches;
}
