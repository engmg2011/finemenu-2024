<?php

namespace Tests\Feature;

use App\Services\SmsService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** kwtSMS: the message is sent as given, and an "ERR" answer (HTTP 200) is a failure. */
class SmsServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sms' => ['medium' => 'KwtSms', 'url' => 'https://sms.test/send', 'key' => 'k', 'sender' => 'Barq']]);
    }

    public function test_sends_the_message_as_given(): void
    {
        Http::fake(['sms.test/*' => Http::response('OK:123:1:1:0')]);
        $this->assertTrue(app(SmsService::class)->configured());
        app(SmsService::class)->sendSMS('96550001001', 'Hello there');
        Http::assertSent(fn(HttpRequest $r) => $r['mobile'] === '96550001001' && $r['message'] === 'Hello there');
    }

    public function test_an_err_answer_throws(): void
    {
        Http::fake(['sms.test/*' => Http::response('ERR:003 Authentication failed')]);
        $this->expectException(\RuntimeException::class);
        app(SmsService::class)->sendSMS('96550001001', 'Hello');
    }

    public function test_not_configured_without_credentials(): void
    {
        config(['services.sms.key' => null]);
        $this->assertFalse(app(SmsService::class)->configured());
        config(['services.sms.medium' => null, 'services.twilio' => ['sid' => null, 'token' => null, 'from' => null]]);
        $this->assertFalse(app(SmsService::class)->configured());
    }
}
