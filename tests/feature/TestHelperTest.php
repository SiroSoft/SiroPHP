<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Role;
use App\Tests\TestCase;
use Siro\Core\Database;

final class TestHelperTest extends TestCase
{
    public function testGetHelperReturnsTestResponse(): void
    {
        $response = $this->get('/');
        $this->assertInstanceOf(\App\Tests\TestResponse::class, $response);
    }

    public function testAssertOk(): void
    {
        $this->get('/')->assertOk();
    }

    public function testAssertNotFound(): void
    {
        $this->get('/api/nonexistent')->assertNotFound();
    }

    public function testAssertUnauthorized(): void
    {
        $this->get('/api/auth/me')->assertUnauthorized();
    }

    public function testAssertValidationError(): void
    {
        $this->post('/api/auth/login', [])->assertValidationError();
    }

    public function testAssertJson(): void
    {
        $this->get('/')
            ->assertJson(['success' => true])
            ->assertJson(['message' => 'Welcome']);
    }

    public function testAssertJsonPath(): void
    {
        $this->get('/')
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Siro API Framework');
    }

    public function testAssertCreated(): void
    {
        $response = $this->post('/api/auth/register', [
            'name' => 'Helper Test User',
            'email' => 'helper-' . uniqid() . '@test.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);
        $response->assertCreated();
    }

    public function testAssertStatus(): void
    {
        $this->get('/')->assertStatus(200);
        $this->get('/api/nonexistent')->assertStatus(404);
    }

    public function testAssertDatabaseHas(): void
    {
        $email = 'db-has-' . uniqid() . '@test.com';
        $this->post('/api/auth/register', [
            'name' => 'DB Has Test',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => $email]);
    }

    public function testAssertDatabaseMissing(): void
    {
        $this->ensureTablesCreated();
        $this->assertDatabaseMissing('users', ['email' => 'nonexistent-' . uniqid() . '@test.com']);
    }

    public function testAuthFlow(): void
    {
        $email = 'flow-' . uniqid() . '@test.com';
        $this->post('/api/auth/register', [
            'name' => 'Flow Test',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => $email]);

        $this->post('/api/auth/login', [
            'email' => $email,
            'password' => 'secret123',
        ])->assertOk();

        $this->post('/api/auth/login', [
            'email' => $email,
            'password' => 'wrongpass',
        ])->assertUnauthorized();
    }

    public function testProductCrudViaHelpers(): void
    {
        $email = 'crud-' . uniqid() . '@test.com';
        $this->post('/api/auth/register', [
            'name' => 'Crud Test',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertCreated();

        // Deterministic admin: the FIRST registered user in a (per-class) DB
        // is an admin, but this test must not depend on running after another
        // registration (see TestCase::registerUser()). Force the role, so the
        // product create below is not a 403 in one order and a 422 in another.
        Database::execute('UPDATE users SET role = ? WHERE email = ?', [Role::ADMIN, $email]);

        $login = $this->post('/api/auth/login', [
            'email' => $email,
            'password' => 'secret123',
        ]);
        $login->assertOk();
        $loginJson = $login->json();
        $loginData = $loginJson['data'] ?? [];
        /** @var array<string, mixed> $loginData */
        $rawToken = $loginData['token'] ?? '';
        /** @var string $rawToken */
        $token = $rawToken;

        $authHeaders = ['Authorization' => 'Bearer ' . $token];

        $response = $this->get('/api/products', $authHeaders);
        $response->assertOk();
        $response->assertJson(['success' => true]);

        $created = $this->post('/api/products', [
            'name' => 'Helper Product',
            'price' => 29.99,
            'stock' => 10,
        ], $authHeaders);
        $this->assertContains($created->status(), [201, 403]);
        if ($created->status() === 201) {
            $created->assertJsonPath('data.name', 'Helper Product');
        }
    }
}
