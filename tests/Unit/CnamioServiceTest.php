<?php

namespace Tests\Unit;

use App\Services\Cnamio;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Webhook verification and the per-customer records, against vectors computed with the official Node.js SDK
 * (verifyWebhook and ownershipValue), so this client signs and checks exactly like the SDKs.
 */
class CnamioServiceTest extends TestCase
{
    private const SECRET = 'whsec-example-for-tests';

    private const BODY = '{"id":"evt_1","type":"domain.added","domain":"shop.example.com"}';

    private const TIMESTAMP = '1796500000';

    private const SIGNATURE = 'sha256=d3c6f10779c2cd1e3fb53072265a9323bc501d37230b072dd1d7000a21b1682c';

    private const NOW = 1796500100;

    public function test_accepts_the_signature_the_sdk_computes(): void
    {
        $this->assertTrue(Cnamio::verifyWebhook(self::BODY, self::TIMESTAMP, self::SIGNATURE, self::SECRET, self::NOW));
    }

    public function test_refuses_wrong_secret_edited_body_bad_signature_and_missing_values(): void
    {
        $this->assertFalse(Cnamio::verifyWebhook(self::BODY, self::TIMESTAMP, self::SIGNATURE, 'another-secret', self::NOW));
        $this->assertFalse(Cnamio::verifyWebhook(str_replace('shop', 'evil', self::BODY), self::TIMESTAMP, self::SIGNATURE, self::SECRET, self::NOW));
        $this->assertFalse(Cnamio::verifyWebhook(self::BODY, self::TIMESTAMP, 'sha256=00', self::SECRET, self::NOW));
        $this->assertFalse(Cnamio::verifyWebhook(self::BODY, null, self::SIGNATURE, self::SECRET, self::NOW));
        $this->assertFalse(Cnamio::verifyWebhook(self::BODY, self::TIMESTAMP, null, self::SECRET, self::NOW));
        $this->assertFalse(Cnamio::verifyWebhook(self::BODY, self::TIMESTAMP, self::SIGNATURE, '', self::NOW));
        $this->assertFalse(Cnamio::verifyWebhook(self::BODY, '17965e5', self::SIGNATURE, self::SECRET, self::NOW));
    }

    public function test_refuses_a_timestamp_more_than_five_minutes_away(): void
    {
        $this->assertFalse(Cnamio::verifyWebhook(self::BODY, self::TIMESTAMP, self::SIGNATURE, self::SECRET, self::NOW + 301));
        $this->assertFalse(Cnamio::verifyWebhook(self::BODY, self::TIMESTAMP, self::SIGNATURE, self::SECRET, 1796500000 - 301));
    }

    public function test_records_are_a_cname_plus_the_ownership_txt_like_the_sdks(): void
    {
        $cnamio = new Cnamio(['application_id' => 'app_x', 'secret' => 'y', 'ownership_key' => str_repeat('k', 32)]);
        $this->assertSame([
            ['type' => 'CNAME', 'host' => '{SUBDOMAIN}', 'value' => 'customers.example-saas.com', 'ttl' => 300],
            ['type' => 'TXT', 'host' => '_example-saas-verify.{SUBDOMAIN}', 'value' => 'example-saas-verify=f58f39e95ee3919bbfc6ed0fe2c19b71', 'ttl' => 300],
        ], $cnamio->recordsFor('cust_demo'));
    }

    public function test_credentials_need_an_ownership_key_and_sandbox_mode_does_not(): void
    {
        $this->assertCount(2, (new Cnamio([]))->recordsFor('c'));
        $this->expectException(InvalidArgumentException::class);
        (new Cnamio(['application_id' => 'app_x', 'secret' => 'y']))->recordsFor('c');
    }

    public function test_webhook_secret_sandbox_only_value_only_in_sandbox_mode(): void
    {
        $this->assertSame(Cnamio::SANDBOX_WEBHOOK_SECRET, (new Cnamio([]))->webhookSecret());
        $this->assertNull((new Cnamio(['application_id' => 'app_x', 'secret' => 'y']))->webhookSecret());
        $this->assertSame(self::SECRET, (new Cnamio(['application_id' => 'app_x', 'secret' => 'y', 'webhook_secret' => self::SECRET]))->webhookSecret());
    }
}
