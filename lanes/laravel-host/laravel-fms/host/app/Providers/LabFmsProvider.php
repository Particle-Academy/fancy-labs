<?php

declare(strict_types=1);

namespace App\Providers;

use App\Lab\FmsSubject;
use App\Lab\ObservedFeatureManager;
use App\Lab\ObservedRequireFeature;
use App\Models\User;
use Composer\InstalledVersions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use ParticleAcademy\Fms\Contracts\FeatureManagerInterface;
use ParticleAcademy\Fms\Services\FmsFeatureGroupRegistry;
use ParticleAcademy\Fms\Services\FmsFeatureRegistry;

final class LabFmsProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FeatureManagerInterface::class, static fn ($app) => new ObservedFeatureManager(
            $app->make(FmsFeatureRegistry::class), $app->make(FmsFeatureGroupRegistry::class)));
    }

    public function boot(): void
    {
        config(['fms.features' => [], 'fms.groups' => []]);
        $registry = $this->app->make(FmsFeatureRegistry::class);
        $registry->register('reports', ['type' => 'boolean', 'enabled' => static fn ($user): bool => $user?->email === 'one@example.test']);
        $registry->register('internal-flag', ['type' => 'boolean', 'enabled' => true]);
        $registry->register('exports', ['type' => 'resource', 'enabled' => true, 'limit' => 3,
            'usage' => static fn ($user): int => (int) DB::table('lab_fms_usage')->where('user_id', $user?->id)->value('used')]);
        Route::get('/__fms/visible', static fn () => response()->json(['fixture' => 'fms-owned-database', 'subjects' => User::query()->whereIn('email', ['one@example.test', 'two@example.test'])->count(),
            'name' => 'particle-academy/laravel-fms', 'installed' => InstalledVersions::isInstalled('particle-academy/laravel-fms'),
            'version' => InstalledVersions::getPrettyVersion('particle-academy/laravel-fms')]));
        Route::middleware(FmsSubject::class)->prefix('/__fms/{subject}')->group(static function (): void {
            Route::get('/reports', static fn (Request $request) => response()->json(['subject' => $request->attributes->get('fms_subject'), 'reports' => ['example-report']]))
                ->middleware(ObservedRequireFeature::class.':reports');
            Route::get('/quota', static fn (Request $request) => response()->json(self::quota($request)));
            Route::post('/consume', static function (Request $request) {
                $quota = self::quota($request);
                if (! $quota['can_consume']) {
                    return response()->json($quota, 403);
                }
                // This consumer's serial write is intentionally not an atomic Fms::tryIncrement claim.
                DB::table('lab_fms_usage')->where('user_id', $request->user()->id)->increment('used');

                return response()->json(['subject' => $quota['subject'], 'used' => (int) DB::table('lab_fms_usage')->where('user_id', $request->user()->id)->value('used')]);
            });
            Route::get('/usage', static function () {
                $usage = [];
                foreach (['one', 'two'] as $subject) {
                    $usage[$subject] = (int) DB::table('lab_fms_usage')->join('users', 'users.id', '=', 'lab_fms_usage.user_id')->where('users.email', $subject.'@example.test')->value('used');
                }

                return response()->json($usage);
            });
        });
    }

    private static function quota(Request $request): array
    {
        $manager = app(FeatureManagerInterface::class);

        return ['subject' => $request->attributes->get('fms_subject'), 'remaining' => $manager->remaining('exports', $request->user()),
            'can_access' => $manager->canAccess('exports', $request->user()), 'is_entitled' => $manager->isEntitled('exports', $request->user()),
            'can_consume' => $manager->canConsume('exports', $request->user())];
    }
}
