<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use FancyAuditLog\Actor;
use FancyAuditLog\AuditReadDenied;
use FancyAuditLog\AuditReadPolicy;
use FancyAuditLog\Laravel\AuditLog;
use FancyAuditLog\Subject;
use FancyAuditLog\TenantResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** A consumer's own authentication, tenant resolution, read policy and business transaction. */
final class LabAuditLogProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app['config']->set('fancy-audit-log.listeners.auth', true);
        $this->app->bind(TenantResolver::class, static fn () => new class implements TenantResolver
        {
            public function resolve(): ?string
            {
                $email = Auth::user()?->email ?? request()->input('email');

                return match ($email) {
                    'alice.audit@example.test' => 'tenant-a',
                    'bob.audit@example.test' => 'tenant-b',
                    default => null,
                };
            }
        });
    }

    public function boot(): void
    {
        Route::middleware('web')->get('/__lab/audit-log', static fn () => response((string) User::query()->where('email', 'alice.audit@example.test')->value('name')));
        Route::middleware(['web', 'auth'])->group(function (): void {
            Route::post('/__lab/audit-log/business', static function (Request $request) {
                return DB::transaction(static function () use ($request) {
                    $tenant = app(TenantResolver::class)->resolve();
                    $row = DB::table('lab_invoices')->where('tenant', $tenant)->where('user_id', $request->user()->id)->first();
                    abort_unless($row !== null, 404);
                    DB::table('lab_invoices')->where('id', $row->id)->update(['status' => 'approved']);
                    $entry = AuditLog::audit('invoice.approved', Subject::of('invoice', $row->id), ['status' => 'approved']);

                    return response()->json(['entry' => $entry, 'invoice' => DB::table('lab_invoices')->find($row->id)], 201);
                });
            });
            Route::get('/__lab/audit-log/unbound/{tenant}', static function (string $tenant) {
                try {
                    return response()->json(AuditLog::forTenant($tenant)->page());
                } catch (AuditReadDenied) {
                    return response()->json(['error' => 'audit read denied'], 403);
                }
            });
            Route::get('/__lab/audit-log/events/{tenant}', function (string $tenant) {
                $this->app->bind(AuditReadPolicy::class, static fn () => new class implements AuditReadPolicy
                {
                    public function canReadTenant(Actor $reader, string $tenant): bool
                    {
                        return $reader->isPerson() && $reader->id === (string) Auth::id()
                            && app(TenantResolver::class)->resolve() === $tenant;
                    }

                    public function canReadAcrossTenants(Actor $reader): bool
                    {
                        return false;
                    }
                });
                try {
                    return response()->json(AuditLog::forTenant($tenant)->page());
                } catch (AuditReadDenied) {
                    return response()->json(['error' => 'audit read denied'], 403);
                }
            });
        });
    }
}
