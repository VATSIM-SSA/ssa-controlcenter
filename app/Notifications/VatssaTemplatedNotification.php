<?php

namespace App\Notifications;

use App\Mail\MentorNoticeMail;
use App\Mail\TrainingMail;
use App\Models\Training;
use App\Models\User;
use App\Services\VatssaMessageTemplates;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;

/**
 * VATSSA: one templated training email. Sent through upstream's TrainingMail, so it
 * looks like every other training email; the text comes from the Email templates page.
 */
class VatssaTemplatedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, string>  $vars
     * @param  array{0: string, 1: string}|null  $button  [url, label], shown under the text of a student email
     */
    public function __construct(public Training $training, public string $key, public array $vars, public bool $bccNewRequestStaff = false, public ?array $button = null) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): Mailable
    {
        $rendered = app(VatssaMessageTemplates::class)->render($this->key, $this->vars);

        // To a mentor: upstream's mentor notice ("Hello,"), with a link to the training.
        if (! $notifiable->is($this->training->user)) {
            return (new MentorNoticeMail($rendered['subject'], $rendered['lines'], route('training.show', $this->training->id), 'Open the training'))
                ->to($notifiable->workNotificationEmail ?? $notifiable->email, $notifiable->name); // staff: their work email when set, as upstream
        }

        // The area's own extra text (Email templates page, Extra text per area), as upstream adds it.
        $field = VatssaMessageTemplates::AREA_TEXT[$this->key] ?? null;
        $extra = $field ? trim((string) $this->training->area?->{$field}) : '';
        if ($extra !== '') {
            array_push($rendered['lines'], ...array_values(array_filter(array_map('trim', preg_split("/\R\s*\R/", $extra)), fn ($l) => $l !== '')));
        }

        $mail = (new TrainingMail($rendered['subject'], $this->training, $rendered['lines'], $this->training->area?->contact, $this->button[0] ?? null, $this->button[1] ?? null))
            ->to($this->training->user->personalNotificationEmail, $this->training->user->name);

        if ($this->bccNewRequestStaff) {
            $bcc = User::allWithPermission('training.notifications.receive', $this->training->area)->where('setting_notify_newreq', true);
            $mail->bcc($bcc->pluck('workNotificationEmail'));
        }

        return $mail;
    }

    public function toArray($notifiable): array
    {
        return ['training_id' => $this->training->id, 'template' => $this->key];
    }
}
