<?php

declare(strict_types=1);

use Graftcode\McpRequestPoc\Plugin\McpRestEndpoint;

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

$body = file_get_contents('php://input');
if ($body === false) {
    $body = '';
}

$sessionHeader = $_SERVER['HTTP_MCP_SESSION_ID'] ?? '';
$sessionId = $sessionHeader !== '' ? $sessionHeader : null;

try {
    $result = McpRestEndpoint::handlePost($body, $sessionId);
    McpRestEndpoint::sendHttpResponse($result);
} catch (Throwable $error) {
    McpRestEndpoint::sendError($error);
}