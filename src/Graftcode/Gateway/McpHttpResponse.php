<?php

declare(strict_types=1);

namespace Graftcode\Gateway;

final class McpHttpResponse
{
    public const HTTP_OK = 200;
    public const HTTP_ACCEPTED = 202;
    public const HTTP_FORBIDDEN = 403;

    /** @var int */
    public $httpStatus;

    /** @var string */
    public $body;

    /** @var string|null */
    public $mcpSessionId;

    /** @var string|null */
    public $mcpProtocolVersion;

    public function __construct(
        int $httpStatus,
        string $body,
        ?string $mcpSessionId = null,
        ?string $mcpProtocolVersion = null
    ) {
        $this->httpStatus = $httpStatus;
        $this->body = $body;
        $this->mcpSessionId = $mcpSessionId;
        $this->mcpProtocolVersion = $mcpProtocolVersion;
    }
}