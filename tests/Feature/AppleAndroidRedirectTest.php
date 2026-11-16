<?php
// tests/Feature/AppleAndroidRedirectTest.php

namespace Tests\Feature;

use App\Contracts\ErrorTrackerInterface;
use App\Services\LogErrorTracker;
use Tests\TestCase;

class AppleAndroidRedirectTest extends TestCase
{
    private const ANDROID_UA = 'Mozilla/5.0 (Linux; Android 14) Chrome/120 Mobile';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(ErrorTrackerInterface::class, LogErrorTracker::class);
        config([
            'services.apple.android_package_id' => 'com.puck.recruiter',
            'services.apple.android_scheme' => 'com.drafthouselabs.puckrecruiter-service',
            'services.apple.evaluator_training_android_scheme' => 'com.puck.recruiter.evaluatortraining',
        ]);
    }

    private function redirectFor(string $state): string
    {
        return $this->withHeader('User-Agent', self::ANDROID_UA)
            ->post('/api/v4/auth/apple/redirect', ['code' => 'abc', 'state' => $state])
            ->assertStatus(307)
            ->headers->get('Location');
    }

    public function test_main_app_state_redirects_to_main_android_app(): void
    {
        $location = $this->redirectFor('xyz');

        $this->assertStringContainsString('package=com.puck.recruiter;scheme=com.drafthouselabs.puckrecruiter-service;end', $location);
    }

    public function test_evaluator_training_state_redirects_to_training_android_app(): void
    {
        $location = $this->redirectFor('evaluatortraining-android-123');

        $this->assertStringContainsString('package=com.puck.recruiter.evaluatortraining;scheme=com.puck.recruiter.evaluatortraining;end', $location);
        $this->assertStringContainsString('code=abc', $location);
    }
}
