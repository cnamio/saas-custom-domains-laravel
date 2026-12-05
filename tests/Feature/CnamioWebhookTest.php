<?php

namespace Tests\Feature;

use App\Models\CustomDomain;
use App\Services\Cnamio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The webhook route (POST /webhooks/cnamio): signature over the raw body, timestamp window, idempotency. */
class CnamioWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec-example-for-tests';

    private string $jobId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->jobId = 'job_'.Str::uuid();
        CustomDomain::create(['domain' => 'shop.example.com', 'customer_id' => 'cust_demo', 'status' => 'pending', 'job_id' => $this->jobId]);
    }

    private function send(array $event, string $secret = self::SECRET, ?int $timestamp = null, ?string $body = null, bool $signed = true): TestResponse
    {
        $raw = json_encode($event);
        $timestamp ??= time();
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($signed) {
            $server['HTTP_CNAMIO_TIMESTAMP'] = (string) $timestamp;
            $server['HTTP_CNAMIO_SIGNATURE'] = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$raw, $secret);
        }

        return $this->call('POST', '/webhooks/cnamio', [], [], [], $server, $body ?? $raw);
    }

    private function added(array $extra = []): array
    {
        return ['id' => (string) Str::uuid(), 'type' => 'domain.added', 'job_id' => $this->jobId, 'user_id' => 'cust_demo', 'domain' => 'shop.example.com'] + $extra;
    }

    private function domainStatus(): string
    {
        return CustomDomain::where('domain', 'shop.example.com')->value('status');
    }

    public function test_valid_domain_added_marks_the_domain_active(): void
    {
        $this->useCnamio(self::CREDENTIALS + ['webhook_secret' => self::SECRET]);
        $this->send($this->added())->assertOk();
        $this->assertSame('active', $this->domainStatus());
    }

    public function test_bad_signatures_are_refused_and_change_nothing(): void
    {
        $this->useCnamio(self::CREDENTIALS + ['webhook_secret' => self::SECRET]);
        $event = $this->added();
        $this->send($event, 'another-secret')->assertStatus(401);
        $this->send($event, body: json_encode(['domain' => 'evil.example.com'] + $event))->assertStatus(401);
        $this->send($event, timestamp: time() - 301)->assertStatus(401);
        $this->send($event, signed: false)->assertStatus(401);
        $this->assertSame('pending', $this->domainStatus());
    }

    public function test_sandbox_secret_refused_with_credentials_and_missing_secret_is_503(): void
    {
        $this->useCnamio(self::CREDENTIALS + ['webhook_secret' => self::SECRET]);
        $this->send($this->added(), Cnamio::SANDBOX_WEBHOOK_SECRET)->assertStatus(401);
        $this->useCnamio(self::CREDENTIALS);
        $this->send($this->added())->assertStatus(503);
    }

    public function test_sandbox_mode_accepts_the_sandbox_secret(): void
    {
        $this->useCnamio();
        $this->send($this->added(), Cnamio::SANDBOX_WEBHOOK_SECRET)->assertOk();
        $this->assertSame('active', $this->domainStatus());
    }

    public function test_retries_timeouts_unknown_domains_and_other_events(): void
    {
        $this->useCnamio(self::CREDENTIALS + ['webhook_secret' => self::SECRET]);
        $timeout = ['id' => (string) Str::uuid(), 'type' => 'domain.propagation.timeout', 'job_id' => $this->jobId, 'user_id' => 'cust_demo', 'domain' => 'shop.example.com'];
        $this->send($timeout)->assertOk();
        $this->assertSame('failed', $this->domainStatus());
        $this->send($timeout)->assertOk()->assertJsonPath('duplicate', true);
        $this->send(['id' => (string) Str::uuid(), 'type' => 'domain.added', 'job_id' => 'job_'.Str::uuid(), 'user_id' => 'cust_other', 'domain' => 'shop.example.com'])->assertOk();
        $this->assertSame('failed', $this->domainStatus(), 'another customer cannot claim this domain');
        $this->send(['id' => (string) Str::uuid(), 'type' => 'webhook.test', 'application_id' => 'app_test'])->assertOk();
    }
}
