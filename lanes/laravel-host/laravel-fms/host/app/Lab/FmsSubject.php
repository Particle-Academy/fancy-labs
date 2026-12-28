<?php

declare(strict_types=1);

namespace App\Lab;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** A fixture subject adapter, deliberately not a test of sign-in or CSRF. */
final class FmsSubject
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = (string) config('lab-fms.nonce');
        abort_unless($nonce !== '' && hash_equals($nonce, (string) $request->header('X-Lab-Fms-Nonce')), 403);
        $subject = (string) $request->route('subject');
        abort_unless(in_array($subject, ['one', 'two'], true), 404);
        $user = User::query()->where('email', $subject.'@example.test')->firstOrFail();
        Auth::setUser($user);
        $request->setUserResolver(static fn () => $user);
        $request->attributes->set('fms_subject', $subject);
        $request->attributes->set('fms_observe', true);
        try {
            return $next($request);
        } finally {
            $request->attributes->set('fms_observe', false);
            Auth::forgetUser();
        }
    }
}
