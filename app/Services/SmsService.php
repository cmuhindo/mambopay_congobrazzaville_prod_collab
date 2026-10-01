<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log; // ✅ Import Laravel's Log facade
use GuzzleHttp\Psr7\Request;

class SmsService
{
    protected $client;
    protected $apiUrl = 'https://sms.mtncongo.net/api/sms';
    protected $apiToken = 'a48cefc8d43d72b78343687829a12a8bf2b3957a';
    protected $sender = 'MamboPay';

    public function __construct()
    {
        $this->client = new Client([
            'verify' => false, // ✅ Disable SSL verification
        ]);
    }

    public function sendSms($msisdn, $message)
{
    try {
        $client = new Client();
        $headers = [
            'Authorization' => 'Token ' . $this->apiToken,
            'Content-Type' => 'application/json',
            'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh' // Add if required
        ];

        $body = json_encode([
            'msg' => $message,
            'sender' => $this->sender,
            'receivers' => $msisdn,
        ]);

        Log::info('Sending SMS Request', [
            'url' => $this->apiUrl,
            'headers' => $headers,
            'body' => $body
        ]);

        $response = $client->request('POST', $this->apiUrl, [
            'headers' => $headers,
            'body' => $body,  // Use 'body' to send raw JSON like Postman
            'verify' => false, // Disable SSL verification if necessary
        ]);

        $statusCode = $response->getStatusCode();
        $responseBody = (string) $response->getBody();

        Log::info('SMS API Response', [
            'status_code' => $statusCode,
            'response_body' => $responseBody
        ]);

        return json_decode($responseBody, true);
    } catch (RequestException $e) {
        Log::error('SMS Sending Failed', [
            'error_message' => $e->getMessage(),
            'request_body' => $body,
            'response_body' => $e->hasResponse() ? (string) $e->getResponse()->getBody() : 'No Response'
        ]);

        return [
            'error' => true,
            'message' => $e->getMessage(),
        ];
    }
}



}
