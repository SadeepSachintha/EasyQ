<?php

namespace Tests\Feature;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\QueueItem;
use App\Models\User;
use App\Tenancy\SQLiteProductionDatabaseManager;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    public function test_registration_is_blocked_when_tenant_already_has_an_admin_user(): void
    {
        User::factory()->create();

        $this->get('/register')->assertForbidden();

        $this->post('/register', [
            'name' => 'Unauthorized Admin',
            'email' => 'attacker@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertForbidden();
    }

    public function test_public_queue_status_strips_phone_numbers_and_masks_customer_names(): void
    {
        QueueItem::create([
            'customer_name' => 'John Doe',
            'customer_phone' => '+15551234567',
            'ticket_number' => 'Q-001',
            'service_name' => 'Haircut & Styling',
            'status' => 'waiting',
            'estimated_wait_minutes' => 10,
        ]);

        $response = $this->getJson('/queue/status')->assertOk();

        $response->assertJsonMissing(['customer_phone' => '+15551234567']);
        $this->assertSame('John D.', $response->json('waiting.0.customer_name'));
        $this->assertArrayNotHasKey('customer_phone', $response->json('waiting.0'));
    }

    public function test_admin_queue_endpoints_require_authentication_and_expose_pii_only_to_staff(): void
    {
        QueueItem::create([
            'customer_name' => 'Jane Smith',
            'customer_phone' => '+15559876543',
            'ticket_number' => 'Q-002',
            'service_name' => 'Facial & Skincare',
            'status' => 'waiting',
            'estimated_wait_minutes' => 10,
        ]);

        $this->get('/admin/queue/status')->assertRedirect('/login');
        $this->post('/admin/queue/call')->assertRedirect('/login');

        $user = User::factory()->create();

        $adminResponse = $this->actingAs($user)
            ->getJson('/admin/queue/status')
            ->assertOk();

        $this->assertSame('+15559876543', $adminResponse->json('waiting.0.customer_phone'));
        $this->assertSame('Jane Smith', $adminResponse->json('waiting.0.customer_name'));
    }

    public function test_sqlite_database_manager_rejects_path_traversal_names(): void
    {
        $manager = new SQLiteProductionDatabaseManager;
        $method = new \ReflectionMethod($manager, 'getPath');
        $method->setAccessible(true);

        $this->expectException(\InvalidArgumentException::class);

        $method->invoke($manager, '../evil');
    }

    public function test_security_headers_are_attached_to_responses(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    }

    public function test_login_throttle_key_is_scoped_to_current_tenant(): void
    {
        $request = LoginRequest::create('/login', 'POST', [
            'email' => 'Admin@Example.com',
        ], [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $this->assertSame('test|admin@example.com|127.0.0.1', $request->throttleKey());
    }
}
