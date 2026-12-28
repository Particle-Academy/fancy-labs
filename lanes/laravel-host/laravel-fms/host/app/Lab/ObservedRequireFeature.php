<?php

declare(strict_types=1);

namespace App\Lab;

use Closure;
use Illuminate\Http\Request;
use ParticleAcademy\Fms\Http\Middleware\RequireFeature;
use Symfony\Component\HttpFoundation\Response;

final class ObservedRequireFeature extends RequireFeature
{
    public function handle(Request $request, Closure $next, string ...$features): Response
    {
        $response = parent::handle($request, $next, ...$features);
        FmsTrace::returned(RequireFeature::class, __FUNCTION__, implode(',', $features), ['status' => $response->getStatusCode()]);

        return $response;
    }
}
