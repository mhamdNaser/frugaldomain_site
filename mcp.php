<?php
// Stateless Streamable HTTP. Only the local public catalog is accessible.
require __DIR__.'/scripts/tool-search.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== 'https://frugaldomain.site') {
    http_response_code(403);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    http_response_code(415);
    exit;
}
function fg_reply($id, array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(['jsonrpc'=>'2.0','id'=>$id] + $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function fg_error($id, int $code, string $message, int $status = 200): never
{
    fg_reply($id, ['error'=>compact('code','message')], $status);
}
$raw = file_get_contents('php://input', false, null, 0, 16385);
if (strlen($raw) > 16384) {
    http_response_code(413);
    exit;
}
$request = json_decode($raw, false, 16);
if (json_last_error()) {
    fg_error(null, -32700, 'Parse error', 400);
}
$id = $request->id ?? null;
$method = $request->method ?? null;
if (($request->jsonrpc ?? null) !== '2.0' || !is_string($method) ||
    (property_exists($request, 'id') && !is_int($id) && !is_string($id))) {
    fg_error(null, -32600, 'Invalid request', 400);
}
if ($id === null) {
    http_response_code(202);
    exit;
}
$card = json_decode(file_get_contents(__DIR__.'/.well-known/mcp/server-card.json'));
$tool = [
    'name'=>'find_frugal_tools',
    'description'=>$card->description,
    'inputSchema'=>['type'=>'object','properties'=>['query'=>['type'=>'string','maxLength'=>100]],'additionalProperties'=>false],
    'annotations'=>['readOnlyHint'=>true],
];
switch ($method) {
    case 'initialize':
        $result = ['protocolVersion'=>$card->protocolVersion, 'capabilities'=>$card->capabilities,
            'serverInfo'=>['name'=>$card->name,'version'=>$card->version]];
        break;
    case 'ping':
        $result = (object)[];
        break;
    case 'tools/list':
        $result = ['tools'=>[$tool]];
        break;
    case 'tools/call':
        $args = $request->params->arguments ?? (object)[];
        $query = $args->query ?? '';
        if (($request->params->name ?? '') !== $tool['name'] || !is_object($args)
            || array_diff(array_keys((array)$args), ['query']) || !is_string($query) || !preg_match('/^.{0,100}$/usD', $query)) {
            fg_error($id, -32602, 'Invalid tool or arguments');
        }
        $result = ['content'=>[['type'=>'text','text'=>json_encode(fg_search_tools($query), JSON_UNESCAPED_SLASHES)]]];
        break;
    default:
        fg_error($id, -32601, 'Method not found');
}
fg_reply($id, ['result'=>$result]);
