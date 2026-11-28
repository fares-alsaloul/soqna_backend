<?php

namespace Tests\Feature\Api;

use App\Support\Api\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * P06 acceptance tests: unified envelope, error codes, locale, and request ID.
 */
class ApiEnvelopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Test-only routes, registered with the same "api" middleware group as real endpoints.
        Route::middleware('api')->prefix('api/v1/_test')->group(function () {
            Route::post('validate', function (Request $request) {
                $request->validate(['phone' => ['required', 'string']]);

                return ['ok' => true];
            });
            Route::get('protected', fn () => ['ok' => true])->middleware('auth:sanctum');
            Route::get('business-error', fn () => throw new ApiException(
                'CONFLICT_STATE', 409, 'errors.conflict_state',
            ));
            Route::get('crash', fn () => throw new RuntimeException('secret internal detail'));
        });
    }

    public function test_health_returns_200_in_the_envelope(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.database', 'ok')
            ->assertJsonStructure(['success', 'message', 'data' => ['status', 'app', 'database', 'time']]);
    }

    public function test_every_api_response_has_a_request_id(): void
    {
        $response = $this->getJson('/api/v1/health');

        $this->assertTrue(str()->isUuid((string) $response->headers->get('X-Request-Id')));
    }

    public function test_a_valid_client_request_id_is_reused_and_an_invalid_one_is_replaced(): void
    {
        $uuid = (string) str()->uuid();

        $this->getJson('/api/v1/health', ['X-Request-Id' => $uuid])
            ->assertHeader('X-Request-Id', $uuid);

        $replaced = $this->getJson('/api/v1/health', ['X-Request-Id' => "bad\nvalue"]);
        $this->assertNotSame("bad\nvalue", $replaced->headers->get('X-Request-Id'));
        $this->assertTrue(str()->isUuid((string) $replaced->headers->get('X-Request-Id')));
    }

    public function test_unknown_route_returns_404_in_the_envelope(): void
    {
        $this->getJson('/api/v1/does-not-exist', ['Accept-Language' => 'ar'])
            ->assertNotFound()
            ->assertExactJson([
                'success' => false,
                'message' => 'العنصر المطلوب غير موجود.',
                'errors' => [],
                'code' => 'NOT_FOUND',
            ]);
    }

    public function test_validation_error_returns_422_with_field_errors(): void
    {
        $this->postJson('/api/v1/_test/validate', [])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['errors' => ['phone']]);
    }

    public function test_unauthenticated_returns_401_in_the_envelope(): void
    {
        $this->getJson('/api/v1/_test/protected')
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_business_exception_keeps_its_code_and_status(): void
    {
        $this->getJson('/api/v1/_test/business-error')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CONFLICT_STATE');
    }

    public function test_unexpected_error_returns_500_without_internal_details(): void
    {
        $response = $this->getJson('/api/v1/_test/crash');

        $response->assertStatus(500)
            ->assertJsonPath('code', 'SERVER_ERROR')
            ->assertJsonMissingPath('exception')
            ->assertJsonMissingPath('trace');
        $this->assertStringNotContainsString('secret internal detail', (string) $response->getContent());
    }

    public function test_messages_follow_accept_language_and_default_to_arabic(): void
    {
        // An empty header behaves like a missing one. (Laravel's test client sends an English
        // Accept-Language by default, so the header is set explicitly here.)
        $this->getJson('/api/v1/does-not-exist', ['Accept-Language' => ''])
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('message', 'العنصر المطلوب غير موجود.');

        $this->getJson('/api/v1/does-not-exist', ['Accept-Language' => 'en'])
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('message', 'The requested resource was not found.');

        // Unsupported language (fr is planned later, D-88) falls back to Arabic.
        $this->getJson('/api/v1/does-not-exist', ['Accept-Language' => 'fr'])
            ->assertHeader('Content-Language', 'ar');
    }

    public function test_validation_messages_are_translated(): void
    {
        $this->postJson('/api/v1/_test/validate', [], ['Accept-Language' => 'ar'])
            ->assertJsonPath('message', 'البيانات المرسلة غير صحيحة.')
            ->assertJsonPath('errors.phone.0', 'رقم الهاتف مطلوب.');

        $this->postJson('/api/v1/_test/validate', [], ['Accept-Language' => 'en'])
            ->assertJsonPath('message', 'The submitted data is invalid.')
            ->assertJsonPath('errors.phone.0', 'The phone field is required.');
    }
}
