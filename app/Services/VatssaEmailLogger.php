<?php

namespace App\Services;

use anlutro\LaravelSettings\Facade;
use App\Models\Training;
use App\Models\User;
use App\Models\VatssaEmailLog;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * VATSSA: every email CC sends is logged, and gets a Reply-To.
 *
 * A notification's mail is sent between NotificationSending and NotificationSent, so
 * the notification is remembered for the MessageSent in between: that is how a mail
 * finds its training. Content is kept only for training emails to the student;
 * staff, mentor, feedback and inactivity emails keep their subject only.
 */
class VatssaEmailLogger
{
    /** @var array{notification: object, notifiable: mixed}|null */
    private static ?array $current = null;

    public static function sending(NotificationSending $event): void
    {
        if ($event->channel === 'mail') {
            self::$current = ['notification' => $event->notification, 'notifiable' => $event->notifiable];
        }
    }

    public static function sent(NotificationSent $event): void
    {
        if ($event->channel === 'mail') {
            self::$current = null;
        }
    }

    public static function replyTo(MessageSending $event): void
    {
        $message = $event->message;
        if (! $message instanceof Email || $message->getReplyTo() !== []) {
            return;
        }

        $training = self::matches($message) ? self::training() : null;
        $address = $training?->area?->contact ?: (Facade::get('vatssaReplyTo') ?: config('vatssa.reply_to_default'));
        if ($address && filter_var($address, FILTER_VALIDATE_EMAIL)) {
            $message->replyTo(new Address($address));
        }
    }

    public static function log(MessageSent $event): void
    {
        $email = $event->sent->getOriginalMessage();
        if (! $email instanceof Email) {
            return;
        }

        $matches = self::matches($email);
        $training = $matches ? self::training() : null;
        $notifiable = $matches ? (self::$current['notifiable'] ?? null) : null;
        $user = $notifiable instanceof User ? $notifiable : null;
        $isStudentTrainingMail = $training && $user && (int) $user->id === (int) $training->user_id;

        try {
            VatssaEmailLog::create([
                'user_id' => $user?->id,
                'training_id' => $training?->id,
                'to_address' => mb_substr(implode(', ', array_map(fn (Address $a) => $a->getAddress(), $email->getTo())), 0, 255),
                'subject' => mb_substr((string) $email->getSubject(), 0, 255),
                'body' => $isStudentTrainingMail ? self::text($email) : null,
                'source' => $matches && self::$current ? get_class(self::$current['notification']) : null,
                'category' => $isStudentTrainingMail ? 'training' : 'other',
                'sent_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        // One notification, one mail: never let it describe the next one.
        self::$current = null;
    }

    /**
     * The remembered notification belongs to this message only if it went to that member.
     * A send that failed before NotificationSent leaves the context behind; this stops a
     * later, unrelated mail from being filed under that member and training.
     */
    private static function matches(Email $email): bool
    {
        $notifiable = self::$current['notifiable'] ?? null;
        if (! $notifiable instanceof User) {
            return false;
        }

        $to = array_map(fn (Address $a) => strtolower($a->getAddress()), $email->getTo());
        $mine = array_filter(array_map(fn ($a) => is_string($a) ? strtolower($a) : null, [
            $notifiable->email, $notifiable->personalNotificationEmail ?? null, $notifiable->workNotificationEmail ?? null,
        ]));

        return array_intersect($to, $mine) !== [];
    }

    private static function training(): ?Training
    {
        $notification = self::$current['notification'] ?? null;
        if (! $notification) {
            return null;
        }

        foreach (['training', 'subjectTraining'] as $property) {
            try {
                $reflection = new \ReflectionProperty($notification, $property);
                $value = $reflection->getValue($notification);
                if ($value instanceof Training) {
                    return $value;
                }
            } catch (\ReflectionException) {
            }
        }

        return null;
    }

    private static function text(Email $email): string
    {
        $text = $email->getTextBody();
        if (! is_string($text) || trim($text) === '') {
            $text = html_entity_decode(strip_tags((string) $email->getHtmlBody()));
        }

        return mb_substr(trim(preg_replace("/\n{3,}/", "\n\n", $text)), 0, 60000);
    }
}
