<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\WorkRequestValidationDelegate;
use App\Services\WorkRequestValidationDelegateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class WorkRequestValidationDelegateController extends Controller
{
    public function store(
        Request $request,
        WorkRequestValidationDelegateService $delegates,
    ): RedirectResponse {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $delegates->grant(
            $request->user(),
            (int) $data['user_id'],
            $data['notes'] ?? null,
        );

        return redirect()->back()->with('success', 'Alternate validator designated for your office.');
    }

    public function destroy(
        Request $request,
        WorkRequestValidationDelegate $delegate,
        WorkRequestValidationDelegateService $delegates,
    ): RedirectResponse {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:120'],
        ]);

        $delegates->revoke(
            $request->user(),
            $delegate,
            $data['reason'] ?? null,
        );

        return redirect()->back()->with('success', 'Alternate validator designation revoked.');
    }
}
