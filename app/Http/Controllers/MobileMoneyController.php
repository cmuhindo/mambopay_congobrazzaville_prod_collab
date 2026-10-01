<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use GuzzleHttp\Client;
use Ramsey\Uuid\Uuid;
use Illuminate\Http\Request;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Support\Str;
use GuzzleHttp\RequestOptions;
use App\Models\ApiKey;

class MobileMoneyController extends Controller
{
    private $primaryKey = "29b6293c0fd045b68e8b25c663a5bd0d"; 
    private $primaryKey_disbursements = "0303e20750484c92884e45f5413e87bb";
    private $authorizationToken = "Basic YzFiNzQ1ZWItZDdhZi00MGFlLTgzNDktMjI1YTcyMDc4MjQ5OmI3ZWExOTVjZDAwNDQwNDNhOTQ1ZTUwYzcwNGNjY2Uy";
    private $authorizationToken_disbursement = "Basic NGFhYzA0ZTItZjQ0OC00NDNiLWIzZGMtOTg2ZDk2N2Q3NjllOmI0MDI1NzY0OTcxZTRkMWM5NzUzNDdiM2JiYmFkMzc1";
    private $baseUri = "https://proxy.momoapi.mtn.com";

    public function generateAccessToken()
    {
        $client = new Client();
        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey,
            'Authorization' => $this->authorizationToken,
        ];

