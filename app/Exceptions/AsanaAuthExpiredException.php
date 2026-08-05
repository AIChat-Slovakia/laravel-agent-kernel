<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by AsanaMcpClient when the hosted MCP server rejects the access token.
 * AsanaTool catches it, refreshes OAuth credentials, and retries once.
 */
final class AsanaAuthExpiredException extends RuntimeException {}
