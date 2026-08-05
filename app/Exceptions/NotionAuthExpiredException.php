<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by NotionMcpClient when the upstream MCP server returns HTTP 401,
 * signalling that the access token is no longer valid. NotionTool catches it,
 * triggers a refresh via IntegrationService::refreshToken(), and retries once.
 */
final class NotionAuthExpiredException extends RuntimeException {}
