<?php

/**
 * The five home pages (/, /ar, /hi, /zh, /tr): the language's prerendered
 * index.html with the admin's home sections as real text inside its <main>
 * (what a crawler reads; header, nav and footer stay) and as
 * window.__HOME_SECTIONS__ (what the app reads).
 * No saved sections, or a failing api: the prerendered file, unchanged.
 */

require __DIR__ . '/scripts/appearance-lib.php';

$lang = (string) ($_GET['lang'] ?? '');
$lang = in_array($lang, ['ar', 'hi', 'zh', 'tr'], true) ? $lang : 'en';
$path = __DIR__ . ($lang === 'en' ? '' : '/' . $lang) . '/index.html';
if (! is_readable($path)) {
    http_response_code(500);
    exit('Missing index.html');
}

header('Cache-Control: no-cache, must-revalidate');
header('Vary: Accept', false);
header('Link: </llms.txt>; rel="alternate"; type="text/plain", </.well-known/mcp/server-card.json>; rel="describedby"; type="application/json"');
foreach (explode(',', $_SERVER['HTTP_ACCEPT'] ?? '') as $range) {
    $parts = array_map('trim', explode(';', strtolower($range)));
    if ($parts[0] === 'text/markdown' && !preg_match('/;\s*q\s*=\s*0(?:\.0*)?\s*(?:;|$)/i', $range)) {
        require __DIR__.'/scripts/tool-search.php';
        header('Content-Type: text/markdown; charset=UTF-8');
        echo "# Frugal Domain\n\nOnline forms, converters, design and developer tools.\n\n";
        $prefix = 'https://frugaldomain.site'.($lang === 'en' ? '' : '/'.$lang);
        foreach (fg_search_tools('', $lang) as $tool) {
            echo "- [{$tool['name']}]({$tool['url']})\n";
        }
        echo "\n[Apps]($prefix/apps) · [Learn]($prefix/learn) · [Contact]($prefix/Contact-Us)\n";
        exit;
    }
}

$html = file_get_contents($path);
header('Content-Type: text/html; charset=UTF-8');
// Apply the public contact details to the existing entity in older snapshots.
$contact = [
    'telephone' => '+963954522678',
    // Provide a plain address for text-only readers and a structured location.
    'address' => 'Damascus, Syria',
    'location' => [
        '@type' => 'Place',
        'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Damascus', 'addressCountry' => 'SY'],
    ],
];
$html = preg_replace_callback('~(<script\b[^>]*type="application/ld\+json"[^>]*>)(.*?)</script>~is',
    static function (array $match) use ($contact): string {
        $node = json_decode($match[2], true);
        if (($node['@type'] ?? '') !== 'Organization' || ($node['@id'] ?? '') !== 'https://frugaldomain.site/#organization') {
            return $match[0];
        }
        return $match[1].json_encode(array_replace($node, $contact), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'</script>';
    }, $html) ?? $html;

// Previously deployed React bundles replace JSON-LD when Helmet updates the head.
$syncContact = <<<'HTML'
<script>
document.addEventListener("fg-seo-ready", () => {
  const contact = CONTACT_JSON;
  for (const script of document.head.querySelectorAll('script[type="application/ld+json"]')) {
    let node;
    try { node = JSON.parse(script.textContent); } catch { continue; }
    if (node?.["@type"] !== "Organization" || node["@id"] !== "https://frugaldomain.site/#organization") continue;
    if (node.telephone === contact.telephone && node.address === contact.address &&
        node.location?.address?.addressLocality === contact.location.address.addressLocality &&
        node.location?.address?.addressCountry === contact.location.address.addressCountry) continue;
    script.textContent = JSON.stringify({ ...node, ...contact });
  }
});
</script>
HTML;
$html = str_replace('</head>', str_replace('CONTACT_JSON', json_encode($contact, JSON_HEX_TAG), $syncContact).'</head>', $html);

// Register before application and third-party scripts, after the charset declaration.
$toolScript = __DIR__.'/scripts/home-webmcp.js';
$catalog = __DIR__.'/scripts/tool-catalog.json';
if (is_readable($toolScript) && is_readable($catalog) && ($head = stripos($html, '<script')) !== false) {
    $script = '<script id="frugal-tool-catalog" type="application/json">'
        .str_replace('<', '\u003c', file_get_contents($catalog)).'</script>'
        .'<script>'.file_get_contents($toolScript).'</script>';
    $html = substr_replace($html, $script, $head, 0);
}
// Keep a declarative GET tool outside React's root, even if application startup fails.
$form = '<form hidden action="/tool-search.php" method="get" toolname="search_frugal_catalog" '
    .'tooldescription="Search public Frugal Domain tools and return matching links in JSON.">'
    .'<input type="hidden" name="lang" value="'.$lang.'">'
    .'<label>Search keyword<input name="query" maxlength="100" required></label>'
    .'<button type="submit">Search</button></form>';
$html = str_replace('</body>', $form.'</body>', $html);
$sections = fg_fetch_appearance()['home_sections'] ?? [];
echo $sections ? fg_home_page($html, $sections, $lang) : $html;
