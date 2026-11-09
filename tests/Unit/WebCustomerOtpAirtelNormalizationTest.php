<?php

namespace Tests\Unit;

use App\Services\WebCustomerAuth\Delivery\MtnWebOtpDelivery;
use App\Services\WebCustomerAuth\Delivery\WebOtpDeliveryUnavailable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Tests\TestCase;

class WebCustomerOtpAirtelNormalizationTest extends TestCase
{
    public function test_congo_mobile_prefixes_are_sent_in_digits_only_international_format(): void
    {
        config([
            'web_customer_auth.otp.mtn.url' => 'https://sms-test.invalid/send',
            'web_customer_auth.otp.mtn.token' => 'unit-test-token',
        ]);

        $history = [];
        $mock = new MockHandler([
            new Response(202, [], '{"accepted":true}'),
            new Response(202, [], '{"accepted":true}'),
            new Response(202, [], '{"accepted":true}'),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $delivery = new MtnWebOtpDelivery(new Client(['handler' => $stack]));

        $cases = [
            '041234567' => '242041234567',
            '051234567' => '242051234567',
            '061234567' => '242061234567',
        ];

        foreach ($cases as $input => $expected) {
            $delivery->send($input, '123456', 'enroll');
        }

        $this->assertCount(3, $history);

        foreach (array_values($cases) as $index => $expected) {
            $payload = json_decode(
                (string) $history[$index]['request']->getBody(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $this->assertSame($expected, $payload['receivers']);
            $this->assertSame('MamboPay', $payload['sender']);
            $this->assertStringContainsString('123456', $payload['msg']);
            $this->assertSame(
                'Token unit-test-token',
                $history[$index]['request']->getHeaderLine('Authorization')
            );
        }
    }

    public function test_invalid_prefix_is_rejected_before_http_request(): void
    {
        config([
            'web_customer_auth.otp.mtn.url' => 'https://sms-test.invalid/send',
            'web_customer_auth.otp.mtn.token' => 'unit-test-token',
        ]);

        $history = [];
        $stack = HandlerStack::create(new MockHandler());
        $stack->push(Middleware::history($history));

        $delivery = new MtnWebOtpDelivery(new Client(['handler' => $stack]));

        try {
            $delivery->send('071234567', '123456', 'enroll');
            $this->fail('Invalid MSISDN should be rejected.');
        } catch (WebOtpDeliveryUnavailable $exception) {
            $this->assertCount(0, $history);
        }
    }

    public function test_provider_rejection_is_not_treated_as_success(): void
    {
        config([
            'web_customer_auth.otp.mtn.url' => 'https://sms-test.invalid/send',
            'web_customer_auth.otp.mtn.token' => 'unit-test-token',
        ]);

        $stack = HandlerStack::create(new MockHandler([
            new Response(400, [], '{"accepted":false}'),
        ]));

        $delivery = new MtnWebOtpDelivery(new Client(['handler' => $stack]));

        $this->expectException(WebOtpDeliveryUnavailable::class);
        $delivery->send('041234567', '123456', 'enroll');
    }
}
