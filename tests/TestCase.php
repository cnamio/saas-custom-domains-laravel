<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected const CREDENTIALS = ['application_id' => 'app_test_example', 'secret' => 'example-secret-for-tests', 'ownership_key' => 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk'];

    /** The Cnamio settings for this test (config/services.php), starting from an empty configuration: sandbox mode. */
    protected function useCnamio(array $settings = []): void
    {
        config(['services.cnamio' => $settings + ['target' => 'customers.example-saas.com', 'base_url' => 'https://api.cnamio.com']]);
    }
}
