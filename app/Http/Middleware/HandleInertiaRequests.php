<?php

namespace App\Http\Middleware;

use App\Lab\Attention\OwnerAttention;
use App\Lab\Navigation\LabMenu;
use App\Lab\Navigation\PageGuide;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            // Lazy: on the lab the actor is resolved by ActAsTheLabOwner, a ROUTE
            // middleware that runs after this one, so read the user at render.
            'auth' => fn (): array => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                ] : null,
            ],
            // The lab's one menu (App\Lab\Navigation\LabMenu), drawn by the one
            // layout. Lazy: the owner and a page's lab are known only once the
            // route has run.
            'labMenu' => fn (): array => LabMenu::present($request),
            // "Needs you?" at the top of every page, from real state
            // (App\Lab\Attention\OwnerAttention), and the page's own "What this
            // page is" paragraph (App\Lab\Navigation\PageGuide).
            'needsYou' => fn (): array => app(OwnerAttention::class)->present(),
            'pageGuide' => fn (): array => PageGuide::present($request),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
