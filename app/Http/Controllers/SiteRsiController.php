<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteRsi;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Viewing never launches paid work. Mutations use the lab's existing CSRF policy. */
final class SiteRsiController extends Controller
{
    public function show(string $id, SiteRsi $rsi): Response
    {
        return Inertia::render('SiteRsi', ['session' => $this->read($id, $rsi)]);
    }

    public function state(string $id, SiteRsi $rsi): JsonResponse
    {
        return response()->json(['session' => $this->read($id, $rsi)]);
    }

    public function stop(string $id, SiteRsi $rsi): JsonResponse
    {
        $this->read($id, $rsi);

        return response()->json(['session' => $rsi->halt($id)]);
    }

    private function read(string $id, SiteRsi $rsi): array
    {
        try {
            return $rsi->find($id);
        } catch (SiteRefused $error) {
            abort_if($error->reason === 'rsi_session_missing', 404);
            throw $error;
        }
    }
}
