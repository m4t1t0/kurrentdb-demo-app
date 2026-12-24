<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The HTTP API against the real KurrentDB in the harness: the full
 * lifecycle over HTTP, plus every error mapping.
 */
final class OrderApiTest extends WebTestCase
{
    /**
     * Decodes the current response as a JSON object body.
     *
     * @return array<string, mixed>
     */
    private static function decoded(KernelBrowser $client): array
    {
        $content = $client->getResponse()->getContent();
        \is_string($content) || self::fail('the response has no content');
        /** @var array<string, mixed>|false $decoded */
        $decoded = \json_decode($content, true);
        \is_array($decoded) || self::fail('the response is not a JSON object: ' . $content);

        return $decoded;
    }

    private static function orderIdFrom(KernelBrowser $client): string
    {
        $orderId = self::decoded($client)['orderId'] ?? '';
        \is_string($orderId) && $orderId !== '' || self::fail('the response must carry a non-empty order id');

        return $orderId;
    }

    #[Test]
    public function the_full_lifecycle_round_trips_over_http(): void
    {
        $client = static::createClient();

        $client->request('POST', '/orders', [], [], ['CONTENT_TYPE' => 'application/json'], (string) \json_encode(['total' => 129.0]));
        self::assertResponseStatusCodeSame(201);
        $orderId = self::orderIdFrom($client);

        $client->request('POST', "/orders/{$orderId}/pay", [], [], ['CONTENT_TYPE' => 'application/json'], (string) \json_encode(['method' => 'card']));
        self::assertResponseStatusCodeSame(204);

        $client->request('POST', "/orders/{$orderId}/ship", [], [], ['CONTENT_TYPE' => 'application/json'], (string) \json_encode(['carrier' => 'post']));
        self::assertResponseStatusCodeSame(204);

        $client->request('POST', "/orders/{$orderId}/deliver");
        self::assertResponseStatusCodeSame(204);

        $client->request('GET', "/orders/{$orderId}");
        self::assertResponseStatusCodeSame(200);
        $body = self::decoded($client);
        self::assertSame('delivered', $body['status'] ?? null);
        $total = $body['total'] ?? null;
        \is_float($total) || \is_int($total) || self::fail('total must be numeric');
        self::assertSame(129.0, (float) $total, 'JSON renders 129.0 as 129 (int) — compare as float');
        self::assertSame($orderId, $body['orderId'] ?? null);
    }

    #[Test]
    public function an_unknown_order_is_a_404(): void
    {
        $client = static::createClient();

        $client->request('GET', '/orders/' . \Kurrent\EventData::newId());

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function an_invalid_transition_is_a_422(): void
    {
        $client = static::createClient();

        $client->request('POST', '/orders', [], [], ['CONTENT_TYPE' => 'application/json'], (string) \json_encode(['total' => 10.0]));
        self::assertResponseStatusCodeSame(201);
        $orderId = self::orderIdFrom($client);
        $client->request('POST', "/orders/{$orderId}/ship", [], [], ['CONTENT_TYPE' => 'application/json'], (string) \json_encode(['carrier' => 'post']));

        self::assertResponseStatusCodeSame(422);
    }

    #[Test]
    public function an_invalid_request_body_is_a_422(): void
    {
        $client = static::createClient();

        $client->request('POST', '/orders', [], [], ['CONTENT_TYPE' => 'application/json'], (string) \json_encode(['total' => -5.0]));

        self::assertResponseStatusCodeSame(422);
    }

    #[Test]
    public function a_malformed_body_is_a_400(): void
    {
        $client = static::createClient();

        // invalid JSON SYNTAX is a malformed request (400); invalid values
        // are a semantic failure (422, see an_invalid_request_body_is_a_422)
        $client->request('POST', '/orders', [], [], ['CONTENT_TYPE' => 'application/json'], 'not json');

        self::assertResponseStatusCodeSame(400);
    }

    #[Test]
    public function the_order_list_comes_from_the_read_model(): void
    {
        $client = static::createClient();

        $client->request('GET', '/orders');

        self::assertResponseStatusCodeSame(200);
        self::assertJson((string) $client->getResponse()->getContent());
    }
}
