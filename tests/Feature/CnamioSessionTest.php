<?php

namespace Tests\Feature;

use App\Models\CustomDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The session route (POST /api/cnamio/session) and the status reconciliation, with api.cnamio.com faked by Http::fake. */
class CnamioSessionTest extends TestCase
{
    use RefreshDatabase;

    private function fakeCnamio(int $tokenStatus = 200): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'api.cnamio.com/v1/agent/sandbox' => Http::response(['application_id' => 'app_sandbox', 'auth_token' => 'sandbox-token',
                'user_id' => 'sbx_user', 'expires_at' => now()->addMinutes(30)->toIso8601String()], 201),
            'api.cnamio.com/token' => $tokenStatus === 200
                ? Http::response(['auth_token' => 'app-session-token'])
                : Http::response(['message' => 'Invalid application credentials.'], $tokenStatus),
            'api.cnamio.com/connect/*' => Http::response(['status' => 'completed', 'connected' => true, 'health' => 'healthy']),
        ]);
    }

    private function sent(string $path): \Illuminate\Support\Collection
    {
        return Http::recorded(fn (Request $request) => parse_url($request->url(), PHP_URL_PATH) === $path);
    }

    public function test_credentials_session_is_created_on_the_server_and_bound(): void
    {
        $this->useCnamio(self::CREDENTIALS);
        $this->fakeCnamio();
        $response = $this->postJson('/api/cnamio/session', ['domain' => ' Shop.Example.com ']);
        $response->assertOk()
            ->assertJsonPath('token', 'app-session-token')
            ->assertJsonPath('applicationId', 'app_test_example')
            ->assertJsonPath('prefilledDomain', 'shop.example.com')
            ->assertJsonPath('userId', 'cust_demo')
            ->assertJsonPath('dnsRecords.0.type', 'CNAME')
            ->assertJsonPath('dnsRecords.1.type', 'TXT');
        $this->assertStringNotContainsString('example-secret-for-tests', $response->getContent(), 'the secret never reaches the browser');

        [$request] = $this->sent('/token')->first();
        $this->assertSame(['applicationId' => 'app_test_example', 'secret' => 'example-secret-for-tests', 'userId' => 'cust_demo',
            'domain' => 'shop.example.com', 'dnsRecords' => $response->json('dnsRecords')], $request->data());
        $this->assertSame('pending', CustomDomain::where('domain', 'shop.example.com')->value('status'));
    }

    public function test_sandbox_mode_uses_a_sandbox_session_and_never_token(): void
    {
        $this->useCnamio();
        $this->fakeCnamio();
        $this->postJson('/api/cnamio/session', ['domain' => 'shop.example.com'])
            ->assertOk()
            ->assertJsonPath('mode', 'sandbox')
            ->assertJsonPath('token', 'sandbox-token')
            ->assertJsonPath('applicationId', 'app_sandbox')
            ->assertJsonPath('userId', 'sbx_user'); // a sandbox session refuses any other user id
        $this->postJson('/api/cnamio/session', ['domain' => 'blog.example.com'])->assertOk();
        $this->assertCount(1, $this->sent('/v1/agent/sandbox'), 'the sandbox session is reused');
        $this->assertCount(0, $this->sent('/token'));
    }

    public function test_refused_locally(): void
    {
        $this->useCnamio(self::CREDENTIALS);
        $this->fakeCnamio();
        $this->postJson('/api/cnamio/session', ['domain' => 'not a domain'])->assertStatus(400);
        $this->postJson('/api/cnamio/session', [])->assertStatus(400);
        CustomDomain::create(['domain' => 'taken.example.com', 'customer_id' => 'cust_other', 'status' => 'active']);
        $this->postJson('/api/cnamio/session', ['domain' => 'taken.example.com'])->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_missing_ownership_key_with_credentials(): void
    {
        $this->useCnamio(['application_id' => 'app_x', 'secret' => 'y']);
        $this->fakeCnamio();
        $this->postJson('/api/cnamio/session', ['domain' => 'shop.example.com'])->assertStatus(500)->assertJsonPath('error', 'not_configured');
    }

    public function test_refused_credentials_become_a_502(): void
    {
        $this->useCnamio(self::CREDENTIALS);
        $this->fakeCnamio(401);
        $this->postJson('/api/cnamio/session', ['domain' => 'shop.example.com'])->assertStatus(502)->assertJsonPath('error', 'cnamio_credentials');
    }

    public function test_job_from_the_window_then_status_reconciliation(): void
    {
        $this->useCnamio(self::CREDENTIALS);
        $this->fakeCnamio();
        $this->postJson('/api/cnamio/session', ['domain' => 'shop.example.com'])->assertOk();
        $jobId = 'job_'.Str::uuid();
        $this->postJson('/api/domains/job', ['domain' => 'shop.example.com', 'jobId' => $jobId])->assertOk();
        $this->postJson('/api/domains/job', ['domain' => 'shop.example.com', 'jobId' => 'nope'])->assertStatus(400);
        $this->postJson('/api/domains/job', ['domain' => 'other.example.com', 'jobId' => $jobId])->assertStatus(404);

        $this->getJson('/api/domains')->assertOk()
            ->assertJsonPath('domains.0.domain', 'shop.example.com')
            ->assertJsonPath('domains.0.status', 'active');
        [$status] = $this->sent("/connect/{$jobId}/status")->first();
        $this->assertSame('Bearer app-session-token', $status->header('Authorization')[0]);
        $this->assertSame('app_test_example', $status->header('applicationId')[0]);
    }
}
