<?php

namespace App\Modules\Integrations;

/** The only driver for the first release: records an integration log row, sends nothing. */
class LogSmsDriver implements SmsDriver
{
    public function send(string $to, string $message): bool
    {
        IntegrationLog::record('sms', 'log', 'sms.send', true, 'Not sent (log driver) to ***'.substr(preg_replace('/\D/', '', $to), -3).', '.mb_strlen($message).' chars');

        return true;
    }
}
