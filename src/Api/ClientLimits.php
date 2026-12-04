<?php

declare(strict_types=1);

namespace Wicket\Directory\Api;

use Throwable;

/**
 * Wraps the API client and bounds every request's time.
 *
 * The MDP SDK builds its Guzzle client without a timeout, so one dead
 * connect used to block a directory render for minutes. This wrapper adds
 * per-call `timeout` / `connect_timeout` options (they flow straight into
 * Guzzle's send()) and turns transport failures into
 * ApiUnavailableException for the repository's circuit breaker.
 *
 * Methods other than post()/get() (e.g. authorize()) are forwarded as-is.
 */
final class ClientLimits
{
    /**
     * Seconds a connect may take before the request is abandoned.
     */
    public const CONNECT_TIMEOUT = 2;

    /**
     * Seconds a whole request may take before the request is abandoned.
     *
     * The SDK's own intended value (Client.php). A working-but-slow query must
     * stay under it; cURL reports it as the same ConnectException as a connect
     * failure, so the repository cannot trip the breaker on it (see
     * ClientLimits::connect_failed()).
     */
    public const TIMEOUT = 10;

    /**
     * @param object $client The API client (Wicket\Client).
     */
    public function __construct(private readonly object $client)
    {
    }

    /**
     * Wrap the API client, passing anything unusable through so the caller's
     * own "is this a client?" check still sees it.
     *
     * @param mixed $client Return value of the client factory.
     *
     * @return mixed
     */
    public static function wrap(mixed $client): mixed
    {
        return is_object($client) ? new self($client) : $client;
    }

    /**
     * @param string              $path    API path, with any query string.
     * @param array<string,mixed> $options Request options ('json', ...).
     *
     * @throws ApiUnavailableException On a transport failure.
     *
     * @return mixed
     */
    public function post(string $path, array $options = []): mixed
    {
        return $this->send('post', [$path, $options]);
    }

    /**
     * @param string              $path    API path, with any query string.
     * @param array<string,mixed> $options Request options.
     *
     * @throws ApiUnavailableException On a transport failure.
     *
     * @return mixed
     */
    public function get(string $path, array $options = []): mixed
    {
        return $this->send('get', [$path, $options]);
    }

    /**
     * @param string $method Method name on the wrapped client.
     * @param list<mixed> $args Arguments.
     *
     * @throws ApiUnavailableException On a transport failure.
     *
     * @return mixed
     */
    public function __call(string $method, array $args): mixed
    {
        return $this->send($method, $args);
    }

    /**
     * Merge the timeouts into an options argument, send, and translate
     * transport failures.
     *
     * @param string      $method Method name on the wrapped client.
     * @param list<mixed> $args   Arguments; index 1 (when present) is the options array.
     *
     * @throws ApiUnavailableException On a transport failure.
     *
     * @return mixed
     */
    private function send(string $method, array $args): mixed
    {
        if (array_key_exists(1, $args) && is_array($args[1])) {
            $connect = apply_filters('wicket_directory/http_connect_timeout', self::CONNECT_TIMEOUT);
            $timeout = apply_filters('wicket_directory/http_timeout', self::TIMEOUT);

            if (is_numeric($connect) && (float) $connect > 0) {
                $args[1]['connect_timeout'] = $connect;
            }

            if (is_numeric($timeout) && (float) $timeout > 0) {
                $args[1]['timeout'] = $timeout;
            }
        }

        try {
            return $this->client->{$method}(...$args);
        } catch (Throwable $e) {
            if (class_exists(\GuzzleHttp\Exception\ConnectException::class)
                && $e instanceof \GuzzleHttp\Exception\ConnectException
                && self::connect_failed($e)
            ) {
                throw new ApiUnavailableException('The Wicket API is unreachable: ' . $e->getMessage(), 0, $e);
            }

            throw $e;
        }
    }

    /**
     * Whether the request failed before it reached the server.
     *
     * Guzzle's cURL handler reports every timeout (connect or mid-transfer)
     * as the same ConnectException (cURL errno 28). A mid-transfer timeout
     * means the server accepted the connect, so the API is up and the
     * breaker must not trip over a slow query.
     *
     * @param \GuzzleHttp\Exception\ConnectException $e
     *
     * @return bool
     */
    private static function connect_failed(\GuzzleHttp\Exception\ConnectException $e): bool
    {
        $ctx = $e->getHandlerContext();

        if ($ctx === []) {
            return true;
        }

        if (($ctx['errno'] ?? null) !== 28) {
            return true;
        }

        $connect = $ctx['connect_time'] ?? null;
        $total = $ctx['total_time'] ?? null;

        return !is_numeric($connect)
            || !is_numeric($total)
            || (float) $connect <= 0.0
            || (float) $connect >= (float) $total;
    }
}
