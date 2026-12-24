<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Tests\TestCase;
use Siro\Core\Database;

/**
 * Regression tests for the 2026-12-24 security audit finding F3:
 * order totals and item snapshots must come from the product price in
 * the database, never from a client-supplied price. A client price is
 * accepted for backward compatibility but ignored, and may be omitted.
 */
final class SecurityOrderPricingTest extends TestCase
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

    private function createProduct(float $price, int $userId): int
    {
        $name = 'Security Product ' . uniqid();
        Database::execute(
            'INSERT INTO products (name, description, price, stock, category, status, user_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$name, 'regression', $price, 10, 'test', 'active', $userId]
        );
        $row = Database::first('SELECT id FROM products WHERE name = ?', [$name]);
        $this->assertIsArray($row);
        $id = $row['id'] ?? null;
        $this->assertIsNumeric($id);
        return (int) $id;
    }

    public function testOrderIgnoresClientSuppliedPrice(): void
    {
        $auth = $this->registerAndLogin('order-tamper-');
        $productId = $this->createProduct(1500.0, $auth['id']);

        $response = $this->post('/api/orders', [
            'customer_name' => 'Tamper Tester',
            'customer_email' => 'tamper@test.com',
            'items' => [
                ['product_id' => $productId, 'price' => 0.01, 'quantity' => 2],
            ],
        ], $auth['headers']);
        $response->assertCreated();

        $data = $response->json()['data'] ?? null;
        $this->assertIsArray($data);
        $total = $data['total'] ?? null;
        $this->assertIsNumeric($total);
        $this->assertSame(3000.0, (float) $total, 'Total must use the DB price, not the client price.');

        $items = $data['items'] ?? null;
        if (is_string($items)) {
            $decoded = json_decode($items, true);
            $items = is_array($decoded) ? $decoded : null;
        }
        $this->assertIsArray($items);
        $first = $items[0] ?? null;
        $this->assertIsArray($first);
        $snapshotPrice = $first['price'] ?? null;
        $this->assertIsNumeric($snapshotPrice);
        $this->assertSame(1500.0, (float) $snapshotPrice, 'Item snapshot must store the DB price.');
    }

    public function testOrderWithoutClientPriceUsesDbPrice(): void
    {
        $auth = $this->registerAndLogin('order-noprice-');
        $productId = $this->createProduct(1500.0, $auth['id']);

        $response = $this->post('/api/orders', [
            'customer_name' => 'No Price Tester',
            'customer_email' => 'noprice@test.com',
            'items' => [
                ['product_id' => $productId, 'quantity' => 1],
            ],
        ], $auth['headers']);
        $response->assertCreated();

        $data = $response->json()['data'] ?? null;
        $this->assertIsArray($data);
        $total = $data['total'] ?? null;
        $this->assertIsNumeric($total);
        $this->assertSame(1500.0, (float) $total);
    }

    public function testOrderWithCorrectClientPriceStillWorks(): void
    {
        $auth = $this->registerAndLogin('order-ok-');
        $productId = $this->createProduct(25.5, $auth['id']);

        $response = $this->post('/api/orders', [
            'customer_name' => 'Legit Tester',
            'customer_email' => 'legit@test.com',
            'items' => [
                ['product_id' => $productId, 'price' => 25.5, 'quantity' => 2],
            ],
        ], $auth['headers']);
        $response->assertCreated();

        $data = $response->json()['data'] ?? null;
        $this->assertIsArray($data);
        $total = $data['total'] ?? null;
        $this->assertIsNumeric($total);
        $this->assertSame(51.0, (float) $total);
    }
}
