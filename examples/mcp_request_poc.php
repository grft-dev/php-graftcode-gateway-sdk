<?php

declare(strict_types=1);

/**
 * POC: MCP passthrough without gg listeners (one process, one request at a time).
 *
 * Usage (after copying a fresh graftcode_gateway_api.* into native/.../lib):
 *   php examples/mcp_request_poc.php path\to\Module.dll
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

use Graftcode\Gateway\McpRequestHost;

if ($argc < 2) {
    fwrite(STDERR, "Usage: php {$argv[0]} <Fully\\\\Qualified\\\\PhpToolsClass>\n");
    fwrite(STDERR, "Example: php {$argv[0]} Graftcode\\\\McpRequestPoc\\\\WooCommerce\\\\StoreMcpTools\n");
    exit(1);
}

$toolsClass = $argv[1];

$args = json_encode([
    '--runtime',
    'php',
    '--types',
    $toolsClass,
    '--GSMU',
    '0',
    '--GV',
    '0',
    '--verbosity',
    'warning',
], JSON_THROW_ON_ERROR);

McpRequestHost::init($args);

$initializeBody = json_encode([
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'initialize',
    'params' => [
        'protocolVersion' => '2024-11-05',
        'capabilities' => new stdClass(),
        'clientInfo' => ['name' => 'mcp_request_poc', 'version' => '1'],
    ],
], JSON_THROW_ON_ERROR);

$init = McpRequestHost::handle($initializeBody);
fwrite(STDOUT, "initialize HTTP {$init->httpStatus}\n");
if ($init->mcpSessionId === null) {
    fwrite(STDERR, "Missing Mcp-Session-Id in initialize response\n");
    exit(1);
}

$toolsListBody = json_encode([
    'jsonrpc' => '2.0',
    'id' => 2,
    'method' => 'tools/list',
    'params' => new stdClass(),
], JSON_THROW_ON_ERROR);

$list = McpRequestHost::handle($toolsListBody, $init->mcpSessionId);
fwrite(STDOUT, "tools/list HTTP {$list->httpStatus}\n{$list->body}\n");

McpRequestHost::shutdown();