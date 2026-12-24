<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Passport\Passport;

abstract class TestCase extends BaseTestCase
{
    private static bool $passportKeysReady = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensurePassportKeys();
    }

    /**
     * Passport signs access tokens with these keys. They are generated once and never committed.
     * The lock is for `pest --parallel`: without it, processes that start together on a fresh
     * checkout overwrite each other's keys, or read a file that is only half written.
     */
    private function ensurePassportKeys(): void
    {
        if (self::$passportKeysReady) {
            return;
        }

        $lock = fopen(__FILE__, 'r');
        flock($lock, LOCK_EX);

        try {
            if (! is_file(Passport::keyPath('oauth-private.key')) || ! is_file(Passport::keyPath('oauth-public.key'))) {
                Artisan::call('passport:keys', ['--force' => true]);
            }
        } finally {
            fclose($lock);
        }

        self::$passportKeysReady = true;
    }
}
