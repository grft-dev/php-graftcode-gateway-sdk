<?php

declare(strict_types=1);

use Graftcode\Gateway\McpRequestHost;

require dirname(__DIR__) . '/vendor/autoload.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path !== '/mcp') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found. POST JSON-RPC to /mcp\n";
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

static $initialized = false;
if (!$initialized) {
    $argsJson = getenv('GRAFTCODE_GG_ARGS_JSON');
    if ($argsJson === false || $argsJson === '') {
        $configFile = dirname(__DIR__) . '/config.json';
        if (!is_file($configFile)) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode([
                'error' => 'Set GRAFTCODE_GG_ARGS_JSON or copy config.example.json to config.json',
            ]);
            exit;
        }
        $argsJson = (string) file_get_contents($configFile);
    }

    McpRequestHost::init($argsJson);
    $initialized = true;
}

$body = file_get_contents('php://input');
if ($body === false) {
    $body = '';
}

$sessionHeader = $_SERVER['HTTP_MCP_SESSION_ID'] ?? '';
$sessionId = $sessionHeader !== '' ? $sessionHeader : null;

try {
    $result = McpRequestHost::handle($body, $sessionId);
} catch (Throwable $error) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => $error->getMessage()]);
    exit;
}

http_response_code($result->httpStatus);
header('Content-Type: application/json; charset=utf-8');
if ($result->mcpProtocolVersion !== null && $result->mcpProtocolVersion !== '') {
    header('MCP-Protocol-Version: ' . $result->mcpProtocolVersion);
}
if ($result->mcpSessionId !== null && $result->mcpSessionId !== '') {
    header('Mcp-Session-Id: ' . $result->mcpSessionId);
}
echo $result->body;