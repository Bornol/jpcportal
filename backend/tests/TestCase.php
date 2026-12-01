<?php

namespace Tests;

use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Notification preferences are cached statically for the duration of a
        // request. RefreshDatabase reuses primary keys across tests, so a
        // stale entry from a previous test could otherwise suppress or allow
        // notifications for an unrelated user with the same id.
        NotificationPreferenceService::flush();
    }

    protected function tearDown(): void
    {
        NotificationPreferenceService::flush();

        parent::tearDown();
    }
}
