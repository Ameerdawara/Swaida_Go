<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** رسالة رمز إعادة تعيين كلمة المرور (6 أرقام). */
class PasswordResetCode extends Notification
{
    public function __construct(
        private string $code,
        private int $minutes,
    ) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('رمز إعادة تعيين كلمة المرور')
            ->greeting('مرحباً')
            ->line('رمز إعادة تعيين كلمة المرور الخاص بك:')
            ->line("**{$this->code}**")
            ->line("الرمز صالح لمدة {$this->minutes} دقيقة ويُستخدم مرة واحدة. لا تشاركه مع أحد.")
            ->line('إن لم تطلب إعادة التعيين فتجاهل هذه الرسالة، فكلمة مرورك لم تتغيّر.');
    }
}
