<?php

namespace App\Modules\Integrations;

/** SMS behind an interface (decision 1 of the open questions: no provider yet). Drivers are picked by `rms.sms_driver`. */
interface SmsDriver
{
    /** Returns true when the message was accepted. Never logs the message body or number in full. */
    public function send(string $to, string $message): bool;
}
