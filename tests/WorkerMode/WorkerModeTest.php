<?php

declare(strict_types=1);

namespace App\Tests\WorkerMode;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The ADR-0003 risk test: a Revolt-based blocking client living across
 * many requests inside a long-lived FrankenPHP worker.
 *
 * The requests go through the REAL worker over HTTP (localhost:80 inside
 * the container) — Symfony's test client would bypass FrankenPHP
 * entirely, and that would test nothing. Each POST/GET pair exercises
 * the worker's shared client (created on first use, reused across that
 * worker thread's requests): append + replay read against KurrentDB,
 * back to back, twenty times.
 *
 * Failure mode watched for: cross-request state leaks (a request's
 * Revolt fibers/timers lingering into the next one) would show up as
 * wrong statuses, wrong totals, or transport errors.
 */
final class WorkerModeTest extends TestCase
{
    private const string WORKER = 'http://localhost:80';

    #[Test]
    public function one_worker_serves_many_requests_with_the_shared_client(): void
    {
        $seenIds = [];
        for ($i = 0; $i < 20; ++$i) {
            $total = 10.0 + $i;

            [$status, $body] = self::http('POST', '/orders', ['total' => $total]);
            self::assertSame(201, $status, "place #{$i} failed: " . \var_export($body, true));
            $orderId = $body['orderId'] ?? null;
            \is_string($orderId) && $orderId !== '' || self::fail("place #{$i} returned no order id");
            self::assertNotContains($orderId, $seenIds, 'an order id repeated — state leaked across requests');
            $seenIds[] = $orderId;

            [$readStatus, $readBody] = self::http('GET', "/orders/{$orderId}");
            self::assertSame(200, $readStatus, "fetch #{$i} failed: " . \var_export($readBody, true));
            self::assertSame('placed', $readBody['status'] ?? null, "order #{$i} came back with another order's state");
            $readTotal = $readBody['total'] ?? null;
            \is_float($readTotal) || \is_int($readTotal) || self::fail("order #{$i} returned a non-numeric total");
            self::assertSame($total, (float) $readTotal, "order #{$i} came back with another order's total");
        }

        self::assertCount(20, \array_unique($seenIds));
    }

    #[Test]
    public function the_worker_survives_a_mixed_burst(): void
    {
        // a read of the list endpoint plus writes and replay reads
        // interleaved — the closest an in-process test gets to the
        // request mix a worker sees in production
        [$listStatus] = self::http('GET', '/orders');
        self::assertSame(200, $listStatus);

        [$status, $body] = self::http('POST', '/orders', ['total' => 777.0]);
        self::assertSame(201, $status);
        $orderId = $body['orderId'] ?? '';
        \is_string($orderId) && $orderId !== '' || self::fail('no order id');

        [$status, $payBody] = self::http('POST', "/orders/{$orderId}/pay", ['method' => 'card']);
        self::assertSame(204, $status, 'pay failed: ' . \var_export($payBody, true));

        [$status, $readBody] = self::http('GET', "/orders/{$orderId}");
        self::assertSame(200, $status);
        self::assertSame('paid', $readBody['status'] ?? null);
    }

    /**
     * One HTTP request against the worker; returns [statusCode, decoded
     * body]. Uses PHP streams — curl is not part of the runtime image.
     *
     * One retry on 503: KurrentDB closes idle pooled connections with a
     * GOAWAY (~70s idle in the harness) and the client's next exchange on
     * the dead socket fails — a caller-side retry is the contract's
     * sanctioned remedy (upstream kurrentdb-php ADR-0005). Reported
     * upstream: draft in docs/upstream/goaway-idle-connections.md.
     *
     * @param array<string, float|int|string> $json
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function http(string $method, string $path, ?array $json = null): array
    {
        [$status, $body] = self::httpOnce($method, $path, $json);
        if ($status === 503) {
            // the idle-connection GOAWAY race: the second exchange lands on
            // a fresh pooled connection
            [$status, $body] = self::httpOnce($method, $path, $json);
        }

        return [$status, $body];
    }

    /**
     * @param array<string, float|int|string> $json
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function httpOnce(string $method, string $path, ?array $json = null): array
    {
        $context = \stream_context_create(['http' => [
            'method' => $method,
            'header' => "Content-Type: application/json\r\n",
            'content' => $json === null ? '' : \json_encode($json, JSON_THROW_ON_ERROR),
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $raw = @\file_get_contents(self::WORKER . $path, false, $context);

        $status = 0;
        foreach (\http_get_last_response_headers() ?? [] as $header) {
            if (\preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        if ($raw === false) {
            return [$status, []];
        }
        /** @var array<string, mixed>|false $decoded */
        $decoded = \json_decode($raw, true);

        return [$status, \is_array($decoded) ? $decoded : []];
    }
}
