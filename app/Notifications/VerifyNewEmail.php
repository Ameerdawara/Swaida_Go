<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * رسالة تأكيد البريد الجديد — تُرسل إلى البريد الجديد نفسه (Notification::route('mail', ...)).
 * الرابط موقَّع وصالح 60 دقيقة.
 */
class VerifyNewEmail extends Notification
{
    public function __construct(
        private int $userId,
        private string $newEmail,
    ) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $url = URL::temporarySignedRoute(
            'email.change.verify',
            now()->addMinutes(60),
            ['id' => $this->userId, 'hash' => sha1($this->newEmail)]
        );

        return (new MailMessage)
            ->subject('تأكيد البريد الإلكتروني الجديد')
            ->greeting('مرحباً')
            ->line('طلبتَ تغيير البريد الإلكتروني لحسابك إلى هذا العنوان.')
            ->line('اضغط الزر أدناه لتأكيد التغيير. بعد التأكيد سجّل الدخول بالبريد الجديد.')
            ->action('تأكيد البريد الجديد', $url)
            ->line('الرابط صالح لمدة 60 دقيقة. إن لم تطلب هذا التغيير فتجاهل هذه الرسالة ولن يتغيّر شيء.');
    }
}
