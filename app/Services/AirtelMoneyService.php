<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class AirtelMoneyService
{
    private string $baseUrl;
    private string $clientId;
    private string $clientSecret;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.airtel.base_url'), '/');
        $this->clientId = (string) config('services.airtel.client_id');
        $this->clientSecret = (string) config('services.airtel.client_secret');
    }

    /**
     * Initiate an Airtel Money collection from a customer's wallet.
     *
     * The caller may provide a canonical 242XXXXXXXXX number, a +242 number,
     * or an Airtel local number accepted by the existing Msisdn helper.
     */
    public function collect(
        string $msisdn,
        float|string $amount,
        string $reference,
        ?string $transactionId = null,
    ): array {
        $transactionId ??= now()->format('ymdHis') . random_int(1000000, 9999999);
        

        $localMsisdn = $this->toLocalMsisdn($msisdn);
        $amountValue = (float) $amount;
        $airtelReference = $this->normalizeAirtelReference($reference);

        if (!is_finite($amountValue) || $amountValue <= 0) {
            throw new RuntimeException(
                'Airtel collection amount must be greater than zero.'
            );
        }

        if (floor($amountValue) !== $amountValue) {
            throw new RuntimeException(
                'Airtel collection amount must be a whole number.'
            );
        }

        $numericAmount = (int) $amountValue;


        

        $payload = [
            'reference' => $airtelReference,
            'subscriber' => [
                'country' => 'CG',
                'currency' => 'XAF',
                'msisdn' => $localMsisdn,
            ],
            'transaction' => [
                'amount' => $numericAmount,
                'country' => 'CG',
                'currency' => 'XAF',
                'id' => (string) $transactionId,
            ],
        ];

        Log::info('Airtel collection request', [
            'method' => 'POST',
            'endpoint' => $this->baseUrl . '/merchant/v1/payments/',
            'internal_reference' => $reference,
            'airtel_reference' => $airtelReference,
            'transaction_id' => (string) $transactionId,
            'payload' => $payload,
            'payload_json' => json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ),
            'authorization_not_logged' => true,
            'cookies_not_sent' => true,
        ]);



        $response = $this->request()
            ->post('/merchant/v1/payments/', $payload);

        $json = $response->json();

        Log::info('Airtel collection response', [
            'method' => 'POST',
            'endpoint' => $this->baseUrl . '/merchant/v1/payments/',
            'internal_reference' => $reference,
            'airtel_reference' => $airtelReference,
            'transaction_id' => (string) $transactionId,
            'http_status' => $response->status( ),
            'successful_http_status' => $response->successful( ),
            'provider_status' => data_get($json, 'data.transaction.status'),
            'provider_transaction_id' => data_get(
                $json,
                'data.transaction.id'
            ),
            'airtel_money_id' => data_get(
                $json,
                'data.transaction.airtel_money_id'
            ),
            'response_code' => data_get($json, 'status.response_code'),
            'result_code' => data_get($json, 'status.result_code'),
            'success' => data_get($json, 'status.success'),
            'provider_message' => data_get($json, 'status.message'),
            'response_headers' => $response->headers(),
            'response_body' => $json ?: $response->body(),
        ]);


        if ($response->failed()) {
            throw new RuntimeException(sprintf(
                'Airtel collection HTTP failure [%s]: %s',
                $response->status(),
                (string) data_get($json, 'status.message', $response->body())
            ));
        }

        if (!data_get($json, 'status.success', false)) {
            throw new RuntimeException(sprintf(
                'Airtel collection rejected [%s/%s]: %s',
                data_get($json, 'status.response_code', 'UNKNOWN'),
                data_get($json, 'status.result_code', 'UNKNOWN'),
                data_get($json, 'status.message', 'Airtel rejected the collection request.')
            ));
        }

        return array_merge($json, [
            'transaction_id' => data_get($json, 'data.transaction.id', $transactionId),
            'airtel_money_id' => data_get($json, 'data.transaction.airtel_money_id'),
        ]);
    }

    /** Check a collection initiated through merchant/v1/payments/. */
    public function collectionStatus(string $transactionId): array
    {
        $response = $this->request()->get(
            '/standard/v1/payments/' . rawurlencode($transactionId)
        );

        $json = $response->json();

        Log::info('Airtel collection status received', [
            'transaction_id' => $transactionId,
            'http_status' => $response->status(),
            'provider_status' => data_get($json, 'data.transaction.status'),
            'response_code' => data_get($json, 'status.response_code'),
            'success' => data_get($json, 'status.success'),
        ]);

        if ($response->failed()) {
            throw new RuntimeException(sprintf(
                'Airtel collection-status HTTP failure [%s]: %s',
                $response->status(),
                (string) data_get($json, 'status.message', $response->body())
            ));
        }

        return $json;
    }

    /** Initiate a merchant settlement or voucher redemption payout. */
    public function disburse(
        string $payeeMsisdn,
        float|string $amount,
        string $reference,
        string $pin,
        ?string $transactionId = null,
    ): array {
        $transactionId ??= now()->format('ymdHis') . random_int(1000000, 9999999);
        $localMsisdn = $this->toLocalMsisdn($payeeMsisdn);
        $amountValue = (float) $amount;
        $airtelReference = $this->normalizeAirtelReference($reference);

        if (!is_finite($amountValue) || $amountValue <= 0) {
            throw new RuntimeException(
                'Airtel disbursement amount must be greater than zero.'
            );
        }

        if (floor($amountValue) !== $amountValue) {
            throw new RuntimeException(
                'Airtel disbursement amount must be a whole number.'
            );
        }

        $numericAmount = (int) $amountValue;


        if ($pin === '') {
            throw new RuntimeException('Airtel disbursement PIN is required.');
        }

        $payload = [
            'payee' => [
                'msisdn' => $localMsisdn,
            ],
            'reference' => $airtelReference,
            'pin' => $pin,
            'transaction' => [
                'amount' => $numericAmount,
                'id' => (string) $transactionId,
            ],
        ];

        Log::info('Airtel disbursement request', [
            'method' => 'POST',
            'endpoint' => $this->baseUrl . '/standard/v1/disbursements/',
            'internal_reference' => $reference,
            'airtel_reference' => $airtelReference,
            'transaction_id' => (string) $transactionId,
            'payload' => [
                'payee' => [
                    'msisdn_suffix' => substr($localMsisdn, -4),
                ],
                'reference' => $airtelReference,
                'pin_present' => $pin !== '',
                'pin_not_logged' => true,
                'transaction' => [
                    'amount' => $numericAmount,
                    'id' => (string) $transactionId,
                ],
            ],
        ]);



        $response = $this->request()
            ->post('/standard/v1/disbursements/', $payload);

        $json = $response->json();

        Log::info('Airtel disbursement response received', [
            'reference' => $reference,
            'transaction_id' => $transactionId,
            'http_status' => $response->status(),
            'provider_status' => data_get($json, 'data.transaction.status'),
            'response_code' => data_get($json, 'status.response_code'),
            'result_code' => data_get($json, 'status.result_code'),
            'success' => data_get($json, 'status.success'),
            'provider_message' => data_get($json, 'status.message'),
        ]);

        if ($response->failed()) {
            throw new RuntimeException(sprintf(
                'Airtel disbursement HTTP failure [%s]: %s',
                $response->status(),
                (string) data_get($json, 'status.message', $response->body())
            ));
        }

        if (!data_get($json, 'status.success', false)) {
            throw new RuntimeException(sprintf(
                'Airtel disbursement rejected [%s/%s]: %s',
                data_get($json, 'status.response_code', 'UNKNOWN'),
                data_get($json, 'status.result_code', 'UNKNOWN'),
                data_get($json, 'status.message', 'Airtel rejected the disbursement request.')
            ));
        }

        return array_merge($json, [
            'transaction_id' => data_get($json, 'data.transaction.id', $transactionId),
            'airtel_money_id' => data_get($json, 'data.transaction.airtel_money_id'),
            'reference_id' => data_get($json, 'data.transaction.reference_id'),
        ]);
    }

    /** Check a payout initiated through standard/v1/disbursements/. */
    public function disbursementStatus(string $transactionId): array
    {
        $response = $this->request()->get(
            '/standard/v3/disbursements/' . rawurlencode($transactionId)
        );

        $json = $response->json();

        Log::info('Airtel disbursement status received', [
            'transaction_id' => $transactionId,
            'http_status' => $response->status(),
            'provider_status' => data_get($json, 'data.transaction.status'),
            'response_code' => data_get($json, 'status.response_code'),
            'success' => data_get($json, 'status.success'),
        ]);

        if ($response->failed()) {
            throw new RuntimeException(sprintf(
                'Airtel disbursement-status HTTP failure [%s]: %s',
                $response->status(),
                (string) data_get($json, 'status.message', $response->body())
            ));
        }

        return $json;
    }

    public function isSuccessful(array $response): bool
    {
        $status = strtoupper((string) data_get($response, 'data.transaction.status'));

        return in_array($status, ['TS', 'SUCCESS', 'SUCCESSFUL'], true)
            || data_get($response, 'status.success') === true;
    }

    public function isFailed(array $response): bool
    {
        $status = strtoupper((string) data_get($response, 'data.transaction.status'));

        return in_array($status, ['TF', 'FAILED', 'FAILURE', 'CANCELED', 'CANCELLED'], true)
            || data_get($response, 'status.success') === false;
    }

    private function request(): PendingRequest
    {
        $token = $this->accessToken();

        $headers = [
            'X-Country' => 'CG',
            'X-Currency' => 'XAF',
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer [REDACTED]',
        ];

        Log::info('Airtel authenticated request prepared', [
            'base_url' => $this->baseUrl,
            'headers' => $headers,
            'authorization_present' => $token !== '',
            'authorization_length' => strlen($token),
            'authorization_fingerprint' => $token !== ''
                ? substr(hash('sha256', $token), 0, 12)
                : null,
            'fresh_token_per_request' => true,
        ]);

        return Http::baseUrl($this->baseUrl)
            ->withHeaders([
                'X-Country' => 'CG',
                'X-Currency' => 'XAF',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->timeout((int) config('services.airtel.timeout', 30))
            ->withToken($token);
    }



    private function accessToken(): string
    {
        $response = Http::baseUrl($this->baseUrl)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->timeout((int) config('services.airtel.timeout', 30))
            ->post('/auth/oauth2/token', [
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'grant_type' => 'client_credentials',
            ]);

        $json = $response->json();

        if ($response->failed()) {
            Log::error('Airtel OAuth token request failed', [
                'http_status' => $response->status( ),
                'response' => $json ?: $response->body(),
                'base_url' => $this->baseUrl,
                'client_id_suffix' => $this->clientId !== ''
                    ? substr($this->clientId, -6)
                    : null,
            ]);

            throw new RuntimeException(sprintf(
                'Airtel OAuth request failed [%s]: %s',
                $response->status(),
                (string) data_get(
                    $json,
                    'status.message',
                    $response->body()
                )
            ));
        }

        $token = (string) data_get($json, 'access_token');

        Log::info('Airtel OAuth token generated', [
            'token_present' => $token !== '',
            'token_length' => strlen($token),
            'token_fingerprint' => $token !== ''
                ? substr(hash('sha256', $token), 0, 12)
                : null,
            'token_type' => data_get($json, 'token_type'),
            'expires_in' => data_get($json, 'expires_in'),
            'fresh_token_per_request' => true,
        ]);


        if ($token === '') {
            throw new RuntimeException(
                'Airtel OAuth response did not contain access_token.'
            );
        }

        Log::info('Airtel OAuth token generated', [
            'token_present' => true,
            'token_length' => strlen($token),
            'expires_in' => data_get($json, 'expires_in'),
            'token_type' => data_get($json, 'token_type'),
        ]);

        return $token;
    }


   
    private function normalizeAirtelReference(string $reference): string
    {
        $statement = trim($reference);

        // Collapse repeated whitespace into a single space.
        $statement = preg_replace('/\s+/', ' ', $statement) ?? $statement;

        // Keep the statement readable while removing control characters.
        $statement = preg_replace('/[^\P{C}\r\n\t ]/u', '', $statement) ?? $statement;

        // Airtel statements should remain within the documented length limit.
        $statement = substr($statement, 0, 64);

        if (strlen($statement) < 4) {
            throw new RuntimeException(
                'Airtel payment statement must contain at least 4 characters.'
            );
        }

        return $statement;
    }



    private function toLocalMsisdn(string $value): string
    {
        $digits = preg_replace('/\D+/', '', trim($value));

        if ($digits === null || $digits === '') {
            throw new RuntimeException(
                'Airtel Congo-Brazzaville MSISDN is required.'
            );
        }

        /*
         * Accepted inputs:
         * 242050352911  -> canonical Congo format
         * +242050352911 -> punctuation is removed above
         * 050352911     -> Airtel local format
         */
        if (str_starts_with($digits, '242')) {
            $local = substr($digits, 3);
        } elseif (strlen($digits) === 9 && str_starts_with($digits, '0')) {
            $local = $digits;
        } else {
            throw new RuntimeException(
                'Invalid Congo-Brazzaville MSISDN. Expected 242XXXXXXXXX or 0XXXXXXXX.'
            );
        }

        if (strlen($local) !== 9 || !str_starts_with($local, '0')) {
            throw new RuntimeException(
                'Invalid Airtel Congo-Brazzaville local MSISDN. Expected 0XXXXXXXX.'
            );
        }

        return $local;
    }

}
