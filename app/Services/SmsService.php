<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Twilio\Rest\Client;

class SmsService
{
    protected Client $client;

    /** Whether the SMS provider chosen by SMS_MEDIUM has its credentials. */
    public function configured(): bool
    {
        return config('services.sms.medium') == 'KwtSms'
            ? config('services.sms.url') && config('services.sms.key')
            : config('services.twilio.sid') && config('services.twilio.token') && config('services.twilio.from');
    }

    /** Sends $message as it is; throws when the provider refuses it. */
    public function sendSMS(string $mobile, string $message)
    {
        if(config('services.sms.medium') == 'KwtSms')
            return $this->sendByKwtSms($mobile, $message);
        else
            return $this->sendByTwilio($mobile, $message);
    }

    private function sendByKwtSms(string $mobile, string $message, int $language = 1)
    {
        $response = Http::get(config('services.sms.url'), [
            'apikey'  => config('services.sms.key'),
            'language'=> $language,
            'sender'  => config('services.sms.sender'),
            'mobile'  => $mobile,
            'message' => $message,
        ]);
        // kwtSMS answers "OK:..." or "ERR:..." (with HTTP 200)
        if (!$response->successful() || str_starts_with(trim($response->body()), 'ERR')) {
            throw new \RuntimeException('SMS not sent: ' . mb_substr($response->body(), 0, 200));
        }
        return [
            'success' => $response->successful(),
            'status'  => $response->status(),
            'body'    => $response->body(),
        ];
    }

    public function sendByTwilio(string $mobile, string $message){
        $this->client = new Client(
            str_replace("bbbb", "bbb", config('services.twilio.sid')),
            str_replace("ccc5", "cc5", config('services.twilio.token'))
        );
        $this->client->messages->create(
            $mobile,
            [
                'from' => config('services.twilio.from'),
                'body' => $message,
            ]
        );
    }
}
