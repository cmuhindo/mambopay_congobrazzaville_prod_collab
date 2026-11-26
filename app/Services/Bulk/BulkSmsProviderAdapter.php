<?php

namespace App\Services\Bulk;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class BulkSmsProviderAdapter
{
    private const ENDPOINT = 'https://sms.mtncongo.net/api/sms/';

    /**
     * Submit one bulk notification.
     *
     * An explicit provider rejection is safe to classify as rejected.
     * A timeout, connection error, malformed response, or missing provider
     * message ID is ambiguous and must never trigger an automatic resend.
     *
     * @return array{
     *   outcome: string,
     *   provider_message_id: ?string,
     *   error: ?string
     * }
     */
    public function send(string $msisdn, string $message, string $reference): array
    {
        $token = (string) config('services.mtn_bulk_sms.token', '');

        if ($token === '') {
            return [
                'outcome' => 'rejected',
                'provider_message_id' => null,
                'error' => 'Bulk SMS provider token is not configured.',
            ];
        }

        // The provider expects the Congo country code without a leading plus.
        $receiver = preg_replace('/[\s().-]+/', '', trim($msisdn));
        if (is_string($receiver) && str_starts_with($receiver, '+')) {
            $receiver = substr($receiver, 1);
        }

        if (! is_string($receiver) || ! preg_match('/^242\d{9}$/', $receiver)) {
            return [
                'outcome' => 'rejected',
                'provider_message_id' => null,
                'error' => 'Invalid Congo recipient MSISDN format.',
            ];
        }

        try {
            $payload = [
                'msg' => $message,
                'sender' => 'MamboPay',
                'receivers' => $receiver,
            ];

            $response = Http::withHeaders([
                    'Authorization' => 'Token ' . $token,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'Cookie' => (string) config('services.mtn_bulk_sms.session_cookie', ''),
                ])
                ->withOptions(['verify' => false])
                ->connectTimeout(10)
                ->timeout(25)
                ->post(self::ENDPOINT, $payload);
        } catch (ConnectionException $exception) {
            // The provider may have accepted the request before the connection
            // failed. Keep the notification in sending for manual reconciliation.
            report($exception);

            return [
                'outcome' => 'ambiguous',
                'provider_message_id' => null,
                'error' => 'Provider connection outcome is ambiguous.',
            ];
        } catch (\Throwable $exception) {
            report($exception);

            return [
                'outcome' => 'ambiguous',
                'provider_message_id' => null,
                'error' => 'Provider request outcome is ambiguous.',
            ];
        }

        $body = $response->json();

        if (! is_array($body)) {
            \Illuminate\Support\Facades\Log::warning('Bulk SMS non-JSON response', ['reference' => $reference, 'http_status' => $response->status(), 'content_type' => $response->header('Content-Type')]);
            return [
                'outcome' => 'ambiguous',
                'provider_message_id' => null,
                'error' => 'Provider returned non-JSON response (HTTP status and Content-Type are logged).',
            ];
        }

        $status = (string) ($body['statut'] ?? '');
        $providerId = isset($body['id']) ? trim((string) $body['id']) : '';

        // Safe diagnostics: exclude token, recipient, and SMS body.
        \Illuminate\Support\Facades\Log::info(
            'Bulk SMS provider response metadata',
            [
                'reference' => $reference,
                'http_status' => $response->status(),
                'content_type' => $response->header('Content-Type'),
                'response_fields' => array_keys($body),
                'provider_status' => $status,
                'provider_result' => isset($body['resultat']) && is_scalar($body['resultat'])
                    ? substr((string) $body['resultat'], 0, 300)
                    : null,
                'provider_id_present' => $providerId !== '',
            ]
        );

        // The verified provider contract returns HTTP 201, statut "200",
        // and an id. HTTP success alone is not proof of acceptance.
        if (in_array($response->status(), [200, 201], true) && $status === '200' && $providerId !== '') {
            return [
                'outcome' => 'accepted',
                'provider_message_id' => $providerId,
                'error' => null,
            ];
        }

        // Only a structured, explicit provider rejection is safe to mark as
        // rejected. Other responses may represent an unknown submission result.
        if ($response->status() >= 400 && $status !== '' && $status !== '200') {
            return [
                'outcome' => 'rejected',
                'provider_message_id' => null,
                'error' => 'Provider explicitly rejected the SMS request.',
            ];
        }

        return [
            'outcome' => 'ambiguous',
            'provider_message_id' => null,
            'error' => 'Provider acceptance could not be verified.',
        ];
    }
}
