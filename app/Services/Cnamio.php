<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Server only: this app's Cnamio client. There is no PHP SDK, so it calls the documented REST API
 * (https://cnamio.com/openapi.json) with Laravel's HTTP client, the way the Node.js and Python SDKs do.
 *
 * - CNAMIO_APPLICATION_ID and CNAMIO_SECRET set: your own test or live application ("credentials" mode).
 * - Not set: "sandbox" mode. A 30-minute session of Cnamio's agent sandbox (POST /v1/agent/sandbox, the REST twin of
 *   the MCP tool start_sandbox) stands in for your application. No account, nothing real is read or written: any
 *   domain connects, conflict.<domain> has a record in the way, pending.<domain> never propagates. The sandbox sends
 *   no webhooks to you, so this app also reconciles with the status route (and `php artisan cnamio:simulate-webhook`
 *   sends a locally signed webhook to try the endpoint).
 *
 * Sessions are kept in Laravel's cache: PHP starts fresh on every request, and the browser window and the server's
 * status calls must share the sandbox session (a sandbox session only sees the connections it started).
 */
class Cnamio
{
    public const API_BASE_URL = 'https://api.cnamio.com';

    /** Not a secret: only accepted in sandbox mode, so the example runs with no setup. */
    public const SANDBOX_WEBHOOK_SECRET = 'sandbox-mode-only-webhook-secret';

    private const SANDBOX_OWNERSHIP_KEY = 'sandbox-mode-only-ownership-key';

    private const RECORD_PREFIX = 'example-saas-verify';

    private const SANDBOX_CACHE_KEY = 'cnamio.sandbox-session';

    private string $baseUrl;

    private ?string $applicationId;

    private ?string $secret;

    private ?string $ownershipKey;

    private ?string $webhookSecret;

    private string $target;

    public function __construct(?array $config = null)
    {
        $config ??= (array) config('services.cnamio', []);
        $value = fn (string $key): ?string => isset($config[$key]) && $config[$key] !== '' ? (string) $config[$key] : null;
        $this->baseUrl = rtrim($value('base_url') ?? self::API_BASE_URL, '/');
        $this->applicationId = $value('application_id');
        $this->secret = $value('secret');
        $this->ownershipKey = $value('ownership_key');
        $this->webhookSecret = $value('webhook_secret');
        $this->target = $value('target') ?? 'customers.example-saas.com';
    }

    public function mode(): string
    {
        return $this->applicationId !== null && $this->secret !== null ? 'credentials' : 'sandbox';
    }

    public function isSandbox(): bool
    {
        return $this->mode() === 'sandbox';
    }

    /** A CNAME to your hosting plus a TXT only this customer can satisfy (same values as recordsForUser in the SDKs). */
    public function recordsFor(string $customerId): array
    {
        $key = $this->ownershipKey ?? ($this->isSandbox() ? self::SANDBOX_OWNERSHIP_KEY : null);
        if ($key === null) {
            throw new InvalidArgumentException('Set CNAMIO_OWNERSHIP_KEY (any long random string) in the server environment.');
        }
        $value = substr(hash_hmac('sha256', $customerId, $key), 0, 32);

        return [
            ['type' => 'CNAME', 'host' => '{SUBDOMAIN}', 'value' => $this->target, 'ttl' => 300],
            ['type' => 'TXT', 'host' => '_'.self::RECORD_PREFIX.'.{SUBDOMAIN}', 'value' => self::RECORD_PREFIX.'='.$value, 'ttl' => 300],
        ];
    }

    /**
     * POST /token: a 60-minute session for the connect window. Binding the user, the domain and the records means the
     * page cannot change them. In sandbox mode, the shared sandbox session.
     *
     * @return array{token: string, applicationId: string}
     */
    public function createSession(?string $userId = null, ?string $domain = null, ?array $dnsRecords = null): array
    {
        if ($this->isSandbox()) {
            $session = $this->sandboxSession();

            return ['token' => $session['auth_token'], 'applicationId' => $session['application_id']];
        }
        $body = ['applicationId' => $this->applicationId, 'secret' => $this->secret];
        if ($userId !== null) {
            $body['userId'] = $userId;
        }
        if ($domain !== null) {
            $body['domain'] = $domain;
        }
        if ($dnsRecords !== null) {
            $body['dnsRecords'] = $dnsRecords;
        }
        $data = $this->request('post', '/token', $body);

        return ['token' => (string) $data['auth_token'], 'applicationId' => $this->applicationId];
    }

