<?php

namespace App\Http\Controllers;

use App\Actions\Invitations\AcceptInvitation;
use App\Actions\Invitations\FindInvitationByToken;
use App\Enums\InvitationStatus;
use App\Exceptions\InvalidInvitation;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The invitation landing page and the accept endpoint (milestone-3-plan §4.4).
 * Plain controllers, not Livewire, so the bearer token never sits in a
 * component snapshot. Responses set Referrer-Policy: no-referrer.
 */
class InvitationController extends Controller
{
    public function show(Request $request, string $token, FindInvitationByToken $finder): Response
    {
        $invitation = $finder->find($token);
        $state = $this->state($invitation, $request->user());

        // The person who accepted it just needs their workspace.
        if ($state === 'accepted' && $request->user() !== null && $invitation?->accepted_by === $request->user()->id) {
            return redirect()->route('dashboard');
        }

        if ($state === 'login') {
            // Bring an existing user back here after they log in. (Not for
            // 'register': registering through the invitation already joins.)
            $request->session()->put('url.intended', route('invitations.show', $token));
        }

        return response()
            ->view('invitations.show', [
                'state' => $state,
                'token' => $token,
                'workspaceName' => $invitation?->workspace?->name,
                'inviterName' => $invitation?->inviter?->name,
                'role' => $invitation?->role,
                'expiresAt' => $invitation?->expires_at,
                'maskedEmail' => $invitation ? self::maskEmail($invitation->email) : null,
            ])
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function accept(Request $request, string $token, AcceptInvitation $acceptInvitation): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $workspace = $acceptInvitation->handle($user, $token);
        } catch (InvalidInvitation) {
            // Show the page again; it explains the current state.
            return redirect()->route('invitations.show', $token)->withHeaders(['Referrer-Policy' => 'no-referrer']);
        }

        return redirect()->route('dashboard')
            ->with('status', __('Welcome to :workspace!', ['workspace' => $workspace->name]));
    }

    /**
     * What the page should show. Unknown/malformed tokens get one generic state.
     */
    private function state(?WorkspaceInvitation $invitation, ?User $user): string
    {
        if ($invitation === null || $invitation->workspace === null || $invitation->workspace->trashed()) {
            return 'invalid';
        }

        return match ($invitation->status()) {
            InvitationStatus::Accepted => 'accepted',
            InvitationStatus::Revoked => 'revoked',
            InvitationStatus::Expired => 'expired',
            InvitationStatus::Pending => match (true) {
                $user === null => User::query()->where('email', $invitation->email)->exists() ? 'login' : 'register',
                WorkspaceInvitation::normalizeEmail($user->email) !== $invitation->email => 'mismatch',
                ! $user->hasVerifiedEmail() => 'unverified',
                default => 'ready',
            },
        };
    }

    /**
     * j***@example.com — enough to recognise, not enough to harvest.
     */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return Str::substr($local, 0, 1).'***@'.$domain;
    }
}
