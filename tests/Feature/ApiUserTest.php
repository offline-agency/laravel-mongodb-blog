<?php

namespace Tests\Feature;

use App\User;
use Tests\Concerns\SeedsBlog;
use Tests\TestCase;

/**
 * GET /api/user behind the auth:api token guard (review finding 6).
 */
class ApiUserTest extends TestCase
{
    use SeedsBlog;

    private const TOKEN = 'fixture-token-0123456789abcdef';

    private function userWithToken(): User
    {
        $user = $this->seedUser();
        $user->forceFill(['api_token' => hash('sha256', self::TOKEN)])->save();

        return $user;
    }

    public function test_a_guest_gets_a_json_401(): void
    {
        $this->getJson('/api/user')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_a_wrong_token_gets_a_json_401(): void
    {
        $this->userWithToken();

        $this->withToken('wrong-token')->getJson('/api/user')->assertUnauthorized();
        $this->getJson('/api/user?api_token='.hash('sha256', self::TOKEN))->assertUnauthorized();
    }

    public function test_the_token_guard_returns_only_the_public_fields(): void
    {
        $user = $this->userWithToken();

        $response = $this->withToken(self::TOKEN)->getJson('/api/user')->assertOk();

        $this->assertSame(['id', 'name', 'surname', 'email'], array_keys($response->json()));
        $response->assertExactJson([
            'id' => (string) $user->id,
            'name' => 'John',
            'surname' => 'Doe',
            'email' => 'test@test.com',
        ]);

        foreach (['password', 'remember_token', 'api_token', 'email_verified_at'] as $field) {
            $response->assertJsonMissingPath($field);
        }
    }

    public function test_the_token_can_also_be_sent_as_a_query_parameter(): void
    {
        $this->userWithToken();

        $this->getJson('/api/user?api_token='.self::TOKEN)->assertOk()->assertJsonPath('email', 'test@test.com');
    }
}