    /** A sandbox session has a user id of its own and refuses any other one. */
    public function sandboxUserId(): ?string
    {
        return $this->isSandbox() ? ($this->sandboxSession()['user_id'] ?? null) : null;
    }

    public function checkDomain(string $domain, array $dnsRecords): array
    {
        return $this->sessionCall('post', '/checkdomain', ['domain' => $domain, 'dnsRecords' => $dnsRecords, 'checkConflicts' => true]);
    }

    /** Manual setup: returns the exact records to show and starts watching propagation. */
    public function connect(string $domain, array $dnsRecords, ?string $userId = null): array
    {
        $body = ['domain' => $domain, 'dnsRecords' => $dnsRecords];
        if ($userId !== null) {
            $body['userId'] = $userId;
        }

        return $this->sessionCall('post', '/connect', $body);
    }

    /** ['status' => pending|in_progress|completed|failed, 'connected' => bool, 'health' => ...] */
    public function status(string $jobId): array
    {
        return $this->sessionCall('get', '/connect/'.rawurlencode($jobId).'/status');
    }

    public function webhookSecret(): ?string
    {
        return $this->webhookSecret ?? ($this->isSandbox() ? self::SANDBOX_WEBHOOK_SECRET : null);
    }

    /**
     * Cnamio-Signature is "sha256=<hex>" of HMAC-SHA256("{Cnamio-Timestamp}.{raw body}"); the timestamp must be within
     * 5 minutes. Pass the raw body exactly as received.
     */
    public static function verifyWebhook(string $rawBody, ?string $timestamp, ?string $signature, ?string $secret, ?int $now = null, int $tolerance = 300): bool
    {
        $timestamp = (string) $timestamp;
        $now ??= time();
        if (! $secret || ! preg_match('/^\d{1,12}$/', $timestamp) || abs($now - (int) $timestamp) > $tolerance) {
            return false;
        }
        $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

        return hash_equals($expected, (string) $signature);
    }

    /** Session-token routes: Authorization: Bearer <token> plus the applicationId header. An expired token is renewed once. */
    private function sessionCall(string $method, string $path, ?array $body = null): array
    {
        for ($attempt = 0; ; $attempt++) {
            $token = $this->sessionToken($attempt > 0);
            $applicationId = $this->isSandbox() ? $this->sandboxSession()['application_id'] : $this->applicationId;
            try {
                return $this->request($method, $path, $body, ['Authorization' => "Bearer {$token}", 'applicationId' => $applicationId]);
            } catch (CnamioException $e) {
                if ($attempt === 0 && $e->status === 401) {
                    continue;
                }
                throw $e;
            }
        }
    }

    private function sessionToken(bool $force): string
    {
        if ($this->isSandbox()) {
            return $this->sandboxSession($force)['auth_token'];
        }
        $key = 'cnamio.server-session.'.sha1((string) $this->applicationId);
        if ($force) {
            Cache::forget($key);
        }

        // Session tokens live 60 minutes; reuse one for 50.
        return Cache::remember($key, now()->addMinutes(50), fn () => $this->createSession()['token']);
    }

    /** One sandbox session for the whole app, renewed a minute before it expires. */
    private function sandboxSession(bool $force = false): array
    {
        $session = $force ? null : Cache::get(self::SANDBOX_CACHE_KEY);
        if (is_array($session) && strtotime((string) $session['expires_at']) - 60 > time()) {
            return $session;
        }
        $session = $this->request('post', '/v1/agent/sandbox', ['client' => ['name' => 'saas-custom-domains-laravel']]);
        Cache::put(self::SANDBOX_CACHE_KEY, $session, now()->addMinutes(29));

        return $session;
    }

    private function request(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        $http = Http::acceptJson()->withHeaders(['User-Agent' => 'saas-custom-domains-laravel'] + $headers)->connectTimeout(10)->timeout(30);
        try {
            $response = $method === 'get' ? $http->get($this->baseUrl.$path) : $http->post($this->baseUrl.$path, $body ?? []);
        } catch (ConnectionException) {
            throw new CnamioException(0, 'Cnamio could not be reached.');
        }
        if (! $response->successful()) {
            throw new CnamioException($response->status(), (string) ($response->json('message') ?? ''));
        }

        return (array) $response->json();
    }
}
