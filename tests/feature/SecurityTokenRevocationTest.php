<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Tests\TestCase;
use Siro\Core\Database;

/**
 * Regression tests for the 2026-12-24 security audit finding F2:
 * logout / password change must revoke refresh tokens, and refresh
 * rotation must reject a stale token version or a stored user_id
 * that does not match the token subject.
 */
final class SecurityTokenRevocationTest extends TestCase
{
    /**
     * @return array{headers: array<string, string>, id: int, email: string, token: string, refresh: string}
     */
    private function registerAndLogin(string $prefix, string $password = 'secret123'): array
    {
        $email = $prefix . uniqid() . '@test.com';
        $register = $this->post('/api/auth/register', [
            'name' => 'Security Test User',
            'email' => $email,
            'password' => $password,
        ]);
        $this->assertContains($register->status(), [200, 201], 'Register failed.');

        $login = $this->post('/api/auth/login', [
            'email' => $email,
            'password' => $password,
        ]);
        $this->assertSame(200, $login->status(), 'Login failed.');
        $data = $login->json()['data'] ?? null;
        $this->assertIsArray($data);
        $token = $data['token'] ?? null;
        $refresh = $data['refresh_token'] ?? null;
        $user = $data['user'] ?? null;
        $this->assertIsString($token);
        $this->assertIsString($refresh);
        $this->assertIsArray($user);
        $id = $user['id'] ?? null;
        $this->assertIsInt($id);

        return [
            'headers' => [
                'authorization' => 'Bearer ' . $token,
                'content-type' => 'application/json',
            ],
            'id' => $id,
            'email' => $email,
            'token' => $token,
            'refresh' => $refresh,
        ];
    }

    public function testLogoutRevokesRefreshToken(): void
    {
        $auth = $this->registerAndLogin('logout-');

        $this->post('/api/auth/logout', [], $auth['headers'])->assertOk();

        // The pre-logout refresh token must no longer mint a new pair.
        $this->post('/api/auth/refresh', ['refresh_token' => $auth['refresh']])
            ->assertUnauthorized();
        // And the pre-logout access token stays dead too.
        $this->get('/api/auth/me', $auth['headers'])->assertUnauthorized();
    }

    public function testLegitimateRefreshRotationStillWorks(): void
    {
        $auth = $this->registerAndLogin('rotate-');

        $refreshed = $this->post('/api/auth/refresh', ['refresh_token' => $auth['refresh']]);
        $refreshed->assertOk();
        $data = $refreshed->json()['data'] ?? null;
        $this->assertIsArray($data);
        $newToken = $data['token'] ?? null;
        $this->assertIsString($newToken);
        $this->get('/api/auth/me', [
            'authorization' => 'Bearer ' . $newToken,
            'content-type' => 'application/json',
        ])->assertOk();
    }

    public function testRefreshRejectsStaleTokenVersion(): void
    {
        $auth = $this->registerAndLogin('stale-ver-');

        // Simulate a version bump that did not touch the refresh row
        // (e.g. logout/password change on another session): the stored
        // refresh token is still "active" but its ver claim is stale.
        Database::execute(
            'UPDATE users SET token_version = token_version + 1 WHERE id = ?',
            [$auth['id']]
        );

        $this->post('/api/auth/refresh', ['refresh_token' => $auth['refresh']])
            ->assertUnauthorized();
    }

    public function testRefreshRejectsStoredUserIdMismatch(): void
    {
        $auth = $this->registerAndLogin('mismatch-');
        $other = $this->registerAndLogin('mismatch-other-');

        // Tamper with the stored row so it belongs to a different user
        // than the refresh token's subject.
        Database::execute(
            'UPDATE refresh_tokens SET user_id = ? WHERE user_id = ? AND revoked = 0',
            [$other['id'], $auth['id']]
        );

        $this->post('/api/auth/refresh', ['refresh_token' => $auth['refresh']])
            ->assertUnauthorized();
    }

    public function testChangePasswordRevokesAccessAndRefreshTokens(): void
    {
        $auth = $this->registerAndLogin('change-pw-');

        $this->put('/api/profile/password', [
            'current_password' => 'secret123',
            'new_password' => 'newsecret456',
        ], $auth['headers'])->assertOk();

        $this->get('/api/auth/me', $auth['headers'])->assertUnauthorized();
        $this->post('/api/auth/refresh', ['refresh_token' => $auth['refresh']])
            ->assertUnauthorized();

        // The new password logs in and its fresh pair works.
        $login = $this->post('/api/auth/login', [
            'email' => $auth['email'],
            'password' => 'newsecret456',
        ]);
        $login->assertOk();
        $data = $login->json()['data'] ?? null;
        $this->assertIsArray($data);
        $refresh = $data['refresh_token'] ?? null;
        $this->assertIsString($refresh);
        $this->post('/api/auth/refresh', ['refresh_token' => $refresh])->assertOk();
    }

    public function testUpdateUserPasswordRevokesAccessAndRefreshTokens(): void
    {
        $auth = $this->registerAndLogin('update-pw-');

        $this->put('/api/users/' . $auth['id'], [
            'password' => 'newsecret456',
            'current_password' => 'secret123',
        ], $auth['headers'])->assertOk();

        $this->get('/api/auth/me', $auth['headers'])->assertUnauthorized();
        $this->post('/api/auth/refresh', ['refresh_token' => $auth['refresh']])
            ->assertUnauthorized();

        $this->post('/api/auth/login', [
            'email' => $auth['email'],
            'password' => 'newsecret456',
        ])->assertOk();
    }
}
