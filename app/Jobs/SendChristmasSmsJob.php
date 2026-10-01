<?php

namespace App\Jobs;

use App\Models\Customer;
use GuzzleHttp\Client;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendChristmasSmsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 0; // no timeout for bulk SMS
    public $tries = 1;

    public function handle()
    {
        $client = new Client();

        $headers = [
            'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
            'Content-Type'  => 'application/json',
        ];

        $sms_message = 'Vous êtes déjà 3000 à nous faire confiance. MAMBOPAY vous remercie et vous souhaite un joyeux Noël et une bonne année 2026. Continuez à payer et offrir via MAMBOPAY et tentez de gagner un bon d’achat !';

        /**
         * Get UNIQUE, VALID MSISDNs starting with 242
         */
        Customer::where('msisdn', 'like', '242%')
            ->where('status', 'active')
            ->select('msisdn')
            ->distinct()              // ✅ ENSURE UNIQUE NUMBERS
            ->chunk(100, function ($customers) use ($client, $headers, $sms_message) {

                foreach ($customers as $customer) {

                    // Sanitize MSISDN (same as your working logic)
                    $msisdn = preg_replace('/\D/', '', $customer->msisdn);

                    if (empty($msisdn) || !str_starts_with($msisdn, '242')) {
                        Log::warning('Invalid MSISDN skipped', ['msisdn' => $customer->msisdn]);
                        continue;
                    }

                    $body = [
                        'msg'       => $sms_message,
                        'sender'    => 'MamboPay',
                        'receivers' => $msisdn,
                    ];

                    try {
                        $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                            'headers' => $headers,
                            'json'    => $body,
                            'verify'  => false,
                        ]);

                        Log::info('Christmas SMS sent', [
                            'msisdn'   => $msisdn,
                            'response' => (string) $response->getBody(),
                        ]);

                    } catch (\Exception $e) {
                        Log::error('Christmas SMS failed', [
                            'msisdn' => $msisdn,
                            'error'  => $e->getMessage(),
                        ]);
                    }

                    // Small delay to avoid gateway throttling
                    usleep(200000); // 0.2 sec
                }
            });
    }
}
