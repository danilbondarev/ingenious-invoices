<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Presentation\Http;

use Illuminate\Testing\TestResponse;
use Modules\Invoices\Domain\ValueObjects\ProductLine;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Every api/* error is JSON, whatever the client's Accept header, and every 422 uses one
 * envelope: {"message": string, "errors"?: {field: [string]}} (DESIGN.md §6).
 * The first three tests use plain get()/post(), which send no JSON headers.
 */
final class ApiErrorResponsesTest extends TestCase
{
    public function testMalformedIdIsAJsonNotFound(): void
    {
        self::assertJsonError($this->get('/api/invoices/not-a-uuid'), Response::HTTP_NOT_FOUND);
    }

    public function testWrongMethodIsAJsonMethodNotAllowed(): void
    {
        self::assertJsonError($this->get('/api/invoices'), Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testValidationErrorIsAJsonUnprocessableEntity(): void
    {
        $response = $this->post('/api/invoices', []);

        self::assertJsonError($response, Response::HTTP_UNPROCESSABLE_ENTITY);
        $response->assertJsonValidationErrors(['customer']);
    }

    public function testEveryUnprocessableResponseUsesTheSameEnvelope(): void
    {
        $customer = ['name' => 'Jane Doe', 'email' => 'jane@example.com'];
        $largest = ['name' => 'Widget', 'quantity' => ProductLine::MAX_VALUE, 'unit_price' => ProductLine::MAX_VALUE];
        $emptyDraft = $this->postJson('/api/invoices', ['customer' => $customer, 'product_lines' => []])->json('data.id');
        self::assertIsString($emptyDraft);

        $responses = [
            'request validation' => $this->postJson('/api/invoices', []),
            'total overflow' => $this->postJson('/api/invoices', [
                'customer' => $customer,
                'product_lines' => [$largest, $largest, $largest],
            ]),
            'not sendable' => $this->postJson("/api/invoices/{$emptyDraft}/send"),
        ];

        foreach ($responses as $source => $response) {
            $response->assertUnprocessable();
            $body = $response->json();
            self::assertIsArray($body, $source);
            self::assertIsString($body['message'] ?? null, $source);
            self::assertSame([], array_diff(array_keys($body), ['message', 'errors']), $source);
        }
        $responses['request validation']->assertJsonStructure(['message', 'errors']);
    }

    /** @param  TestResponse<Response>  $response */
    private static function assertJsonError(TestResponse $response, int $status): void
    {
        $response->assertStatus($status)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }
}
