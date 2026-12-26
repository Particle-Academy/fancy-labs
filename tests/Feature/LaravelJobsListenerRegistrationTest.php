<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Providers\JobsBindingsProvider;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** The host's explicit wiring must coexist with Laravel's discovered Class@handle listener. */
final class LaravelJobsListenerRegistrationTest extends TestCase
{
    private const EVENT = 'ParticleAcademy\\LaravelJobs\\Events\\ApplicationSubmitted';

    private const LISTENER = 'App\\Listeners\\NotifyEmployerOfApplication';

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('lanes/laravel-jobs/host/app/Http/Controllers/ResumeDownloadController.php');
        require_once base_path('lanes/laravel-jobs/host/app/Providers/JobsBindingsProvider.php');
        Event::forget(self::EVENT);
    }

    public function test_an_already_discovered_listener_is_not_registered_a_second_time(): void
    {
        Event::listen(self::EVENT, self::LISTENER.'@handle');

        (new JobsBindingsProvider($this->app))->boot();

        $this->assertSame([self::LISTENER.'@handle'], Event::getRawListeners()[self::EVENT]);
    }

    public function test_explicit_registration_is_idempotent(): void
    {
        $provider = new JobsBindingsProvider($this->app);
        $provider->boot();
        $provider->boot();

        $this->assertSame([self::LISTENER], Event::getRawListeners()[self::EVENT]);
    }

    public function test_the_listener_is_registered_when_discovery_did_not_find_it(): void
    {
        (new JobsBindingsProvider($this->app))->boot();

        $this->assertSame([self::LISTENER], Event::getRawListeners()[self::EVENT]);
    }
}