        $request = new GuzzleRequest('POST', "{$this->baseUri}/collection/token/", $headers);

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            Log::info("Received access token response", [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            $accessToken = $responseBody['access_token'] ?? null;

            // Cache the access token for 1 hour
            if ($accessToken) {
                Cache::put('momo_access_token', $accessToken, 3600); // Cache for 1 hour
            }

            return $accessToken;

        } catch (\Exception $e) {
            Log::error("Error retrieving access token", ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function getBearerToken()
    {
        // Check if the token is in cache
        $accessToken = Cache::get('momo_access_token');

        // If token is not in cache or has expired, generate a new one
        if (!$accessToken) {
            $accessToken = $this->generateAccessToken();
        }

        return $accessToken ? "Bearer {$accessToken}" : null;
    }

    public function generateAccessToken_disbursements()
    {
        $client = new Client();
        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey_disbursements,
            'Authorization' => $this->authorizationToken_disbursement,
        ];

        $request = new GuzzleRequest('POST', "{$this->baseUri}/disbursement/token/", $headers);

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            Log::info("Received access token response", [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            $accessToken = $responseBody['access_token'] ?? null;

            // Cache the access token for 1 hour
            if ($accessToken) {
                Cache::put('momo_access_token_disbursements', $accessToken, 3600); // Cache for 1 hour
            }

            return $accessToken;

        } catch (\Exception $e) {
            Log::error("Error retrieving access token", ['error' => $e->getMessage()]);
            return null;
        }
    }


    private function getBearerToken_disbursements()
    {
        // Check if the token is in cache
        $accessToken = Cache::get('momo_access_token_disbursements');

        // If token is not in cache or has expired, generate a new one
        if (!$accessToken) {
            $accessToken = $this->generateAccessToken_disbursements();
        }

        return $accessToken ? "Bearer {$accessToken}" : null;
    }


    public function requestToPay(Request $request) 
    {
        $client = new Client();
        $bearerToken = $this->getBearerToken();

        if (!$bearerToken) {
            return response()->json(['error' => 'Failed to retrieve access token'], 500);
        }

        // Retrieve amount, customer_msisdn, and xReferenceId from the request payload
        $amount = $request->input('amount');
        $customerMsisdn = $request->input('customer_msisdn');
        $xReferenceId = $request->input('xReferenceId') ?: Uuid::uuid4()->toString(); // Generate a new UUID if not provided

        if (!$amount || !$customerMsisdn) {
            return response()->json(['error' => 'Amount and customer_msisdn are required.'], 400);
        }

        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey,
            'X-Reference-Id' => $xReferenceId, // Use the provided or generated xReferenceId
            'X-Target-Environment' => 'mtncongo',
            'Content-Type' => 'application/json',
            'Authorization' => $bearerToken,
        ];

        // Generate a unique externalId based on the current timestamp
        $externalId = 'ext_' . time();

        // Prepare the request body for MTN API
        $body = json_encode([
            "amount" => $amount,
            "currency" => "XAF",
            "externalId" => $externalId,
            "payer" => [
                "partyIdType" => "MSISDN",
                "partyId" => $customerMsisdn
            ],
            "payerMessage" => "MamboPay",
            "payeeNote" => "MamboPay"
        ]);

        // Log the request payload
        Log::info("Sending request to pay", [
            'headers' => $headers,
            'body' => json_decode($body, true), // Log the request body
        ]);

        $request = new GuzzleRequest('POST', "{$this->baseUri}/collection/v1_0/requesttopay", $headers, $body);

        //////////////

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            // Log the response payload
            Log::info("Received requestToPay response", [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            return response()->json($responseBody);
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            // Log the exception message
            Log::error("Error processing requestToPay", ['error' => $e->getMessage()]);

            // Check if the response exists
            if ($e->hasResponse()) {
                $errorResponse = $e->getResponse();
                $errorBody = (string) $errorResponse->getBody();
                $errorData = json_decode($errorBody, true) ?? $errorBody; // Attempt to decode JSON, otherwise log raw response

                Log::error("RequestToPay API error response", [
                    'status' => $errorResponse->getStatusCode(),
                    'error_body' => $errorData
                ]);
            }

            return response()->json(['error' => 'Failed to process requestToPay'], 500);
        } catch (\Exception $e) {
            // Log generic exception errors
            Log::error("Unexpected error processing requestToPay", ['error' => $e->getMessage()]);

            return response()->json(['error' => 'Failed to process requestToPay'], 500);
        }

    }



    public function depositFunds(Request $request) 
    {
        $client = new Client();
        $bearerToken = $this->getBearerToken_disbursements();

        if (!$bearerToken) {
            return response()->json(['error' => 'Failed to retrieve access token for DepositFunds'], 500);
        }

        // Retrieve amount, customer_msisdn, and xReferenceId from the request payload
        $amount = $request->input('amount');
        $customerMsisdn = $request->input('customer_msisdn');
        $xReferenceId = $request->input('xReferenceId') ?: Uuid::uuid4()->toString(); // Generate a new UUID if not provided

        if (!$amount || !$customerMsisdn) {
            return response()->json(['error' => 'Amount and customer_msisdn are required.'], 400);
        }

        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey_disbursements,
            'X-Reference-Id' => $xReferenceId, // Use the provided or generated xReferenceId
            'X-Target-Environment' => 'mtncongo',
            'Content-Type' => 'application/json',
            'Authorization' => $bearerToken,
        ];

        // Generate a unique externalId based on the current timestamp
        $externalId = 'ext_' . time();

        // Prepare the request body for MTN API

        $body = json_encode([
            "amount" => $amount,
            "currency" => "XAF",
            "externalId" => $externalId,
            "payee" => [ 
                "partyIdType" => "MSISDN",
                "partyId" => $customerMsisdn
            ],
            "payerMessage" => "MamboPay",
            "payeeNote" => "MamboPay"
        ]);

        /*//MoMo Merchant Code
        $body = json_encode([
            "amount" => $amount,
            "currency" => "XAF",
            "externalId" => $externalId,
            "payee" => [ 
                "partyIdType" => "ALIAS",
                "partyId" => $customerMsisdn."@momopay"
            ],
            "payerMessage" => "MamboPay",
            "payeeNote" => "MamboPay"
        ]);
        */

        // Log the request payload
        Log::info("Sending deposit funds request for ID = ".$xReferenceId, [
            'headers' => $headers,
            'body' => json_decode($body, true), // Log the request body
        ]);

        $request = new GuzzleRequest('POST', "{$this->baseUri}/disbursement/v1_0/transfer", $headers, $body);

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            // Log the response payload
            Log::info("Received request to deposit funds response for ID = ".$xReferenceId, [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            return response()->json($responseBody);

        } catch (\Exception $e) {
            Log::error("Error processing DepositFunds", ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Failed to process DepositFunds: '.$e->getMessage()], 500);
        }
    }

    public function refundDeposit(Request $request) 
    {
        $client = new Client();
        $bearerToken = $this->getBearerToken_disbursements();

        if (!$bearerToken) {
            return response()->json(['error' => 'Failed to retrieve access token for Refund DepositFunds'], 500);
        }

        // Retrieve amount, customer_msisdn, and xReferenceId from the request payload
        $amount = $request->input('amount');
        $customerMsisdn = $request->input('customer_msisdn');
        $xReferenceId = $request->input('xReferenceId') ?: Uuid::uuid4()->toString(); // Generate a new UUID if not provided

        if (!$amount || !$customerMsisdn) {
            return response()->json(['error' => 'Amount and customer_msisdn are required.'], 400);
        }

        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey_disbursements,
            'X-Reference-Id' => $xReferenceId, // Use the provided or generated xReferenceId
            'X-Target-Environment' => 'mtncongo',
            'Content-Type' => 'application/json',
            'Authorization' => $bearerToken,
        ];

        // Generate a unique externalId based on the current timestamp
        $externalId = 'ext_' . time();

        // Prepare the request body for MTN API
        $body = json_encode([
            "amount" => $amount,
            "currency" => "XAF",
            "externalId" => $externalId,
            "payee" => [ 
                "partyIdType" => "MSISDN",
                "partyId" => $customerMsisdn
            ],
            "payerMessage" => "MamboPay",
            "payeeNote" => "MamboPay"
        ]);

        // Log the request payload
        Log::info("Sending refund request for ID = ".$xReferenceId, [
            'headers' => $headers,
            'body' => json_decode($body, true), // Log the request body
        ]);

        $request = new GuzzleRequest('POST', "{$this->baseUri}/disbursement/v1_0/transfer", $headers, $body);

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            // Log the response payload
            Log::info("Received request to refund response for ID = ".$xReferenceId, [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            return response()->json($responseBody);

        } catch (\Exception $e) {
            Log::error("Error processing Refund", ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Failed to process Refund: '.$e->getMessage()], 500);
        }
    }


    public function getRequestToPayStatus($referenceId)
    {
        $client = new Client();
        $bearerToken = $this->getBearerToken();

        if (!$bearerToken) {
            return response()->json(['error' => 'Failed to retrieve access token'], 500);
        }

        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey,
            'X-Target-Environment' => 'mtncongo',
            'Content-Type' => 'application/json',
            'Authorization' => $bearerToken,
        ];

        $request = new GuzzleRequest('GET', "{$this->baseUri}/collection/v1_0/requesttopay/{$referenceId}", $headers);

        // Log the request payload
        Log::info("Sending getRequestToPayStatus request", [
            'headers' => $headers,
        ]);

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            // Log the response payload
            Log::info("Received getRequestToPayStatus response", [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            return response()->json($responseBody);

        } catch (\Exception $e) {
            Log::error("Error retrieving requestToPay status", ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Failed to retrieve requestToPay status'], 500);
        }
    }





    public function getDepositFundsStatus($referenceId)
    {
        $client = new Client();
        $bearerToken = $this->getBearerToken_disbursements();

        if (!$bearerToken) {
            return response()->json(['error' => 'Failed to retrieve access token'], 500);
        }

        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey_disbursements,
            'X-Target-Environment' => 'mtncongo',
            'Content-Type' => 'application/json',
            'Authorization' => $bearerToken,
        ];

        $request = new GuzzleRequest('GET', "{$this->baseUri}/disbursement/v1_0/transfer/{$referenceId}", $headers);

        // Log the request payload
        Log::info("Sending getDepositFundsStatus request", [
            'headers' => $headers,
        ]);

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            // Log the response payload
            Log::info("Received getDepositFundsStatus response", [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            return response()->json($responseBody);

        } catch (\Exception $e) {
            Log::error("Error retrieving DepositFunds status", ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Failed to retrieve DepositFunds status'], 500);
        }
    }


    public function getRefundStatus($referenceId)
    {
        $client = new Client();
        $bearerToken = $this->getBearerToken_disbursements();

        if (!$bearerToken) {
            return response()->json(['error' => 'Failed to retrieve access token'], 500);
        }

        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey_disbursements,
            'X-Target-Environment' => 'mtncongo',
            'Content-Type' => 'application/json',
            'Authorization' => $bearerToken,
        ];

        $request = new GuzzleRequest('GET', "{$this->baseUri}/disbursement/v1_0/transfer/{$referenceId}", $headers);

        // Log the request payload
        Log::info("Sending Refund Status check request", [
            'headers' => $headers,
        ]);

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            // Log the response payload
            Log::info("Received Refund Status Check response", [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            return response()->json($responseBody);

        } catch (\Exception $e) {
            Log::error("Error retrieving refund status", ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Failed to retrieve refund status'], 500);
        }
    }




    public function getCollectionWalletBalance()
    {
        $client = new Client();
        $bearerToken = $this->getBearerToken();

        if (!$bearerToken) {
            return response()->json(['error' => 'Failed to retrieve access token'], 500);
        }

        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey,
            'X-Target-Environment' => 'mtncongo',
            'Content-Type' => 'application/json',
            'Authorization' => $bearerToken,
        ];

        $request = new GuzzleRequest('GET', "{$this->baseUri}/collection/v1_0/account/balance", $headers);

        // Log the request payload
        Log::info("Sending getCollectionWalletBalance request", [
            'headers' => $headers,
        ]);

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            // Log the response payload
            Log::info("Received getCollectionWalletBalance response", [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            return response()->json($responseBody);

        } catch (\Exception $e) {
            Log::error("Error retrieving collection wallet balance", ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Failed to retrieve collection wallet balance'], 500);
        }
    }

    public function getPayoutWalletBalance()
    {
        $client = new Client();
        $bearerToken = $this->getBearerToken_disbursements();

        if (!$bearerToken) {
            return response()->json(['error' => 'Failed to retrieve access token'], 500);
        }

        $headers = [
            'Ocp-Apim-Subscription-Key' => $this->primaryKey_disbursements,
            'X-Target-Environment' => 'mtncongo',
            'Content-Type' => 'application/json',
            'Authorization' => $bearerToken,
        ];

        $request = new GuzzleRequest('GET', "{$this->baseUri}/disbursement/v1_0/account/balance", $headers);

        // Log the request payload
        Log::info("Sending getPayoutWalletBalance request", [
            'headers' => $headers,
        ]);

        try {
            $response = $client->sendAsync($request)->wait();
            $responseBody = json_decode($response->getBody(), true);

            // Log the response payload
            Log::info("Received getPayoutWalletBalance response", [
                'status' => $response->getStatusCode(),
                'response_body' => $responseBody,
            ]);

            return response()->json($responseBody);

        } catch (\Exception $e) {
            Log::error("Error retrieving payout wallet balance", ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Failed to retrieve payout wallet balance'], 500);
        }
    }


    public function depositMoMoFunds(Request $request)
    {
        try {
            // Validate X-User and X-Auth-Key headers
            $user = $request->header('X-User');
            $authKey = $request->header('X-Auth-Key');

            if (!$user || !$authKey) {
                Log::warning('Unauthorized API request: Missing headers', [
                    'url' => $request->fullUrl(),
                    'ip' => $request->ip(),
                    'user' => $user ?? 'N/A',
                    'auth_key' => $authKey ? substr($authKey, -4) : 'N/A',
                    'timestamp' => now()->toISOString()
                ]);

                return response()->json([
                    'error' => 'Unauthorized',
                    'message' => 'Missing X-User or X-Auth-Key header'
                ], 401);
            }

            // Validate against the api_keys table
            $isValid = ApiKey::where('user', $user)
                ->where('auth_key', $authKey)
                ->where('active', true)
                ->exists();

            if (!$isValid) {
                Log::warning('Unauthorized API request: Invalid credentials', [
                    'url' => $request->fullUrl(),
                    'ip' => $request->ip(),
                    'user' => $user,
                    'auth_key' => substr($authKey, -4),
                    'timestamp' => now()->toISOString()
                ]);

                return response()->json([
                    'error' => 'Unauthorized',
                    'message' => 'Invalid user or auth key'
                ], 401);
            }

            // Log the entire incoming request, including user and auth_key
            Log::info('Incoming Request Data:', [
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'headers' => $request->headers->all(),
                'api_user' => $user,
                'auth_key' => substr($authKey, -4),
                'input' => $request->all(),
                'query' => $request->query(),
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'timestamp' => now()->toISOString()
            ]);

            // Validate input
            $validated = $request->validate([
                'amount' => 'required|numeric|min:1',
                'msisdn' => 'required|string|regex:/^\+?\d{10,12}$/',
            ]);

            $amount = $validated['amount'];
            $msisdn = $validated['msisdn'];
            $transactionId = Str::uuid()->toString();
            $randomNumber = mt_rand(1000, 9999);

            // Prepare API request
            $client = new Client();
            $headers = [
                'Content-Type' => 'text/plain'
            ];

            $body = '<?xml version="1.0" encoding="UTF-8"?>
                <AutoCreate>
                    <Request>
                        <APIUsername>100026772776</APIUsername>
                        <APIPassword>zYI3-ClIo-sToY-YTo2-nfBR-UIMh-EkVz-ITR3</APIPassword>
                        <Method>acwithdrawfunds</Method>
                        <NonBlocking></NonBlocking>
                        <Amount>' . $amount . '</Amount>
                        <Account>' . $msisdn . '</Account>
                        <ExternalReference>' . $transactionId . '#' . $amount . '#' . $randomNumber . '</ExternalReference>
                        <Narrative>MamboPay</Narrative>
                        <ProviderReferenceText>MamboPay</ProviderReferenceText>
                        <InstantNotificationUrl>https://payments.mambopay.net/api/mobilemoney/callback</InstantNotificationUrl>
                        <FailureNotificationUrl>https://payments.mambopay.net/api/mobilemoney/callback</FailureNotificationUrl>
                    </Request>
                </AutoCreate>';

            // Mask sensitive data for logging
            $logBody = preg_replace('/<APIPassword>.*<\/APIPassword>/', '<APIPassword>****</APIPassword>', $body);
            $logMsisdn = substr($msisdn, 0, 4) . '****' . substr($msisdn, -4);

            // Log the outgoing request to external API
            Log::info('Outgoing API Request:', [
                'url' => 'https://paymentsapi1.yo.co.ug/ybs/task.php',
                'method' => 'POST',
                'headers' => $headers,
                'body' => $logBody,
                'transaction_id' => $transactionId,
                'amount' => $amount,
                'msisdn' => $logMsisdn,
                'random_number' => $randomNumber,
                'api_user' => $user,
                'timestamp' => now()->toISOString()
            ]);

            // Send request to external API
            $response = $client->post('https://paymentsapi1.yo.co.ug/ybs/task.php', [
                RequestOptions::HEADERS => $headers,
                RequestOptions::BODY => $body
            ]);

            $api_response = $response->getBody()->getContents();

            // Log the response from external API
            Log::info('External API Response:', [
                'status_code' => $response->getStatusCode(),
                'status_reason' => $response->getReasonPhrase(),
                'headers' => $response->getHeaders(),
                'body' => $api_response,
                'transaction_id' => $transactionId,
                'api_user' => $user,
                'timestamp' => now()->toISOString()
            ]);

            return response([
                'responseString' => 'Payment processing Initiated.',
                'action' => 'end'
            ], 200)->header('Content-Type', 'text/html; charset=UTF-8')
                   ->header('Connection', 'close');

        } catch (\Exception $e) {
            // Log the exception details
            Log::error('Payment processing error:', [
                'error_message' => $e->getMessage(),
                'error_file' => $e->getFile(),
                'error_line' => $e->getLine(),
                'error_trace' => $e->getTraceAsString(),
                'request_data' => $request->all(),
                'api_user' => $user ?? 'N/A',
                'auth_key' => $authKey ? substr($authKey, -4) : 'N/A',
                'timestamp' => now()->toISOString()
            ]);

            return response([
                'error' => 'Payment processing failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }


    public function collectFunds(Request $request)
    {
        try {
            // Validate X-User and X-Auth-Key headers
            $user = $request->header('X-User');
            $authKey = $request->header('X-Auth-Key');

            if (!$user || !$authKey) {
                Log::warning('Unauthorized API request: Missing headers', [
                    'url' => $request->fullUrl(),
                    'ip' => $request->ip(),
                    'user' => $user ?? 'N/A',
                    'auth_key' => $authKey ? substr($authKey, -4) : 'N/A',
                    'timestamp' => now()->toISOString()
                ]);

                return response()->json([
                    'error' => 'Unauthorized',
                    'message' => 'Missing X-User or X-Auth-Key header'
                ], 401);
            }

            // Validate against the api_keys table
            $isValid = ApiKey::where('user', $user)
                ->where('auth_key', $authKey)
                ->where('active', true)
                ->exists();

            if (!$isValid) {
                Log::warning('Unauthorized API request: Invalid credentials', [
                    'url' => $request->fullUrl(),
                    'ip' => $request->ip(),
                    'user' => $user,
                    'auth_key' => substr($authKey, -4),
                    'timestamp' => now()->toISOString()
                ]);

                return response()->json([
                    'error' => 'Unauthorized',
                    'message' => 'Invalid user or auth key'
                ], 401);
            }

            // Log the entire incoming request
            Log::info('Incoming Request Data:', [
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'headers' => $request->headers->all(),
                'api_user' => $user,
                'auth_key' => substr($authKey, -4),
                'input' => $request->all(),
                'query' => $request->query(),
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'timestamp' => now()->toISOString()
            ]);

            // Validate input
            $validated = $request->validate([
                'amount' => 'required|numeric|min:1',
                'msisdn' => 'required|string|regex:/^\+?\d{10,12}$/',
            ]);

            $amount = $validated['amount'];
            $msisdn = $validated['msisdn'];
            $transactionId = Str::uuid()->toString();
            $externalReference = $transactionId;

            // Prepare API request
            $client = new Client();
            $headers = [
                'Content-Type' => 'text/plain'
            ];

            $body = '<?xml version="1.0" encoding="UTF-8"?>
                <AutoCreate>
                    <Request>
                        <APIUsername>100807515151</APIUsername>
                        <APIPassword>ZA1l-fZ27-cq4p-G3lv-U7C7-PGST-XH4q-kdIY</APIPassword>
                        <Method>acdepositfunds</Method>
                        <NonBlocking>TRUE</NonBlocking>
                        <Amount>' . $amount . '</Amount>
                        <Account>' . $msisdn . '</Account>
                        <ExternalReference>' . $externalReference . '</ExternalReference>
                        <Narrative>MamboPay</Narrative>
                        <ProviderReferenceText>MamboPay</ProviderReferenceText>
                        <InstantNotificationUrl>https://payments.mambopay.net/api/mobilemoney/callback</InstantNotificationUrl>
                        <FailureNotificationUrl>https://payments.mambopay.net/api/mobilemoney/callback</FailureNotificationUrl>
                    </Request>
                </AutoCreate>';

            // Mask sensitive data for logging
            $logBody = preg_replace('/<APIPassword>.*<\/APIPassword>/', '<APIPassword>****</APIPassword>', $body);
            $logMsisdn = substr($msisdn, 0, 4) . '****' . substr($msisdn, -4);

            // Log the outgoing request
            Log::info('Outgoing API Request:', [
                'url' => 'https://paymentsapi1.yo.co.ug/ybs/task.php',
                'method' => 'POST',
                'headers' => $headers,
                'body' => $logBody,
                'transaction_id' => $transactionId,
                'external_reference' => $externalReference,
                'amount' => $amount,
                'msisdn' => $logMsisdn,
                'api_user' => $user,
                'timestamp' => now()->toISOString()
            ]);

            // Send request to external API
            $response = $client->post('https://paymentsapi1.yo.co.ug/ybs/task.php', [
                RequestOptions::HEADERS => $headers,
                RequestOptions::BODY => $body
            ]);

            $api_response = $response->getBody()->getContents();

            // Log the response
            Log::info('External API Response:', [
                'status_code' => $response->getStatusCode(),
                'status_reason' => $response->getReasonPhrase(),
                'headers' => $response->getHeaders(),
                'body' => $api_response,
                'transaction_id' => $transactionId,
                'external_reference' => $externalReference,
                'api_user' => $user,
                'timestamp' => now()->toISOString()
            ]);

            // Parse XML response
            $xml = simplexml_load_string($api_response);
            if ($xml === false) {
                Log::error('Failed to parse XML response', [
                    'transaction_id' => $transactionId,
                    'external_reference' => $externalReference,
                    'api_response' => $api_response,
                    'timestamp' => now()->toISOString()
                ]);
                return response()->json([
                    'error' => 'Invalid API response format',
                    'transaction_id' => $externalReference
                ], 500);
            }

            $status = (string) ($xml->Response->Status ?? 'Unknown');
            $statusCode = (string) ($xml->Response->StatusCode ?? null);
            $transactionStatus = (string) ($xml->Response->TransactionStatus ?? 'Unknown');
            $transactionReference = (string) ($xml->Response->TransactionReference ?? $externalReference);
            $errorMessage = (string) ($xml->Response->ErrorMessage ?? null);
            $errorCode = (string) ($xml->Response->ErrorCode ?? null);

            if ($status === 'ERROR') {
                Log::warning('API returned error status', [
                    'transaction_id' => $transactionId,
                    'external_reference' => $externalReference,
                    'transaction_reference' => $transactionReference,
                    'error_message' => $errorMessage,
                    'error_code' => $errorCode,
                    'api_response' => $api_response,
                    'timestamp' => now()->toISOString()
                ]);
                return response()->json([
                    'error' => 'Payment initiation failed',
                    'message' => $errorMessage ?? 'Unknown error',
                    'error_code' => $errorCode,
                    'transaction_id' => $externalReference,
                    'transaction_reference' => $transactionReference
                ], 400);
            }

            // Return response with TransactionReference and other details
            return response()->json([
                'transaction_id' => $transactionReference,
                'external_reference' => $externalReference,
                'status' => $status,
                'status_code' => $statusCode,
                'transaction_status' => $transactionStatus,
                'response_string' => 'Payment processing initiated.',
                'action' => 'end'
            ], 200)->header('Content-Type', 'application/json; charset=UTF-8')
                   ->header('Connection', 'close');

        } catch (RequestException $e) {
            $errorResponse = $e->hasResponse() ? $e->getResponse()->getBody()->getContents() : null;
            Log::error('External API Error:', [
                'error_message' => $e->getMessage(),
                'transaction_id' => $transactionId ?? 'N/A',
                'external_reference' => $externalReference ?? 'N/A',
                'api_response' => $errorResponse,
                'api_user' => $user ?? 'N/A',
                'timestamp' => now()->toISOString()
            ]);

            return response()->json([
                'error' => 'Payment initiation failed',
                'message' => $e->getMessage(),
                'transaction_id' => $externalReference ?? 'N/A'
            ], 500);
        } catch (\Exception $e) {
            Log::error('Payment processing error:', [
                'error_message' => $e->getMessage(),
                'error_file' => $e->getFile(),
                'error_line' => $e->getLine(),
                'error_trace' => $e->getTraceAsString(),
                'request_data' => $request->all(),
                'api_user' => $user ?? 'N/A',
                'auth_key' => $authKey ? substr($authKey, -4) : 'N/A',
                'timestamp' => now()->toISOString()
            ]);

            return response()->json([
                'error' => 'Payment processing failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function checkTransactionStatus(Request $request)
    {
        try {
            // Validate X-User and X-Auth-Key headers
            $user = $request->header('X-User');
            $authKey = $request->header('X-Auth-Key');

            if (!$user || !$authKey) {
                Log::warning('Unauthorized API request: Missing headers', [
                    'url' => $request->fullUrl(),
                    'ip' => $request->ip(),
                    'user' => $user ?? 'N/A',
                    'auth_key' => $authKey ? substr($authKey, -4) : 'N/A',
                    'timestamp' => now()->toISOString()
                ]);

                return response()->json([
                    'error' => 'Unauthorized',
                    'message' => 'Missing X-User or X-Auth-Key header'
                ], 401);
            }

            // Validate against the api_keys table
            $isValid = ApiKey::where('user', $user)
                ->where('auth_key', $authKey)
                ->where('active', true)
                ->exists();

            if (!$isValid) {
                Log::warning('Unauthorized API request: Invalid credentials', [
                    'url' => $request->fullUrl(),
                    'ip' => $request->ip(),
                    'user' => $user,
                    'auth_key' => substr($authKey, -4),
                    'timestamp' => now()->toISOString()
                ]);

                return response()->json([
                    'error' => 'Unauthorized',
                    'message' => 'Invalid user or auth key'
                ], 401);
            }

            // Log the incoming request
            Log::info('Incoming Status Check Request:', [
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'headers' => $request->headers->all(),
                'api_user' => $user,
                'auth_key' => substr($authKey, -4),
                'input' => $request->all(),
                'query' => $request->query(),
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'timestamp' => now()->toISOString()
            ]);

            // Validate input
            $validated = $request->validate([
                'transaction_id' => 'required|string',
            ]);

            $transactionId = $validated['transaction_id'];

            // Prepare API request
            $client = new Client();
            $headers = [
                'Content-Type' => 'text/plain'
            ];

            $body = '<?xml version="1.0" encoding="UTF-8"?>
                <AutoCreate>
                    <Request>
                        <APIUsername>100807515151</APIUsername>
                        <APIPassword>ZA1l-fZ27-cq4p-G3lv-U7C7-PGST-XH4q-kdIY</APIPassword>
                        <Method>actransactioncheckstatus</Method>
                        <TransactionReference>' . $transactionId . '</TransactionReference>
                    </Request>
                </AutoCreate>';

            // Mask sensitive data for logging
            $logBody = preg_replace('/<APIPassword>.*<\/APIPassword>/', '<APIPassword>****</APIPassword>', $body);

            // Log the outgoing request
            Log::info('Outgoing Status Check Request:', [
                'url' => 'https://paymentsapi1.yo.co.ug/ybs/task.php',
                'method' => 'POST',
                'headers' => $headers,
                'body' => $logBody,
                'transaction_id' => $transactionId,
                'api_user' => $user,
                'timestamp' => now()->toISOString()
            ]);

            // Send request to external API
            $response = $client->post('https://paymentsapi1.yo.co.ug/ybs/task.php', [
                RequestOptions::HEADERS => $headers,
                RequestOptions::BODY => $body
            ]);

            $api_response = $response->getBody()->getContents();

            // Log the response
            Log::info('Status Check API Response:', [
                'status_code' => $response->getStatusCode(),
                'status_reason' => $response->getReasonPhrase(),
                'headers' => $response->getHeaders(),
                'body' => $api_response,
                'transaction_id' => $transactionId,
                'api_user' => $user,
                'timestamp' => now()->toISOString()
            ]);

            // Parse XML response
            $xml = simplexml_load_string($api_response);
            if ($xml === false) {
                Log::error('Failed to parse XML response', [
                    'transaction_id' => $transactionId,
                    'api_response' => $api_response,
                    'timestamp' => now()->toISOString()
                ]);
                return response()->json([
                    'message' => 'Invalid API response format',
                    'transaction_id' => $transactionId
                ], 500);
            }

            $status = (string) ($xml->Response->Status ?? 'Unknown');
            $transactionStatus = (string) ($xml->Response->TransactionStatus ?? 'Unknown');
            $errorMessage = (string) ($xml->Response->ErrorMessage ?? null);
            $errorCode = (string) ($xml->Response->ErrorCode ?? null);
            $amount = (string) ($xml->Response->Amount ?? null);
            $currencyCode = (string) ($xml->Response->CurrencyCode ?? null);
            $initiationDate = (string) ($xml->Response->TransactionInitiationDate ?? null);
            $completionDate = (string) ($xml->Response->TransactionCompletionDate ?? null);
            $mnoTransactionReferenceId = (string) ($xml->Response->MNOTransactionReferenceId ?? null);

            if ($status === 'ERROR') {
                Log::warning('API returned error status', [
                    'transaction_id' => $transactionId,
                    'error_message' => $errorMessage,
                    'error_code' => $errorCode,
                    'api_response' => $api_response,
                    'timestamp' => now()->toISOString()
                ]);
                return response()->json([
                    'status' => $status,
                    'transaction_status' => $transactionStatus,
                    'message' => $errorMessage ?? 'Payment status check failed',
                    'error_code' => $errorCode,
                    'transaction_id' => $transactionId
                ], 400);
            }

            return response()->json([
                'status' => $status,
                'transaction_status' => $transactionStatus,
                'message' => 'Payment status retrieved',
                'transaction_id' => $transactionId,
                'amount' => $amount,
                'currency_code' => $currencyCode,
                'initiation_date' => $initiationDate,
                'completion_date' => $completionDate,
                'mno_transaction_reference_id' => $mnoTransactionReferenceId
            ], 200);

        } catch (RequestException $e) {
            $errorResponse = $e->hasResponse() ? $e->getResponse()->getBody()->getContents() : null;
            Log::error('Payment status check API error:', [
                'error_message' => $e->getMessage(),
                'error_file' => $e->getFile(),
                'error_line' => $e->getLine(),
                'transaction_id' => $request->transaction_id ?? 'N/A',
                'api_user' => $user ?? 'N/A',
                'auth_key' => $authKey ? substr($authKey, -4) : 'N/A',
                'api_response' => $errorResponse,
                'timestamp' => now()->toISOString()
            ]);

            return response()->json([
                'message' => 'Unable to check payment status',
                'error' => $e->getMessage(),
                'transaction_id' => $request->transaction_id ?? 'N/A'
            ], 500);
        } catch (\Exception $e) {
            Log::error('Payment status check error:', [
                'error_message' => $e->getMessage(),
                'error_file' => $e->getFile(),
                'error_line' => $e->getLine(),
                'transaction_id' => $request->transaction_id ?? 'N/A',
                'api_user' => $user ?? 'N/A',
                'auth_key' => $authKey ? substr($authKey, -4) : 'N/A',
                'timestamp' => now()->toISOString()
            ]);

            return response()->json([
                'message' => 'Unable to check payment status',
                'error' => $e->getMessage(),
                'transaction_id' => $request->transaction_id ?? 'N/A'
            ], 500);
        }
    }
    
}
