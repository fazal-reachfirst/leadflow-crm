<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to both parties after an ownership transfer (milestone-3-plan §5.2).
 * Sent synchronously after commit; it contains no secrets.
 */
class OwnershipTransferredNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $workspaceName,
        public readonly bool $isNewOwner,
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
        $mail = (new MailMessage)->subject(__('Ownership of :workspace has changed', ['workspace' => $this->workspaceName]));

        return $this->isNewOwner
            ? $mail->line(__('You are now an Owner of :workspace on LeadFlow CRM.', ['workspace' => $this->workspaceName]))
                ->line(__('Owners can manage the team, edit workspace settings and transfer ownership.'))
                ->action(__('Open LeadFlow'), route('dashboard'))
            : $mail->line(__('Ownership of :workspace on LeadFlow CRM has been transferred to another member.', ['workspace' => $this->workspaceName]))
                ->line(__('If you did not expect this, contact the workspace Owner or support.'));
    }
}
