<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\AccountEvent;
use App\Services\Account\AccountActivity;
use App\Services\Billing\PlanNotEnded;
use App\Services\Billing\SubscriptionService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Manages profile settings screens and profile updates.
 */
class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile settings.
     */
    public function update(ProfileUpdateRequest $request, AccountActivity $activity): RedirectResponse
    {
        $request->user()->fill($request->validated());
        $changed = array_keys(array_intersect_key($request->user()->getDirty(), ['name' => true, 'email' => true]));

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        if ($changed !== []) {
            $activity->record($request->user(), AccountEvent::PROFILE_UPDATED, ['changed' => $changed]);
        }

        return to_route('settings.profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request, SubscriptionService $plans): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        // Before signing out, so that they can read why it did not work.
        try {
            $plans->endAllFor($user);
        } catch (PlanNotEnded $e) {
            throw ValidationException::withMessages(['password' => $e->getMessage()]);
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
