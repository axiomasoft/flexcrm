<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

final class RegistrationVerificationMail extends Notification
{
    public function __construct(
        #[SensitiveParameter] private readonly string $url,
        private readonly string $mailer,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->mailer($this->mailer)
            ->subject('Подтвердите адрес для FlexCRM')
            ->line('Подтвердите адрес и задайте пароль в личном кабинете FlexCRM. Ссылка действует 30 минут.')
            ->action('Подтвердить адрес', $this->url);
    }
}
