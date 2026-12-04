<?php

namespace App\Notifications;

use App\Enums\WorkspaceRole;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The invitation email (milestone-3-plan §4.7). The link carries a bearer
 * token; it appears only in this email.
 */
class WorkspaceInvitationNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $workspaceName,
        public readonly string $inviterName,
        public readonly WorkspaceRole $role,
        public readonly string $url,
        public readonly DateTimeInterface $expiresAt,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('You\'re invited to join :workspace on LeadFlow CRM', ['workspace' => $this->workspaceName]))
            ->line(__(':inviter has invited you to join :workspace as :role.', [
                'inviter' => $this->inviterName,
                'workspace' => $this->workspaceName,
                'role' => $this->role === WorkspaceRole::Admin ? __('an Admin') : __('a Member'),
            ]))
            ->action(__('Accept invitation'), $this->url)
            ->line(__('This invitation expires on :date.', ['date' => $this->expiresAt->format('M j, Y')]))
            ->line(__('If you weren\'t expecting this, you can ignore this email.'));
    }
}
