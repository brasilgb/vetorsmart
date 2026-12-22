<?php

namespace App\Support;

/**
 * Whether the platform really delivers e-mail: the default mailer is SMTP and has a host. With "log" or "array" the
 * messages are only recorded, so optional messages (such as the welcome e-mail) are not sent at all.
 */
final class OutgoingMail
{
    public static function smtpActive(): bool
    {
        return config('mail.default') === 'smtp' && filled(config('mail.mailers.smtp.host'));
    }
}
