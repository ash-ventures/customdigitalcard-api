<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invitation;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Support\InvitationSupport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentAndAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config([
            'services.payments.provider' => 'billplz',
            'services.billplz.api_key' => 'test-key',
            'services.billplz.collection_id' => 'col123',
            'services.billplz.x_signature_key' => 'sig-secret',
            'services.billplz.base_url' => 'https://www.billplz-sandbox.com/api/v3',
            'services.billplz.frontend_url' => 'http://127.0.0.1:3000',
        ]);
    }

    private function configureChip(): void
    {
        config([
            'services.payments.provider' => 'chip',
            'services.chip.api_key' => 'chip-test-key',
            'services.chip.brand_id' => 'brand-test-id',
            'services.chip.base_url' => 'https://gate.chip-in.asia/api/v1',
            'services.chip.frontend_url' => 'http://127.0.0.1:3000',
            'services.chip.success_callback_url' => null,
        ]);
    }

    private function chipPurchase(string $id = 'purchase-1', int $amount = 1900, string $status = 'paid'): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'purchase' => [
                'total' => $amount,
                'currency' => 'MYR',
                'products' => [['name' => 'Majlis Digital - Pakej Asas', 'price' => $amount]],
            ],
        ];
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'template' => 'seri-kasih',
            'package' => 'starter',
            'content' => ['bride' => 'Alya', 'groom' => 'Hakim', 'date' => now()->addMonth()->toDateString(), 'time' => '11:00', 'rsvpEnabled' => false],
            'customer' => ['name' => 'Aminah Ali', 'phone' => '012-345 6789', 'email' => 'Aminah@Example.test', 'marketing_consent' => true],
        ], $overrides);
    }

    private bool $billPaid = false;

    private int $billAmount = 1900;

    private int $billCounter = 0;

    private bool $faked = false;

    private function fakeBill(bool $paid = false, int $amount = 1900): void
    {
        $this->billPaid = $paid;
        $this->billAmount = $amount;
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::response(['ok' => true], 200),
            'www.billplz-sandbox.com/api/v3/bills' => function () {
                $id = 'bill_'.(++$this->billCounter);

                return Http::response(['id' => $id, 'url' => "https://www.billplz-sandbox.com/bills/{$id}", 'paid' => false], 200);
            },
            'www.billplz-sandbox.com/api/v3/bills/*' => function ($request) {
                $id = basename($request->url());

                return Http::response(['id' => $id, 'paid' => $this->billPaid, 'amount' => $this->billAmount, 'paid_amount' => $this->billPaid ? $this->billAmount : 0], 200);
            },
        ]);
    }

    private function checkout(array $overrides = []): string
    {
        $this->fakeBill();

        return $this->postJson('/api/v1/checkout', $this->payload($overrides))
            ->assertCreated()
            ->assertJsonPath('data.payment_url', 'https://www.billplz-sandbox.com/bills/bill_'.$this->billCounter)
            ->json('data.order_reference');
    }

    public function test_guest_checkout_creates_customer_order_and_bill(): void
    {
        $reference = $this->checkout();

        Http::assertSent(function ($request) use ($reference) {
            return str_ends_with($request->url(), '/bills')
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-key:'))
                && $request['collection_id'] === 'col123'
                && (int) $request['amount'] === 1900
                && str_contains($request['redirect_url'], '/bayaran/status?ref='.$reference);
        });

        $this->assertDatabaseHas('customers', ['email' => 'aminah@example.test', 'marketing_consent' => true, 'source' => 'checkout']);
        $this->assertDatabaseHas('invitations', ['status' => 'pending_payment', 'user_id' => null]);
        $this->assertDatabaseHas('orders', ['reference' => $reference, 'status' => 'pending', 'amount_sen' => 1900, 'provider_reference' => 'bill_1']);
    }

    public function test_checkout_fails_cleanly_when_gateway_is_not_configured(): void
    {
        config(['services.billplz.api_key' => null]);

        $this->postJson('/api/v1/checkout', $this->payload())->assertStatus(503);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_chip_checkout_creates_purchase_using_api_credentials_and_redirects_to_checkout_url(): void
    {
        $this->configureChip();
        config(['services.chip.success_callback_url' => 'https://api.example.test/api/v1/payments/chip/callback']);
        Http::fake([
            'gate.chip-in.asia/api/v1/purchases/' => Http::response([
                'id' => 'purchase-1',
                'checkout_url' => 'https://gate.chip-in.asia/p/purchase-1/',
            ], 201),
        ]);

        $response = $this->postJson('/api/v1/checkout', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.payment_url', 'https://gate.chip-in.asia/p/purchase-1/')
            ->assertJsonPath('data.payment_provider', 'chip');
        $reference = $response->json('data.order_reference');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/purchases/')
            && $request->hasHeader('Authorization', 'Bearer chip-test-key')
            && $request['brand_id'] === 'brand-test-id'
            && $request['client']['email'] === 'aminah@example.test'
            && (int) $request['purchase']['products'][0]['price'] === 1900
            && $request['success_callback'] === 'https://api.example.test/api/v1/payments/chip/callback'
            && str_contains($request['success_redirect'], '/bayaran/status?ref='.$reference));

        $this->assertDatabaseHas('orders', [
            'reference' => $reference,
            'status' => 'pending',
            'provider' => 'chip',
            'provider_reference' => 'purchase-1',
        ]);
    }

    public function test_chip_checkout_uses_dedicated_frontend_url_for_both_redirects(): void
    {
        $this->configureChip();
        config(['services.chip.frontend_url' => 'https://cards.example.test']);
        Http::fake([
            'gate.chip-in.asia/api/v1/purchases/' => Http::response([
                'id' => 'purchase-1',
                'checkout_url' => 'https://gate.chip-in.asia/p/purchase-1/',
            ], 201),
        ]);

        $reference = $this->postJson('/api/v1/checkout', $this->payload())
            ->assertCreated()
            ->json('data.order_reference');

        Http::assertSent(fn ($request) => $request['success_redirect'] === "https://cards.example.test/bayaran/status?ref={$reference}"
            && $request['failure_redirect'] === "https://cards.example.test/bayaran/status?ref={$reference}");
    }

    public function test_chip_checkout_rejects_localhost_return_url_in_production(): void
    {
        $this->configureChip();
        config([
            'app.env' => 'production',
            'services.chip.frontend_url' => 'http://localhost:3000',
        ]);
        Http::fake();

        $this->postJson('/api/v1/checkout', $this->payload())
            ->assertStatus(503)
            ->assertJsonPath('message', 'Pembayaran belum dikonfigurasi.');

        Http::assertNothingSent();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_missing_order_status_returns_a_clean_not_found_response(): void
    {
        $this->getJson('/api/v1/orders/JK-DOESNOTEXIST')
            ->assertNotFound()
            ->assertJsonPath('message', 'Pesanan tidak ditemui. Sila semak pautan status bayaran anda.');
    }

    public function test_chip_purchase_is_verified_server_side_before_publishing(): void
    {
        $this->configureChip();
        Http::fake([
            'gate.chip-in.asia/api/v1/purchases/' => Http::response([
                'id' => 'purchase-1',
                'checkout_url' => 'https://gate.chip-in.asia/p/purchase-1/',
            ], 201),
            'gate.chip-in.asia/api/v1/purchases/purchase-1/' => Http::response($this->chipPurchase(), 200),
        ]);

        $reference = $this->postJson('/api/v1/checkout', $this->payload())
            ->assertCreated()
            ->json('data.order_reference');
        $slug = Invitation::firstOrFail()->slug;

        $this->getJson("/api/v1/orders/{$reference}")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.invitation.public_path', "/jemputan/{$slug}");

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/purchases/purchase-1/'));
    }

    public function test_chip_amount_mismatch_does_not_publish(): void
    {
        $this->configureChip();
        Http::fake([
            'gate.chip-in.asia/api/v1/purchases/' => Http::response([
                'id' => 'purchase-1',
                'checkout_url' => 'https://gate.chip-in.asia/p/purchase-1/',
            ], 201),
            'gate.chip-in.asia/api/v1/purchases/purchase-1/' => Http::response($this->chipPurchase(amount: 100), 200),
        ]);

        $reference = $this->postJson('/api/v1/checkout', $this->payload())
            ->assertCreated()
            ->json('data.order_reference');

        $this->getJson("/api/v1/orders/{$reference}")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.invitation.public_path', null);
    }

    public function test_chip_callback_requires_rsa_signature_and_settles_server_verified_purchase(): void
    {
        $this->configureChip();
        $privateKey = file_get_contents(base_path('tests/Fixtures/chip-callback-private.pem'));
        $this->assertIsString($privateKey);
        $keyPair = openssl_pkey_get_private($privateKey);
        $this->assertNotFalse($keyPair);
        $keyDetails = openssl_pkey_get_details($keyPair);
        $publicKey = $keyDetails['key'];
        $this->assertIsString($publicKey);

        Http::fake([
            'gate.chip-in.asia/api/v1/purchases/' => Http::response([
                'id' => 'purchase-1',
                'checkout_url' => 'https://gate.chip-in.asia/p/purchase-1/',
            ], 201),
            'gate.chip-in.asia/api/v1/public_key/' => Http::response(json_encode($publicKey), 200),
            'gate.chip-in.asia/api/v1/purchases/purchase-1/' => Http::response($this->chipPurchase(), 200),
        ]);
        Cache::forget('chip.collect.public_key');

        $reference = $this->postJson('/api/v1/checkout', $this->payload())
            ->assertCreated()
            ->json('data.order_reference');
        $rawBody = json_encode(['id' => 'purchase-1', 'status' => 'paid', 'event_type' => 'purchase.paid']);
        $this->assertIsString($rawBody);
        $this->assertTrue(openssl_sign($rawBody, $signature, $privateKey, OPENSSL_ALGO_SHA256));
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => base64_encode($signature)];

        $this->call('POST', '/api/v1/payments/chip/callback', [], [], [], array_replace($headers, ['HTTP_X_SIGNATURE' => 'invalid']), $rawBody)
            ->assertForbidden();
        $this->call('POST', '/api/v1/payments/chip/callback', [], [], [], $headers, $rawBody)->assertOk();
        $this->call('POST', '/api/v1/payments/chip/callback', [], [], [], $headers, $rawBody)->assertOk();

        $this->assertSame('paid', Order::where('reference', $reference)->value('status'));
        $this->assertSame('published', Invitation::firstOrFail()->status);
        $this->assertDatabaseHas('payment_webhook_events', [
            'provider' => 'chip',
            'event_reference' => 'chip:purchase-1:purchase.paid',
            'processing_status' => 'processed',
        ]);
    }

    public function test_premium_template_requires_premium_package(): void
    {
        $this->fakeBill();

        $this->postJson('/api/v1/checkout', $this->payload(['template' => 'taman-senja']))->assertUnprocessable();
    }

    public function test_luxury_flow_requires_special_or_premium_package(): void
    {
        foreach (['storyboard', 'luxury-scroll'] as $flow) {
            $this->postJson('/api/v1/checkout', $this->payload([
                'content' => ['flow' => $flow],
            ]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.package.0', 'Kad mewah memerlukan pakej Istimewa atau Seri.');
        }

        $this->fakeBill();
        foreach (['storyboard', 'luxury-scroll'] as $flow) {
            $this->postJson('/api/v1/checkout', $this->payload([
                'package' => 'premium',
                'content' => ['flow' => $flow],
            ]))->assertCreated();
        }
    }

    public function test_gateway_error_marks_order_failed(): void
    {
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.chat_id' => 'admin-chat',
            'services.payments.frontend_url' => 'https://cards.example.test',
        ]);
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::response(['ok' => true], 200),
            '*' => Http::response(['error' => 'x'], 500),
        ]);

        $this->postJson('/api/v1/checkout', $this->payload())->assertStatus(502);
        $this->assertDatabaseHas('orders', ['status' => 'failed']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org/bot')
            && $request['chat_id'] === 'admin-chat'
            && str_contains($request['text'], 'PAYMENT FAILED')
            && str_contains($request['text'], 'https://wa.me/60123456789?text=')
            && str_contains($request['text'], 'Gateway reference: Not created')
            && str_contains($request['text'], 'Card link: https://cards.example.test/jemputan/'));
    }

    public function test_pending_card_support_link_is_admin_only_and_read_only(): void
    {
        $reference = $this->checkout();
        $invitation = Invitation::firstOrFail();

        $this->getJson("/api/v1/orders/{$reference}")
            ->assertOk()
            ->assertJsonPath('data.reference', $reference)
            ->assertJsonPath('data.invitation.public_path', null)
            ->assertJsonMissingPath('data.provider_reference')
            ->assertJsonMissingPath('data.invitation.support_path');
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}")->assertNotFound();

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $supportPath = InvitationSupport::supportPath($invitation);
        $this->assertNotNull($supportPath);
        $token = parse_url($supportPath, PHP_URL_QUERY);
        parse_str((string) $token, $query);

        $this->actingAs($admin)->getJson('/api/v1/admin/invitations')
            ->assertOk()
            ->assertJsonPath('data.0.support_path', $supportPath)
            ->assertJsonPath('data.0.order.reference', $reference)
            ->assertJsonPath('data.0.order.provider_reference', 'bill_1');

        $this->getJson("/api/v1/invitations/public/{$invitation->slug}?support=invalid")->assertNotFound();
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}?support={$query['support']}")
            ->assertOk()
            ->assertJsonPath('data.support_preview', true)
            ->assertJsonPath('data.rsvp_enabled', false)
            ->assertJsonPath('data.guestbook_enabled', false);
    }

    public function test_paid_payment_sends_telegram_notification_with_admin_details_and_public_link(): void
    {
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.chat_id' => 'admin-chat',
            'services.payments.frontend_url' => 'https://cards.example.test',
        ]);
        $reference = $this->checkout();

        $this->fakeBill(paid: true);
        $this->getJson("/api/v1/orders/{$reference}")->assertJsonPath('data.status', 'paid');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org/bot')
            && $request['chat_id'] === 'admin-chat'
            && str_contains($request['text'], 'PAYMENT SUCCESS')
            && str_contains($request['text'], 'Aminah Ali')
            && str_contains($request['text'], '012-345 6789')
            && str_contains($request['text'], 'aminah@example.test')
            && str_contains($request['text'], 'Asas')
            && str_contains($request['text'], 'Voucher: None')
            && str_contains($request['text'], $reference)
            && str_contains($request['text'], 'Payment recorded at: ')
            && str_contains($request['text'], 'https://wa.me/60123456789?text=')
            && str_contains($request['text'], 'Gateway reference: bill_1')
            && str_contains($request['text'], 'Card link: https://cards.example.test/jemputan/'));

        Http::assertSent(function ($request) use ($reference): bool {
            if (! str_contains($request->url(), 'api.telegram.org/bot')) {
                return false;
            }
            $whatsappLine = collect(explode("\n", (string) $request['text']))
                ->first(fn (string $line): bool => str_starts_with($line, 'WhatsApp: '));
            if (! is_string($whatsappLine)) {
                return false;
            }
            $query = [];
            parse_str((string) parse_url(substr($whatsappLine, strlen('WhatsApp: ')), PHP_URL_QUERY), $query);

            return isset($query['text'])
                && str_contains($query['text'], 'Payment status: Success')
                && str_contains($query['text'], 'Full name: Aminah Ali')
                && str_contains($query['text'], 'Phone: 012-345 6789')
                && str_contains($query['text'], 'Email: aminah@example.test')
                && str_contains($query['text'], 'Package: Asas')
                && str_contains($query['text'], 'Total: RM 19.00')
                && str_contains($query['text'], 'Voucher: None')
                && str_contains($query['text'], 'Order reference: '.$reference)
                && str_contains($query['text'], 'Payment recorded at: ')
                && ! str_contains($query['text'], 'Gateway reference:')
                && ! str_contains($query['text'], 'Card link:');
        });
    }

    public function test_cancelled_payment_sends_telegram_notification_with_support_link(): void
    {
        $this->configureChip();
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.chat_id' => 'admin-chat',
            'services.payments.frontend_url' => 'https://cards.example.test',
        ]);
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::response(['ok' => true], 200),
            'gate.chip-in.asia/api/v1/purchases/' => Http::response([
                'id' => 'purchase-failed',
                'checkout_url' => 'https://gate.chip-in.asia/p/purchase-failed/',
            ], 201),
            'gate.chip-in.asia/api/v1/purchases/purchase-failed/' => Http::response([
                'id' => 'purchase-failed',
                'status' => 'cancelled',
            ], 200),
        ]);

        $reference = $this->postJson('/api/v1/checkout', $this->payload())
            ->assertCreated()
            ->json('data.order_reference');
        $this->getJson("/api/v1/orders/{$reference}")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.invitation.public_path', null)
            ->assertJsonMissingPath('data.provider_reference');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org/bot')
            && $request['chat_id'] === 'admin-chat'
            && str_contains($request['text'], 'PAYMENT FAILED')
            && str_contains($request['text'], $reference)
            && str_contains($request['text'], 'https://wa.me/60123456789?text=')
            && str_contains($request['text'], 'Gateway reference: purchase-failed')
            && str_contains($request['text'], 'Card link: https://cards.example.test/jemputan/'));
    }

    public function test_paid_bill_publishes_invitation_and_exposes_unique_link(): void
    {
        $reference = $this->checkout();
        $slug = Invitation::firstOrFail()->slug;

        $this->getJson("/api/v1/invitations/public/{$slug}")->assertNotFound();

        $this->fakeBill(paid: true);
        $this->getJson("/api/v1/orders/{$reference}")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.invitation.public_path', "/jemputan/{$slug}");

        $this->getJson("/api/v1/invitations/public/{$slug}")
            ->assertOk()
            ->assertJsonPath('data.content.bride', 'Alya')
            ->assertJsonMissingPath('data.user_id');

        $this->getJson("/api/v1/orders/{$reference}")->assertJsonPath('data.status', 'paid');
        $this->assertSame(1, Order::where('status', 'paid')->count());
    }

    public function test_amount_mismatch_does_not_publish(): void
    {
        $reference = $this->checkout();
        $this->fakeBill(paid: true, amount: 100);

        $this->getJson("/api/v1/orders/{$reference}")
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.invitation.public_path', null);
    }

    public function test_callback_requires_valid_signature_and_publishes(): void
    {
        $reference = $this->checkout();
        $params = ['id' => 'bill_1', 'collection_id' => 'col123', 'paid' => 'true', 'state' => 'paid', 'amount' => '1900', 'paid_amount' => '1900'];
        $pairs = collect($params)->map(fn ($v, $k) => $k.$v)->sort(SORT_STRING | SORT_FLAG_CASE)->values()->all();
        $signature = hash_hmac('sha256', implode('|', $pairs), 'sig-secret');

        $this->post('/api/v1/payments/billplz/callback', $params + ['x_signature' => 'bad'])->assertForbidden();
        $this->assertSame('pending', Order::where('reference', $reference)->value('status'));

        $this->post('/api/v1/payments/billplz/callback', $params + ['x_signature' => $signature])->assertOk();
        $this->post('/api/v1/payments/billplz/callback', $params + ['x_signature' => $signature])->assertOk();

        $this->assertSame('paid', Order::where('reference', $reference)->value('status'));
        $this->assertSame('published', Invitation::firstOrFail()->status);
        $this->assertDatabaseCount('payment_webhook_events', 1);
    }

    public function test_registration_stores_phone_and_consent_and_customer_record(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Siti Aminah', 'phone' => '0123456789', 'email' => 'Siti@Example.test',
            'password' => 'password123', 'password_confirmation' => 'password123', 'marketing_consent' => true,
        ])->assertCreated()->assertJsonPath('user.phone', '0123456789')->assertJsonMissingPath('user.password');

        $this->assertDatabaseHas('customers', ['email' => 'siti@example.test', 'source' => 'register', 'marketing_consent' => true]);
        $this->postJson('/api/v1/auth/register', [
            'name' => 'X', 'email' => 'x@example.test', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertUnprocessable();
    }

    public function test_guest_purchase_can_be_claimed_only_with_reference_and_matching_email(): void
    {
        $reference = $this->checkout();
        $this->fakeBill(paid: true);
        $this->getJson("/api/v1/orders/{$reference}")->assertJsonPath('data.status', 'paid');

        $register = fn (string $email) => $this->postJson('/api/v1/auth/register', [
            'name' => 'Aminah', 'phone' => '0123456789', 'email' => $email,
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->json('token');

        $stranger = $register('stranger@example.test');
        $this->withToken($stranger)->postJson('/api/v1/me/claim', ['reference' => $reference])->assertUnprocessable();
        $this->withToken($stranger)->getJson('/api/v1/me/invitations')->assertJsonCount(0, 'data');

        app('auth')->forgetGuards();
        $owner = $register('aminah@example.test');
        $this->withToken($owner)->getJson('/api/v1/me/invitations')->assertJsonCount(0, 'data');
        app('auth')->forgetGuards();
        $this->withToken($owner)->postJson('/api/v1/me/claim', ['reference' => $reference])->assertOk();
        app('auth')->forgetGuards();
        $this->withToken($owner)->getJson('/api/v1/me/invitations')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'published');
        $this->withToken($owner)->postJson('/api/v1/me/claim', ['reference' => $reference])->assertUnprocessable();
    }

    public function test_wishes_are_stored_server_side_for_published_cards_only(): void
    {
        $reference = $this->checkout();
        $slug = Invitation::firstOrFail()->slug;

        $this->postJson("/api/v1/invitations/public/{$slug}/wishes", ['name' => 'Ros', 'message' => 'Tahniah'])->assertNotFound();

        $this->fakeBill(paid: true);
        $this->getJson("/api/v1/orders/{$reference}")->assertJsonPath('data.status', 'paid');

        $this->postJson("/api/v1/invitations/public/{$slug}/wishes", ['name' => 'Ros', 'message' => 'Tahniah'])->assertCreated();
        $this->postJson("/api/v1/invitations/public/{$slug}/wishes", ['name' => '', 'message' => 'x'])->assertUnprocessable();
        $this->getJson("/api/v1/invitations/public/{$slug}/wishes")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Ros');
    }

    public function test_customer_is_deduplicated_by_email_across_checkouts(): void
    {
        $this->checkout();
        $this->checkout(['customer' => ['email' => 'aminah@example.test', 'marketing_consent' => false]]);

        $this->assertSame(1, Customer::count());
        $this->assertTrue(Customer::firstOrFail()->marketing_consent);
    }

    public function test_drafts_are_private_and_can_be_checked_out_by_owner(): void
    {
        $owner = User::factory()->create(['phone' => '0123456789']);
        $other = User::factory()->create();

        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', ['template' => 'seri-kasih', 'content' => ['bride' => 'Alya']])
            ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

        $this->actingAs($other)->putJson("/api/v1/me/invitations/{$id}", ['content' => ['bride' => 'Hack']])->assertNotFound();
        $this->actingAs($other)->getJson('/api/v1/me/invitations')->assertJsonCount(0, 'data');

        $this->fakeBill();
        $this->actingAs($owner)->postJson('/api/v1/checkout', [
            'template' => 'seri-kasih', 'package' => 'starter', 'content' => ['bride' => 'Alya', 'groom' => 'Hakim'], 'invitation_id' => $id,
        ])->assertCreated();

        $this->assertSame(1, Invitation::count());
        $this->assertSame('pending_payment', Invitation::firstOrFail()->status);
        $this->actingAs($owner)->getJson('/api/v1/me/invitations')->assertJsonPath('data.0.order.status', 'pending');
    }

    public function test_card_home_layouts_are_validated_and_preserved_on_unrelated_updates(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $layouts = [
            'classic' => ['x' => 10, 'y' => 20, 'width' => 80, 'height' => 60],
            'luxury-scroll' => ['x' => 5, 'y' => 10, 'width' => 90, 'height' => 80],
        ];
        $homeContent = [
            'classic' => [
                'introEnabled' => false,
                'greetingEnabled' => true,
                'openingLineEnabled' => false,
                'openingLineMs' => 'Teks pembuka lalai',
                'messageEn' => 'Default invitation message',
                'introTitleMs' => 'Pengenalan jemputan',
                'introButtonEn' => 'Open invitation',
            ],
        ];
        $classicPages = [
            'home' => [
                'layout' => ['x' => 12, 'y' => 18, 'width' => 76, 'height' => 68],
                'typography' => ['nameFont' => 'allura', 'nameScale' => 120, 'bodyFont' => 'lora', 'bodyScale' => 110],
                'showFrame' => false,
                'frameOpacity' => 45,
                'frameRadius' => 16,
            ],
            'events' => [
                'layout' => ['x' => 8, 'y' => 10, 'width' => 84, 'height' => 80],
                'showFrame' => true,
                'frameOpacity' => 70,
                'frameRadius' => 24,
            ],
        ];
        $body = [
            'name' => 'Layout Test',
            'category' => 'Kahwin',
            'background' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAACklEQVR4nGMAAQAABQABDQottAAAAABJRU5ErkJggg==',
            'home_layouts' => $layouts,
            'home_typography' => ['classic' => ['nameFont' => 'allura', 'nameScale' => 115, 'bodyFont' => 'lora', 'bodyScale' => 105]],
            'home_content' => $homeContent,
            'classic_pages' => $classicPages,
        ];
        $created = $this->actingAs($admin)->postJson('/api/v1/admin/card-designs', $body)
            ->assertCreated()->assertJsonPath('data.home_layouts.classic.width', 80)
            ->assertJsonPath('data.home_typography.classic.nameFont', 'allura')
            ->assertJsonPath('data.home_content.classic.introEnabled', false)
            ->assertJsonPath('data.home_content.classic.openingLineMs', 'Teks pembuka lalai')
            ->assertJsonPath('data.classic_pages.home.layout.x', 12)
            ->assertJsonPath('data.classic_pages.home.typography.nameScale', 120)
            ->assertJsonPath('data.classic_pages.home.showFrame', false)
            ->assertJsonPath('data.classic_pages.events.frameRadius', 24);
        $id = $created->json('data.id');
        $code = $created->json('data.code');
        $invitation = Invitation::create([
            'user_id' => $admin->id,
            'template_id' => $id,
            'slug' => 'home-layout-test',
            'status' => 'published',
            'content' => ['bride' => 'Alya', 'groom' => 'Hakim'],
        ]);
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}")
            ->assertOk()->assertJsonPath('data.template.home_layouts.classic.x', 10)
            ->assertJsonPath('data.template.home_typography.classic.nameFont', 'allura')
            ->assertJsonPath('data.template.home_content.classic.messageEn', 'Default invitation message')
            ->assertJsonPath('data.template.classic_pages.home.layout.width', 76)
            ->assertJsonPath('data.template.classic_pages.events.layout.y', 10);
        unset($body['background'], $body['home_layouts'], $body['home_typography'], $body['home_content']);
        $this->actingAs($admin)->putJson("/api/v1/admin/card-designs/$id", $body)
            ->assertOk()->assertJsonPath('data.home_layouts.luxury-scroll.y', 10)
            ->assertJsonPath('data.home_typography.classic.bodyFont', 'lora')
            ->assertJsonPath('data.home_content.classic.introTitleMs', 'Pengenalan jemputan');
        $catalog = $this->getJson('/api/v1/templates')->assertOk()->json('data');
        $this->assertEquals($layouts, collect($catalog)->firstWhere('code', $code)['home_layouts']);
        $this->assertEquals($classicPages, collect($catalog)->firstWhere('code', $code)['classic_pages']);
        $updated = $layouts;
        $updated['classic']['x'] = 15;
        $updated['classic']['width'] = 75;
        $this->actingAs($admin)->putJson("/api/v1/admin/card-designs/$id", [...$body, 'home_layouts' => $updated])->assertOk();
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}")
            ->assertOk()->assertJsonPath('data.template.home_layouts.classic.x', 15);

        $updatedClassicPages = $classicPages;
        $updatedClassicPages['events']['layout']['x'] = 14;
        $this->actingAs($admin)->putJson("/api/v1/admin/card-designs/$id", [...$body, 'classic_pages' => $updatedClassicPages])
            ->assertOk()->assertJsonPath('data.classic_pages.events.layout.x', 14);
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}")
            ->assertOk()->assertJsonPath('data.template.classic_pages.events.layout.x', 14);

        foreach ([
            ['other' => $layouts['classic']],
            ['classic' => ['x' => 30, 'y' => 0, 'width' => 80, 'height' => 50]],
            ['classic' => ['x' => 0, 'y' => 0, 'width' => 9, 'height' => 50]],
            ['classic' => ['x' => 0, 'width' => 50, 'height' => 50]],
        ] as $invalid) {
            $this->actingAs($admin)->putJson("/api/v1/admin/card-designs/$id", [...$body, 'home_layouts' => $invalid])->assertUnprocessable();
        }
        foreach ([
            ['classic' => ['nameFont' => 'invalid-font']],
            ['classic' => ['bodyScale' => 200]],
            ['bad-flow' => ['nameScale' => 100]],
        ] as $invalid) {
            $this->actingAs($admin)->putJson("/api/v1/admin/card-designs/$id", [...$body, 'home_typography' => $invalid])->assertUnprocessable();
        }
        foreach ([
            ['bad-flow' => ['introEnabled' => false]],
            ['classic' => ['introEnabled' => 'no']],
            ['classic' => ['messageMs' => str_repeat('x', 301)]],
        ] as $invalid) {
            $this->actingAs($admin)->putJson("/api/v1/admin/card-designs/$id", [...$body, 'home_content' => $invalid])->assertUnprocessable();
        }
        foreach ([
            ['other' => ['showFrame' => true]],
            ['events' => ['layout' => ['x' => 30, 'y' => 0, 'width' => 80, 'height' => 50]]],
            ['events' => ['typography' => ['bodyScale' => 200]]],
            ['events' => ['frameRadius' => 50]],
        ] as $invalid) {
            $this->actingAs($admin)->putJson("/api/v1/admin/card-designs/$id", [...$body, 'classic_pages' => $invalid])->assertUnprocessable();
        }
        $this->actingAs($admin)->putJson("/api/v1/admin/card-designs/$id", [...$body, 'home_layouts' => []])
            ->assertOk()->assertJsonPath('data.home_layouts', null);
        $this->actingAs($admin)->putJson("/api/v1/admin/card-designs/$id", [...$body, 'classic_pages' => []])
            ->assertOk()->assertJsonPath('data.classic_pages', null);
    }

    public function test_admin_endpoints_are_forbidden_for_customers_and_open_to_admins(): void
    {
        $this->checkout();
        $invitation = Invitation::firstOrFail();
        $invitation->update(['content' => [...$invitation->content, 'couplePhoto' => 'data:image/jpeg;base64,AAAA']]);
        $customer = User::factory()->create();
        $admin = User::factory()->create(['password' => 'password123']);
        $admin->forceFill(['is_admin' => true])->save();

        $this->getJson('/api/v1/admin/stats')->assertUnauthorized();
        $this->actingAs($customer)->getJson('/api/v1/admin/customers')->assertForbidden();

        $this->postJson('/api/v1/admin/auth/login', ['email' => $customer->email, 'password' => 'password'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'password123'])->assertOk()->assertJsonPath('user.is_admin', true);

        $this->actingAs($admin)->getJson('/api/v1/admin/stats')->assertOk()->assertJsonPath('data.customers_total', 1);
        $this->actingAs($admin)->getJson('/api/v1/admin/customers?consent=1&q=aminah')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.orders_count', 1);
        $this->actingAs($admin)->getJson('/api/v1/admin/orders?status=pending')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin)->getJson('/api/v1/admin/invitations')
            ->assertOk()
            ->assertJsonMissingPath('data.0.content.donationQr')
            ->assertJsonMissingPath('data.0.content.couplePhoto')
            ->assertJsonPath('data.0.has_couple_photo', true);
    }

    public function test_admin_orders_include_the_live_photobook_url_only_for_published_entitled_cards(): void
    {
        $reference = $this->checkout(['package' => 'premium-plus']);
        $invitation = Order::where('reference', $reference)->firstOrFail()->invitation;
        $invitation->update(['photobook_enabled' => false]);
        $this->billPaid = true;
        $this->billAmount = 6900;
        $this->getJson("/api/v1/orders/{$reference}")->assertOk()->assertJsonPath('data.status', 'paid');

        $invitation->refresh();
        // Publishing restores the feature from the package rather than keeping a stale flag.
        $this->assertTrue($invitation->photobook_enabled);
        $this->assertSame('published', $invitation->status);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin)->getJson('/api/v1/admin/orders?status=paid')
            ->assertOk()
            ->assertJsonPath('data.0.invitation.photobook_path', "/photobook/{$invitation->slug}");

        $this->getJson("/api/v1/invitations/public/{$invitation->slug}/photobook")
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}")
            ->assertOk()
            ->assertJsonPath('data.photobook_enabled', true);

        // The package decides the feature, so removing it there removes the Live Wall link.
        $package = $invitation->package;
        $this->actingAs($admin)->putJson("/api/v1/admin/packages/{$package->id}", [
            'name' => $package->name,
            'price_sen' => $package->price_sen,
            'features' => $package->features,
            'validity_days_after_event' => $package->validity_days_after_event,
            'rsvp_enabled' => $package->rsvp_enabled,
            'guestbook_enabled' => $package->guestbook_enabled,
            'photobook_enabled' => false,
            'premium_templates' => $package->premium_templates,
            'is_active' => $package->is_active,
            'sort_order' => $package->sort_order,
        ])->assertOk();

        $this->assertFalse($invitation->fresh()->photobook_enabled);
        $this->actingAs($admin)->getJson('/api/v1/admin/orders?status=paid')
            ->assertJsonPath('data.0.invitation.photobook_path', null);
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}/photobook")->assertNotFound();
    }

    public function test_photobook_is_exclusive_to_the_seri_package(): void
    {
        $this->assertFalse((bool) Package::where('slug', 'starter')->value('photobook_enabled'));
        $this->assertFalse((bool) Package::where('slug', 'premium')->value('photobook_enabled'));
        $this->assertTrue((bool) Package::where('slug', 'premium-plus')->value('photobook_enabled'));

        // Ticking Fotobuku on the card means only Seri can be bought.
        foreach (['starter', 'premium'] as $slug) {
            $this->postJson('/api/v1/checkout', $this->payload([
                'package' => $slug,
                'content' => ['photobookEnabled' => true],
            ]))
                ->assertUnprocessable()
                ->assertJsonPath('error_code', 'photobook_requires_seri')
                ->assertJsonPath('errors.package.0', 'Fotobuku Polaroid hanya tersedia dalam pakej Seri. Pilih pakej Seri atau matikan halaman Fotobuku.');
        }

        $reference = $this->checkout([
            'package' => 'premium-plus',
            'content' => ['photobookEnabled' => true],
        ]);
        $this->billPaid = true;
        $this->billAmount = 6900;
        $this->getJson("/api/v1/orders/{$reference}")->assertOk()->assertJsonPath('data.status', 'paid');

        $invitation = Invitation::firstOrFail();
        $this->assertSame('premium-plus', $invitation->package->slug);
        $this->assertTrue($invitation->photobook_enabled);
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}")
            ->assertOk()
            ->assertJsonPath('data.photobook_enabled', true)
            ->assertJsonPath('data.package.slug', 'premium-plus');
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}/photobook")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_rsvp_requires_a_package_that_includes_it(): void
    {
        $this->postJson('/api/v1/checkout', $this->payload([
            'package' => 'starter',
            'content' => ['rsvpEnabled' => true],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'rsvp_requires_premium');

        $this->fakeBill();
        $this->postJson('/api/v1/checkout', $this->payload([
            'package' => 'premium',
            'content' => ['rsvpEnabled' => true],
        ]))->assertCreated();
    }

    public function test_seri_entitlement_is_restored_for_classic_and_luxury_cards_when_payment_publishes(): void
    {
        foreach (['classic', 'storyboard'] as $flow) {
            $reference = $this->checkout([
                'package' => 'premium-plus',
                'content' => ['flow' => $flow],
            ]);
            $invitation = Order::where('reference', $reference)->firstOrFail()->invitation;
            $invitation->update(['photobook_enabled' => false]);
            $this->billPaid = true;
            $this->billAmount = 6900;

            $this->getJson("/api/v1/orders/{$reference}")
                ->assertOk()
                ->assertJsonPath('data.status', 'paid');
            $this->getJson("/api/v1/invitations/public/{$invitation->slug}")
                ->assertOk()
                ->assertJsonPath('data.content.flow', $flow)
                ->assertJsonPath('data.photobook_enabled', true);
        }
    }

    public function test_customer_csv_export_neutralises_formulas_and_respects_consent(): void
    {
        Customer::capture('=cmd|calc', 'evil@example.test', '0123456789', true, 'checkout');
        Customer::capture('No Consent', 'no@example.test', '0123456789', false, 'checkout');
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $csv = $this->actingAs($admin)->get('/api/v1/admin/customers/export?consent=1')->assertOk()->streamedContent();

        $this->assertStringContainsString("'=cmd|calc", $csv);
        $this->assertStringNotContainsString('no@example.test', $csv);
    }

    public function test_admin_can_manage_paid_invitations_and_view_their_guest_responses(): void
    {
        $this->checkout();
        $invitation = Invitation::firstOrFail();
        $invitation->wishes()->create(['name' => 'Guest', 'message' => 'Congratulations']);
        $invitation->rsvpResponses()->create(['guest_name' => 'Guest', 'attendance' => 'attending', 'pax' => 2]);
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $customer = User::factory()->create();
        $url = "/api/v1/admin/invitations/{$invitation->id}";

        $this->getJson("{$url}/responses")->assertUnauthorized();
        $this->actingAs($customer)->getJson("{$url}/responses")->assertForbidden();
        $this->actingAs($customer)->patchJson($url, ['expires_at' => null])->assertForbidden();
        $this->actingAs($admin)->getJson("{$url}/responses")
            ->assertOk()->assertJsonPath('data.summary.attending_guests', 2)
            ->assertJsonPath('data.wishes.0.message', 'Congratulations');
        $this->actingAs($admin)->patchJson($url, ['status' => 'published'])->assertUnprocessable();

        $invitation->orders()->firstOrFail()->update(['status' => 'paid']);
        $invitation->update(['status' => 'published']);
        $this->actingAs($admin)->patchJson($url, ['status' => 'suspended'])
            ->assertOk()->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.public_path', null);
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}")->assertNotFound();
        $invitation->update(['user_id' => $customer->id]);
        $this->actingAs($customer)->deleteJson("/api/v1/me/invitations/{$invitation->id}")->assertUnprocessable();
        $this->actingAs($customer)->getJson("/api/v1/me/invitations/{$invitation->id}/responses")
            ->assertOk()->assertJsonPath('data.summary.wishes_total', 1);
        $this->actingAs($customer)->postJson('/api/v1/checkout', [
            'template' => 'seri-kasih', 'package' => 'starter',
            'content' => ['bride' => 'Alya'], 'invitation_id' => $invitation->id,
        ])->assertNotFound();
        $this->actingAs($admin)->patchJson($url, ['status' => 'published', 'expires_at' => '2030-01-01T00:00:00Z'])
            ->assertOk()->assertJsonPath('data.status', 'published');
        $this->actingAs($admin)->patchJson($url, ['status' => 'draft'])->assertUnprocessable();
    }

    public function test_package_management_is_admin_only_and_seed_does_not_overwrite_changes(): void
    {
        $package = Package::where('slug', 'starter')->firstOrFail();
        $customer = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $changes = [
            'name' => 'Custom', 'price_sen' => 2750, 'features' => ['Online invitation', 'Guestbook'],
            'validity_days_after_event' => 60, 'rsvp_enabled' => true, 'guestbook_enabled' => false,
            'premium_templates' => true, 'photobook_enabled' => false, 'is_active' => true, 'sort_order' => 1,
        ];
        $url = "/api/v1/admin/packages/{$package->id}";
        $this->putJson($url, $changes)->assertUnauthorized();
        $this->actingAs($customer)->putJson($url, $changes)->assertForbidden();
        $this->actingAs($admin)->putJson($url, [...$changes, 'price_sen' => -1])->assertUnprocessable();
        $this->actingAs($admin)->putJson($url, $changes)->assertOk()->assertJsonPath('data.price_sen', 2750);
        $this->seed();
        $this->getJson('/api/v1/packages')->assertJsonFragment(['name' => 'Custom', 'price_sen' => 2750]);
        $this->assertFalse($package->fresh()->guestbook_enabled);
    }

    public function test_checkout_applies_current_package_entitlements_when_publishing(): void
    {
        $package = Package::where('slug', 'starter')->firstOrFail();
        $package->update(['rsvp_enabled' => true, 'guestbook_enabled' => true]);
        $version = $package->fresh()->catalogVersion();
        $reference = $this->checkout(['package_version' => $version]);
        $invitation = Invitation::firstOrFail();
        $package->update(['price_sen' => 2500, 'rsvp_enabled' => false, 'guestbook_enabled' => false, 'validity_days_after_event' => 5]);
        $this->postJson('/api/v1/checkout', $this->payload(['package_version' => $version]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.package.0', 'Harga atau ciri pakej ini telah dikemas kini. Sila muat semula halaman dan semak semula sebelum membayar.');
        $this->fakeBill(paid: true);
        $this->getJson("/api/v1/orders/{$reference}")->assertJsonPath('data.status', 'paid');
        $invitation->refresh();
        // The order keeps its purchased validity window; guest features follow the package settings.
        $this->assertFalse($invitation->rsvp_enabled);
        $this->assertFalse($invitation->guestbook_enabled);
        $this->assertSame(CarbonImmutable::parse($invitation->content['date'])->addDays(30)->toDateString(), $invitation->expires_at->toDateString());
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}/wishes")->assertNotFound();
    }

    public function test_guestbook_can_be_disabled_for_future_purchases(): void
    {
        Package::where('slug', 'starter')->update(['guestbook_enabled' => false]);
        $reference = $this->checkout(['content' => ['showWishes' => false]]);
        $this->fakeBill(paid: true);
        $this->getJson("/api/v1/orders/{$reference}")->assertJsonPath('data.status', 'paid');
        $invitation = Invitation::firstOrFail();
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}")->assertJsonPath('data.guestbook_enabled', false);
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}/wishes")->assertNotFound();
        $this->postJson("/api/v1/invitations/public/{$invitation->slug}/wishes", ['name' => 'Guest', 'message' => 'Best wishes'])->assertNotFound();
    }
}
