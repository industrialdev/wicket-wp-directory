<?php

declare(strict_types=1);

namespace Wicket\Directory\Api;

/**
 * A transport failure reaching the MDP: refused or dropped connection, or an
 * HTTP timeout (Guzzle raises ConnectException for all three; HTTP error
 * statuses are BadResponseException and are not transport failures).
 *
 * Thrown by ClientLimits so the repository's circuit breaker can tell "the
 * API is down" from "the API answered with an error".
 */
final class ApiUnavailableException extends \RuntimeException
{
}
