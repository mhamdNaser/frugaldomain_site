<?php
require __DIR__.'/scripts/tool-search.php';
header('Content-Type: application/json; charset=utf-8');
$query = $_GET['query'] ?? '';
if (!is_string($query) || strlen($query) > 400 || !preg_match('//u', $query)) {
    http_response_code(400);
    exit('{"error":"Invalid query"}');
}
echo json_encode(fg_search_tools($query, is_string($_GET['lang'] ?? null) ? $_GET['lang'] : 'en'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
