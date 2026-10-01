<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\CustomerVoucher;
use App\Models\USSDSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator; // Add this line
use Illuminate\Support\Str;
use App\Models\Customer;
use App\Models\Agent;
use App\Models\Merchant;
use App\Models\MerchantBranch;
use App\Models\VoucherRedemption; 
use App\Models\VoucherCategory;
use App\Models\MerchantVoucherCategory; 
use App\Models\voucherValidity;
use Carbon\Carbon; // Import Carbon for date comparison
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Ramsey\Uuid\Uuid;
use App\Jobs\SendMoMoApiRequest;
use App\Jobs\CheckTransactionStatus;
use App\Models\AgentPayout;
use App\Models\TransactionFee;
use Illuminate\Support\Facades\Log;
use App\Services\SmsService;
use DateTime;
use App\Jobs\MakeMobileMoneyDeposit;
use App\Jobs\CheckMobileMoneyDepositStatus;


class CustomerVoucherController extends Controller
{
    // Standard RESTful methods

    public function getDynamicArguments(Request $request)
    {
        // Log the original request data
        \Log::info('Original Request Data: ', $request->all());

        // Validate the request
        $validator = Validator::make($request->all(), [
            'arguments' => 'required|array',
            'arguments.*.key.value' => 'required|string',
            'arguments.*.value.value' => 'nullable|string',
            'languageCode' => 'required|string',
            'sessionIdentifier' => 'required|string',
            'journeyIdentifier' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 200);
        }

        // Get the operation name from the request
        $operationName = $this->getArgumentValue($request->arguments, 'operation_name');

        if (!$operationName) {
            return response()->json(['error' => 'Operation name is required'], 200);
        }

        // Map operation names to route methods
        $routes = [
            'get_otp_via_app' => 'getOTPViaApp',
            'register_customer_via_app' => 'registerCustomerViaApp',
            'login_customer_via_app' => 'loginCustomerViaApp', 
            'verify_customer_via_app' => 'verifyCustomerViaApp',
            'redeem_voucher_via_app' => 'redeemVoucherViaApp',
            'resend_mobile_money_as_reconcilliation' => 'resendMobileMoneyAsReconcilliation',
            'get_user_kyc' => 'getUserKYC',
            'register_customer' => 'registerCustomer',
            'create_voucher_txn_summary' => 'createVoucherTxnSummary',
            'create_voucher' => 'createVoucher',
            'get_customer_voucher_by_id' => 'getVoucherByID',
            'get_customer_voucher_by_code' => 'getCustomerVoucherByCode',
            'get_customer_received_voucher_by_code' => 'getReceivedVoucherByCode',
            'get_customer_generated_voucher_by_code' => 'getGeneratedVoucherByCode',
            'redeem_voucher' => 'redeemVoucher',
            'redeem_voucher_by_customer' => 'redeemVoucherByCustomer',
            'cancel_voucher' => 'cancelVoucher',
            'get_pos_balance' => 'getPosBalance',   
            'withdraw_pos_funds' => 'withdrawPosFunds',
            'get_agent_code_by_msisdn' => 'getAgentCodeByMsisdn',
        ];

        if (!array_key_exists($operationName, $routes)) {
            return response()->json(['error' => 'Invalid operation name'], 200);
        }

        // Call the corresponding method
        $method = $routes[$operationName];
        return $this->$method($request);
    }


    ///////////////////
    public function getDynamicOptions(Request $request)
    {
        // Log the original request data
        \Log::info('Original Request Data: ', $request->all());

        // Validate the request
        $validator = Validator::make($request->all(), [
            'arguments' => 'required|array',
            'arguments.*.key.value' => 'required|string',
            'arguments.*.value.value' => 'nullable|string',
            'languageCode' => 'required|string',
            'sessionIdentifier' => 'required|string',
            'journeyIdentifier' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 200);
        }

        // Get the operation name from the request
        $operationName = $this->getArgumentValue($request->arguments, 'operation_name');

        if (!$operationName) {
            return response()->json(['error' => 'Operation name is required'], 200);
        }

        // Map operation names to route methods
        $routes = [
            'list_coupon_categories_via_app' => 'listCouponCategoriesViaApp',
            'list_merchant_categories' => 'listVoucherCategories',
            'list_voucher_validities' => 'listVoucherValidities',
            'list_merchants_by_category' => 'listMerchantByVoucherCategory',   
            'list_merchants_by_category_via_app' => 'listMerchantByVoucherCategoryViaApp',          
            'list_agent_categories' => 'listMerchantCategories',
            'list_customer_generated_vouchers' => 'listCustomerGeneratedVouchers',
            'list_customer_received_vouchers' => 'listCustomerReceivedVouchers',
            'list_customer_sent_vouchers' => 'listCustomerSentVouchers',            
            'list_merchants_by_voucher_category' => 'listMerchantsByVoucherCategory',
            'list_last_5_transactions' => 'listLast5Transaction',
        ];

        if (!array_key_exists($operationName, $routes)) {
            return response()->json(['error' => 'Invalid operation name'], 200);
        }

        // Call the corresponding method
        $method = $routes[$operationName];
        return $this->$method($request);
    }


    public function qrPay(Request $request)
    {
        Log::info('Incoming QRPay request', [  // Changed log message
            'payload' => $request->all(),
            'raw' => $request->getContent()
        ]);

        if (!$request->isJson()) {
            return response()->json([
                'message' => 'Invalid request format. JSON required.'
            ], 400);
        }

        $data = $request->json()->all();

        if (!isset($data['scanner_response'])) {
            return response()->json([
                'message' => 'Invalid scan structure. scanner_response is required.'
            ], 400);
        }

        try {
            $scannerPayload = json_decode($data['scanner_response'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return response()->json([
                'message' => 'Invalid QR code. QR Must Be Issued By: MamboPay.'
            ], 400);
        }

        if (
            !isset($scannerPayload['receipt_number'], $scannerPayload['source']) ||
            empty($scannerPayload['receipt_number']) ||
            $scannerPayload['source'] !== 'mambopay'
        ) {
            return response()->json([
                'message' => 'Invalid QR code. QR Must Be Issued By: MamboPay.'
            ], 400);
        }

        $scannerPayload['receipt_number'] = (string) $scannerPayload['receipt_number'];

        $validator = Validator::make($scannerPayload, [
            'receipt_number' => ['required', 'string', 'regex:/^\d{0,10}$/'], // Fixed regex to 4-10 digits
            'source' => ['required', 'in:mambopay']
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Invalid receipt number format or source.'
            ], 400);
        }

        $receiptNumber = $scannerPayload['receipt_number'];
        
        $receipt = 'EXISTS';

        if ($receipt) {

            $msisdn = '242067077777';
            $voucherAmount_plus_fees = '10';
            $QR_ReferenceId = Uuid::uuid4()->toString();

            // Initiate MobileMoney Payment
            // Dispatch the job with the necessary parameters
            SendMoMoApiRequest::dispatch($msisdn, $voucherAmount_plus_fees, $QR_ReferenceId);
            // Dispatch the CheckTransactionStatus job to monitor the transaction
            CheckTransactionStatus::dispatch($QR_ReferenceId);            

            // Step 11: Prepare and log the USSD response
            
            Log::info('QR Payment Initiated:');


            return response()->json([
                'is_paid' => 'YES',
                'message' => 'PAID' 
                    ? 'Paiement MoMo par QR lancé. Veuillez entrer le code PIN pour finaliser le paiement (*104#).' //Receipt is verified and paid
                    : 'QR MoMo Error' //This Receipt is NOT yet PAID
            ], 200);
        }

        
    }


    public function index()
    {
        return CustomerVoucher::all();
    }

    public function show($id)
    {
        $customerVoucher = CustomerVoucher::find($id);

        if (!$customerVoucher) {
            return response()->json(['message' => 'Customer Voucher not found'], 200);
        }

        return response()->json($customerVoucher);
    }

    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'customer_name' => 'required|string',
            'msisdn' => 'required|string',
            'voucher_name' => 'required|string',
            'voucher_id' => 'required|exists:vouchers,id',
            'voucher_code' => 'required|string|unique:customer_vouchers,voucher_code',
            'amount' => 'required|numeric',
            'status' => 'required|string',
        ]);

        $customerVoucher = CustomerVoucher::create($validatedData);
        return response()->json($customerVoucher, 201);
    }

    public function update(Request $request, $id)
    {
        $customerVoucher = CustomerVoucher::find($id);
        if (!$customerVoucher) {
            return response()->json(['message' => 'Customer Voucher not found'], 200);
        }
        $customerVoucher->update($request->all());
        return response()->json($customerVoucher);
    }

    public function destroy($id)
    {
        $customerVoucher = CustomerVoucher::find($id);
        if (!$customerVoucher) {
            return response()->json(['message' => 'Customer Voucher not found'], 200);
        }
        $customerVoucher->delete();
        return response()->json(['message' => 'Customer Voucher deleted']);
    }


     public function redeemVoucherByCustomer(Request $request)
        {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'error'],
                            'value' => ['value' => $validator->errors()->first()],
                        ]
                    ]
                ];
                Log::info('Self-redeemVoucher - Validation Failed', $response);
                return response()->json($response, 200);
            }

            // Extract values from the request
            $amount = $this->getArgumentValue($request->arguments, 'redeem_amount');
            $agentCode = $this->getArgumentValue($request->arguments, 'agent_code');
            $voucherCode = $this->getArgumentValue($request->arguments, 'voucher_code');
            $customerMsisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            $xReferenceId = Uuid::uuid4()->toString();

            if (!$customerMsisdn || !$amount || !$agentCode || !$voucherCode) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_by_customer_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'redeem_amount, voucher_code and agent_code are required'],
                        ]
                    ]
                ];
                Log::info('redeemVoucherByCustomer - Missing Required Values', $response);
                return response()->json($response, 200);
            }

            // Check if the agent exists in the agents table
            $agent = Agent::where('agent_code', $agentCode)->where('status','active')->first();
            if (!$agent) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_by_customer_result'],
                            'value' => ['value' => 'code invalide ou agent non autorisé'], // Agent not found AGENT_NOT_ALLOWED
                        ]
                    ]
                ];
                Log::info('redeemVoucherByCustomer - Agent Not Found', $response);
                return response()->json($response, 200);
            }

            // Find the active voucher by code
            $voucher = CustomerVoucher::where('voucher_code', $voucherCode)
                ->where('status', 'active')
                ->first();

            if (!$voucher) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_by_customer_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Utilise'], // Voucher Invalid or Already Redeemed
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Voucher Not Found or Not Active or already Utilised', $response);
                return response()->json($response, 200);
            }

            // Check if the voucher is expired
            $currentDate = Carbon::now();  // Get the current date
            $expiryDate = Carbon::parse($voucher->voucher_expiry_date);  // Parse the expiry date from the voucher

            if ($currentDate->greaterThan($expiryDate)) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_by_customer_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Coupon expire, nous ne pouvons traiter votre demande'], // Expire
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Voucher Expired', $response);
                return response()->json($response, 200);
            }

            // Check if the voucher is allowed for the agent's merchant
            $merchantId = $agent->merchant_id;
            $voucherId = $voucher->voucher_id;

            $Voucher_isLocked = CustomerVoucher::where('merchant_locked', 'true')
                            ->where('voucher_code', $voucherCode)
                            ->where('status', 'active')
                            ->exists();

            if ($Voucher_isLocked) {
                $isAllowedMerchant = CustomerVoucher::where('merchant_id', $merchantId)
                            ->where('merchant_locked', 'true')
                            ->where('voucher_code', $voucherCode)
                            ->where('status', 'active')
                            ->exists();

                if (!$isAllowedMerchant) {
                    $response = [
                        'arguments' => [
                            [
                                'key' => ['value' => 'redeem_voucher_by_customer_result'],
                                'value' => ['value' => 'code invalide ou agent non autorisé'], // Agent not allowed to redeem
                            ]
                        ]
                    ];
                    Log::info('redeemVoucher - Voucher Locked and Agent Not Allowed', $response);
                    return response()->json($response, 200);
                }
            } 

            //Case where voucher is not locked --- ie Tous Les Merchands

            $Voucher_is_not_Locked = CustomerVoucher::where('merchant_locked', 'false')
                            ->where('voucher_code', $voucherCode)
                            ->where('status', 'active')
                            ->exists();

            if ($Voucher_is_not_Locked) {
                $get_voucher_category_id = CustomerVoucher::where('merchant_locked', 'false')
                            ->where('voucher_code', $voucherCode)
                            ->where('status', 'active')
                            ->orderBy('id', 'desc')
                            ->first()?->locked_merchant_id; //ideally it is the voucher_category_id of the Tous Les Merchands.


                $isAllowedMerchant = MerchantVoucherCategory::where('merchant_id', $merchantId)
                            ->where('voucher_id', $get_voucher_category_id)
                            ->exists();

                if (!$isAllowedMerchant) {
                    $response = [
                        'arguments' => [
                            [
                                'key' => ['value' => 'redeem_voucher_by_customer_result'],
                                'value' => ['value' => 'code invalide ou agent non autorisé'], // Agent not allowed to redeem
                            ]
                        ]
                    ];
                    Log::info('redeemVoucher - Voucher Locked and Agent Not Allowed', $response);
                    return response()->json($response, 200);
                }
            } 

            // Ensure the redemption amount does not exceed the voucher balance
            if ($amount > $voucher->amount) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_by_customer_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Le montant utilisé ne peut pas dépasser le solde disponible sur votre bon Mambopay.'],
                        ]
                    ]
                ];
                Log::info('redeemVoucherByCustomer - Redemption Amount Exceeds Voucher Balance', $response);
                return response()->json($response, 200);
            }

            $newVoucherCode = null; // Initialize newVoucherCode
            $newVoucherAmount = null; // Initialize newVoucherAmount

            $agentMsisdn = $agent->msisdn;

            // Get the current timestamp in milliseconds
            $timestampMillis = round(microtime(true) * 1000);

            if ($amount == $voucher->amount) {
                // Fully redeemed
                $voucher->status = 'fully_redeemed';
                $voucher->voucher_code = $voucher->voucher_code . '_fully_redeemed' . '_' . $timestampMillis;
                $voucher->payment_method = 'MTN Mobile Money';
                $voucher->payment_provider = 'MTN CongoBrazzaville';
                $voucher->transaction_status = 'redeemed ' . $amount;
                $voucher->merchant_msisdn = $agent->msisdn;
                $voucher->merchant_name = $agent->merchant_name;
                $voucher->agent_msisdn = $agent->msisdn;
                $voucher->agent_name = $agent->agent_name;
                $voucher->status_message = 'Utilise';
                $voucher->save();

                $ext_id_txn_tracker = Uuid::uuid4()->toString();

                // Record the redemption transaction
                VoucherRedemption::create([
                    'voucher_name'   => $voucher->voucher_name,
                    'voucher_id'     => $voucher->voucher_id,
                    'voucher_code'   => $voucher->voucher_code,
                    'amount'         => $amount,
                    'merchant_name'  => $agent->merchant_name,
                    'merchant_id'    => $agent->merchant_id,
                    'agent_name'     => $agent->agent_name,
                    'agent_msisdn'   => $agentMsisdn,
                    'txn_id'         => $this->generateTransactionId(),
                    'ext_id'         => $ext_id_txn_tracker,
                    'status'         => 'completed',
                ]);

                $newVoucherCode = 'N/A'; // No new voucher code for full redemption
                $newVoucherAmount = 'N/A'; // No new voucher amount for full redemption
                $redeemVoucherResult = 'REDEEMED';

                // Dipatch Mobile Money deposit for Agents                
                //MakeMobileMoneyDeposit::dispatch($agentMsisdn, $amount, $ext_id_txn_tracker);
                // Dispatch the txn deposit status job to monitor the transaction
                //CheckMobileMoneyDepositStatus::dispatch($ext_id_txn_tracker);   


                // Query the Agent model
                $agent_to_pay = Agent::where('msisdn', $agentMsisdn)->first();

                // Check if the agent exists
                if ($agent_to_pay) {
                    // Get the MerchantBranch associated with the agent's merchant_id and branch_name
                    $merchantBranch = MerchantBranch::where('merchant_id', $agent->merchant_id)
                        ->where('branch_name', $agent->branch_name)
                        ->first();

                    // Check if the merchant branch exists
                    if ($merchantBranch) {
                        // Now use the collection_msisdn from the MerchantBranch
                        $collectionMsisdn = $merchantBranch->collection_msisdn;

                        // Dipatch Mobile Money deposit for Agents
                        MakeMobileMoneyDeposit::dispatch($collectionMsisdn, $amount, $ext_id_txn_tracker);

                        // Dispatch the txn deposit status job to monitor the transaction
                        CheckMobileMoneyDepositStatus::dispatch($ext_id_txn_tracker);

                        Log::info('Self-redeemVoucher - Redemption successful');
                    } else {
                        // Handle the case where no matching MerchantBranch is found
                        // You may want to log this or notify the user
                        Log::info('Self-redeemVoucher - No branch set for the given Agent');

                    }
                } else {
                    // Handle the case where no matching Agent is found
                    // Log or notify the user
                    Log::info('Self-redeemVoucher - This Agent does not exist');
                }


                //////////////// send SMS to Agent ///////////////////////////////////////////////
                /*
                $sms_message_agent = 'Bonjour, Vous avez recu ' . $amount . ' FCFA de la part du '.$voucher->receiver_msisdn.' ('.$voucher->coupon_name.') via MobileMoney. Merci d’avoir choisi MamboPay.';

                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn = $voucher->receiver_msisdn;
                $sms_receiver_msisdn = preg_replace('/\D/', '', $sms_receiver_msisdn);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message_agent,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $agentMsisdn
                ];

                Log::info('Phone number for Agent SMS:', ['receiver' => $agentMsisdn]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }
                */
                //////////////////////end SEND SMS for Agent//////////////////////////////////////////





                

                //////////////// send SMS 1 ///////////////////////////////////////////////
                /*
                $sms_message = 'Bonjour, vous avez utilisé la totalité de votre coupon '.$voucher->voucher_name.' pour la somme de  ' . $amount . ' FCFA. Merci d’avoir choisi MamboPay.'; 
                */

                $sms_message = 'Felicitations! vous avez utilisé la totalité de votre MAMBOPAY '.$voucher->voucher_name.' pour la somme de ' . $amount . ' FCFA. MamboPay était heureux de vous servir.';

                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn = $voucher->receiver_msisdn;
                $sms_receiver_msisdn = preg_replace('/\D/', '', $sms_receiver_msisdn);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 1//////////////////////////////////////////





                //////////////// send SMS 2 ///////////////////////////////////////////////
                /*
                $sms_message2 = 'Bonjour, le coupon '.$voucher->voucher_name.' que vous avez acheté pour le '.$voucher->receiver_msisdn.' vient d’être entièrement utilisé chez '.$voucher->merchant_name.' pour un montant de '.$amount.' FCFA. Merci d’avoir choisi MamboPay.';
                */

                $sms_message2 = 'Bravo! vous venez d’apporter un sourire au  '.$voucher->receiver_msisdn.' . Votre geste d’amour '.$voucher->voucher_name.' vient d’etre entièrement utilisé chez '.$voucher->merchant_name.' pour un montant de '.$amount.' FCFA.  MamboPay etait heureux de vous servir';
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn2 = $voucher->sender_msisdn;
                $sms_receiver_msisdn2 = preg_replace('/\D/', '', $sms_receiver_msisdn2);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message2,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn2
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn2]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 2//////////////////////////////////////////    


                //////////////// send SMS 3 ///////////////////////////////////////////////

                $sms_message3 = 'Bonjour, vous avez reçu '.$amount.' FCFA  suite a l’encaissement du coupon '.$voucher->voucher_name.'. envoyé depuis le numéro '.$voucher->receiver_msisdn.'. Merci d’avoir choisi MamboPay.';
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn3 = $agentMsisdn;
                $sms_receiver_msisdn3 = preg_replace('/\D/', '', $sms_receiver_msisdn3);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message3,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn3
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn3]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 3//////////////////////////////////////////                


            } else {
                // Create a new voucher record with the remaining balance
                $newVoucherCode = $this->generateUniqueVoucherCode();
                $newVoucherAmount = $voucher->amount - $amount; // Remaining balance
                $redeemVoucherResult = 'PARTIALLY_REDEEMED';

                CustomerVoucher::create([
                    'customer_name'         => $voucher->customer_name,
                    'receiver_msisdn'       => $voucher->receiver_msisdn,
                    'voucher_name'          => $voucher->voucher_name,
                    'voucher_expiry_date'   => $voucher->voucher_expiry_date,
                    'voucher_id'            => $voucher->voucher_id,
                    'voucher_code'          => $newVoucherCode,
                    'amount'                => $newVoucherAmount,
                    'status'                => 'active',
                    'current_state'         => 'active',
                    'session_identifier'    => $request->sessionIdentifier,
                    'journey_identifier'    => $request->journeyIdentifier,
                    'agent_msisdn'          => $agentMsisdn,
                    'agent_name'            => $agent->agent_name,
                    'merchant_id'           => $voucher->merchant_id,
                    'merchant_name'         => $voucher->merchant_name,
                    'coupon_name'           => $voucher->coupon_name,
                    'sender_msisdn'         => $voucher->sender_msisdn,
                    'merchant_locked'       => $voucher->merchant_locked,
                    'locked_merchant_id'    => $voucher->locked_merchant_id,
                    'status_message'        => 'En attente de paiement',
                ]);

                // Update the partially redeemed voucher
                $voucher->status = 'partially_redeemed';
                $voucher->voucher_code = $voucher->voucher_code . '_partially_redeemed' . '_' . $timestampMillis;
                $voucher->payment_method = 'MTN Mobile Money';
                $voucher->payment_provider = 'MTN CongoBrazzaville';
                $voucher->transaction_status = 'redeemed ' . $amount;
                $voucher->merchant_msisdn = $agent->msisdn;
                $voucher->merchant_name = $agent->merchant_name;
                $voucher->agent_msisdn = $agent->msisdn;
                $voucher->agent_name = $agent->agent_name;
                $voucher->save();

                $ext_id_txn_tracker = Uuid::uuid4()->toString();

                // Record the redemption transaction
                VoucherRedemption::create([
                    'voucher_name'   => $voucher->voucher_name,
                    'voucher_id'     => $voucher->voucher_id,
                    'voucher_code'   => $voucher->voucher_code,
                    'amount'         => $amount,
                    'merchant_name'  => $agent->merchant_name,
                    'merchant_id'    => $agent->merchant_id,
                    'agent_name'     => $agent->agent_name,
                    'agent_msisdn'   => $agentMsisdn,
                    'txn_id'         => $this->generateTransactionId(),
                    'ext_id'         => $ext_id_txn_tracker,
                    'status'         => 'completed',
                ]);


                // Dipatch Mobile Money deposit for Agents                
                //MakeMobileMoneyDeposit::dispatch($agentMsisdn, $amount, $ext_id_txn_tracker);
                // Dispatch the txn deposit status job to monitor the transaction
                //CheckMobileMoneyDepositStatus::dispatch($ext_id_txn_tracker);

                
                // Query the Agent model
                $agent_to_pay = Agent::where('msisdn', $agentMsisdn)->first();

                // Check if the agent exists
                if ($agent_to_pay) {
                    // Get the MerchantBranch associated with the agent's merchant_id and branch_name
                    $merchantBranch = MerchantBranch::where('merchant_id', $agent->merchant_id)
                        ->where('branch_name', $agent->branch_name)
                        ->first();

                    // Check if the merchant branch exists
                    if ($merchantBranch) {
                        // Now use the collection_msisdn from the MerchantBranch
                        $collectionMsisdn = $merchantBranch->collection_msisdn;

                        // Dipatch Mobile Money deposit for Agents
                        MakeMobileMoneyDeposit::dispatch($collectionMsisdn, $amount, $ext_id_txn_tracker);

                        // Dispatch the txn deposit status job to monitor the transaction
                        CheckMobileMoneyDepositStatus::dispatch($ext_id_txn_tracker);

                        Log::info('Self-redeemVoucher - Redemption successful');
                    } else {
                        // Handle the case where no matching MerchantBranch is found
                        // You may want to log this or notify the user
                        Log::info('Self-redeemVoucher - No branch set for the given Agent');

                    }
                } else {
                    // Handle the case where no matching Agent is found
                    // Log or notify the user
                    Log::info('Self-redeemVoucher - This Agent does not exist');
                }



                //////////////// send SMS to Agent ///////////////////////////////////////////////
                /*
                $sms_message_agent = 'Bonjour, Vous avez recu ' . $amount . ' FCFA de la part du '.$voucher->receiver_msisdn.' ('.$voucher->coupon_name.') via MobileMoney. Merci d’avoir choisi MamboPay.';

                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn = $voucher->receiver_msisdn;
                $sms_receiver_msisdn = preg_replace('/\D/', '', $sms_receiver_msisdn);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message_agent,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $agentMsisdn
                ];

                Log::info('Phone number for Agent SMS:', ['receiver' => $agentMsisdn]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }
                */
                //////////////////////end SEND SMS for Agent//////////////////////////////////////////




                //////////////// send SMS 1 ///////////////////////////////////////////////
                /*
                $sms_message = 'Bonjour, vous avez partiellement utilisé votre coupon '.$voucher->coupon_name.' a hauteur de ' . $amount . ' FCFA. Votre nouveau code coupon est : '.$newVoucherCode.' d’une valeur de '.$newVoucherAmount.' FCFA. Merci d’avoir choisi MamboPay.';
                */

                $sms_message = 'Bravo!, vous avez partiellement utilisé votre MAMBOPAY '.$voucher->coupon_name.'  a hauteur de ' . $amount . ' FCFA. Votre nouveau code coupon  est : '.$newVoucherCode.' pour un solde de '.$newVoucherAmount.' FCFA. MamboPay reste à votre service';

                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn = $voucher->receiver_msisdn;
                $sms_receiver_msisdn = preg_replace('/\D/', '', $sms_receiver_msisdn);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 1//////////////////////////////////////////


                //////////////// send SMS 2 ///////////////////////////////////////////////
                /*
                $sms_message2 = 'Bonjour, le coupon '.$voucher->voucher_name.' que vous avez acheté pour le '.$voucher->receiver_msisdn.' vient d’être partiellement utilisé chez '.$voucher->merchant_name.' pour un montant de '.$amount.' FCFA. Merci d’avoir choisi MamboPay.';
                */

                $sms_message2 = 'Bravo! vous venez d’apporter un sourire au  '.$voucher->receiver_msisdn.' . Votre geste d’amour '.$voucher->voucher_name.' vient d’etre partiellement utilisé chez '.$voucher->merchant_name.' pour un montant de '.$amount.' FCFA.  MamboPay vous en Félicite';
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn2 = $voucher->sender_msisdn;
                $sms_receiver_msisdn2 = preg_replace('/\D/', '', $sms_receiver_msisdn2);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message2,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn2
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn2]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 2//////////////////////////////////////////



                //////////////// send SMS 3 ///////////////////////////////////////////////

                $sms_message3 = 'Bonjour, vous avez reçu '.$amount.' FCFA  suite a l’encaissement du coupon '.$voucher->voucher_name.'. envoyé depuis le numéro '.$voucher->receiver_msisdn.'. Merci d’avoir choisi MamboPay.';
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn3 = $agentMsisdn;
                $sms_receiver_msisdn3 = preg_replace('/\D/', '', $sms_receiver_msisdn3);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message3,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn3
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn3]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 3//////////////////////////////////////////                




            }

            /*
                // Initiate MobileMoney Payment
            // Dispatch the job with the necessary parameters
            SendMoMoApiRequest::dispatch($msisdn, $voucherAmount, $xReferenceId);
            // Dispatch the CheckTransactionStatus job to monitor the transaction
            CheckTransactionStatus::dispatch($xReferenceId);
            
            */

            // Prepare the successful response
            $response = [
                'arguments' => [
                    [
                        'key'   => ['value' => 'redeem_voucher_by_customer_result'],
                        'value' => ['value' => $redeemVoucherResult],
                    ],
                    [
                        'key'   => ['value' => 'success_message'],
                        'value' => ['value' => 'Bon Mambopay encaissé avec succès'],
                    ],
                    [
                        'key'   => ['value' => 'voucher_name'],
                        'value' => ['value' => $voucher->voucher_name],
                    ],
                    [
                        'key'   => ['value' => 'new_voucher_code'],
                        'value' => ['value' => $newVoucherCode],
                    ],
                    [
                        'key'   => ['value' => 'new_voucher_amount'],
                        'value' => ['value' => $newVoucherAmount],
                    ],
                ]
            ];            


            Log::info('Self-redeemVoucher - Success Response', $response);
            return response()->json($response);
        }


    public function getAgentCodeByMsisdn(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                $response = response()->json(['error' => $validator->errors()], 200);
                \Log::info('Validation failed response', ['response' => $response->getContent()]);
                return $response;
            }

            $agent_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            // Check if the agent exists in the agents table
            $agent = Agent::where('msisdn', $agent_msisdn)->where('status', 'active')->first();
            if (!$agent) {
                $responseData = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'get_agent_code_by_msisdn_result'],
                            'value' => ['value' => 'AGENT_NOT_EXISTS'],   //AGENT_NOT_EXIST
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'MSISDN is not for Agent'],
                        ]
                    ]
                ];
                $response = response()->json($responseData, 200);
                \Log::info('Agent not found response', ['response' => $response->getContent()]);
                return $response;
            }

            
            // Format the response in the key-value format
            $responseData = [
                'arguments' => [
                    [
                        'key' => ['value' => 'get_agent_code_by_msisdn_result'],
                        'value' => ['value' => 'AGENT_EXISTS'],
                    ],
                    [
                        'key' => ['value' => 'agent_id'],
                        'value' => ['value' => $agent->id]
                    ],
                    [
                        'key' => ['value' => 'agent_name'],
                        'value' => ['value' => $agent->agent_name]
                    ],
                    [
                        'key' => ['value' => 'agent_code'],
                        'value' => ['value' => $agent->agent_code]
                    ], 
                    [
                        'key' => ['value' => 'merchant_id'],
                        'value' => ['value' => $agent->merchant_id]
                    ],
                    [
                        'key' => ['value' => 'merchant_name'],
                        'value' => ['value' => $agent->merchant_name]
                    ],
                    [
                        'key' => ['value' => 'status'],
                        'value' => ['value' => $agent->status]
                    ],                     
                ]
            ];

            // Log the session data
            $this->logSessionData($request, $responseData);

            $response = response()->json($responseData);
            \Log::info('Success response', ['response' => $response->getContent()]);

            return $response;
        }    


    
   // Custom method to check if a phone number exists
    public function getUserKYC(Request $request)
    {
        $request->validate([
            'arguments' => 'required|array',
            'arguments.*.key.value' => 'required|string',
            'arguments.*.value.value' => 'nullable|string',
            'languageCode' => 'required|string',
            'sessionIdentifier' => 'required|string',
            'journeyIdentifier' => 'required|string',
        ]);

        $msisdn = '';
        foreach ($request->arguments as $argument) {
            if ($argument['key']['value'] === 'ACCOUNT_HOLDER_MSISDN') {
                $msisdn = $argument['value']['value'];
                break;
            }
        }

        if (empty($msisdn)) {
            return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN not provided'], 200);
        }

        // Check if the customer exists
        


        ///////////////////
        $customer = Customer::where('msisdn', $msisdn)->first();

        if ($customer) {
            if ($customer->user_type == 'customer') {
                // If user_type is 'customer', include the customer details in the response
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'customer_id'],
                            'value' => ['value' => $customer->id]
                        ],
                        [
                            'key' => ['value' => 'customer_first_name'],
                            'value' => ['value' => $customer->first_name]
                        ],
                        [
                            'key' => ['value' => 'customer_last_name'],
                            'value' => ['value' => $customer->last_name]
                        ],
                        [
                            'key' => ['value' => 'date_of_birth'],
                            'value' => ['value' => $customer->date_of_birth]
                        ],
                        [
                            'key' => ['value' => 'user_type'],
                            'value' => ['value' => $customer->user_type]
                        ],
                        [
                            'key' => ['value' => 'customer_status'],
                            'value' => ['value' => $customer->status]
                        ],
                        [
                            'key' => ['value' => 'customer_registration_date'],
                            'value' => ['value' => $customer->created_at->toDateTimeString()]
                        ]
                    ]
                ];
            } elseif ($customer->user_type == 'merchant_agent') {
                // If user_type is 'merchant', query the Agent table for the given msisdn
                $agent = Agent::where('msisdn', $msisdn)->first();

                if ($agent) {
                    // If an agent record exists, include the agent details in the response
                    $response = [
                        'arguments' => [                            
                            [
                                'key' => ['value' => 'merchant_agent_name'],
                                'value' => ['value' => $agent->agent_name]
                            ],
                            [
                                'key' => ['value' => 'merchant_agent_id'],
                                'value' => ['value' => $agent->id]
                            ],
                            [
                                'key' => ['value' => 'merchant_id'],
                                'value' => ['value' => $agent->merchant_id]
                            ],
                            [
                                'key' => ['value' => 'merchant_name'],
                                'value' => ['value' => $agent->merchant_name]
                            ],
                            [
                                'key' => ['value' => 'msisdn'],
                                'value' => ['value' => $agent->msisdn]
                            ],
                            [
                                'key' => ['value' => 'user_type'],
                                'value' => ['value' => $customer->user_type]
                            ],
                            [
                                'key' => ['value' => 'status'],
                                'value' => ['value' => $agent->status]
                            ]
                        ]
                    ];
                } else {
                    // If no agent found for the given msisdn
                    $response = [
                        'message' => 'No agent found for the given msisdn'
                    ];
                }
            } else {
                // If user_type is neither 'customer' nor 'merchant', handle accordingly
                $response = [
                    'message' => 'User type is neither customer nor merchant'
                ];
            }
        } else {
            // If no customer found for the given msisdn
            $response = [
                        'arguments' => []
                    ];
        }



        // Log session data
        USSDSession::create([
            'msisdn' => $msisdn,
            'language_code' => $request->languageCode,
            'session_identifier' => $request->sessionIdentifier,
            'journey_identifier' => $request->journeyIdentifier,
            'request' => json_encode($request->all()),
            'response' => json_encode($response),
        ]);

        return response()->json($response);
    }


    //loginCustomerViaApp
    // Custom method to check if a phone number exists
    public function loginCustomerViaApp(Request $request)
    {
        $request->validate([
            'arguments' => 'required|array',
            'arguments.*.key.value' => 'required|string',
            'arguments.*.value.value' => 'nullable|string',
            'languageCode' => 'required|string',
            'sessionIdentifier' => 'required|string',
            'journeyIdentifier' => 'required|string',
        ]);

        $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
        $msisdn = ltrim($msisdn, '+');  // Remove leading '+' if present to match DB format

        $passcode = $this->getArgumentValue($request->arguments, 'passcode');

        if (empty($msisdn)) {
            return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN not provided'], 200);
        }

        if (empty($passcode)) {
            return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN not provided'], 200);
        }

        // Check if customer exists by msisdn
        $customerByMsisdn = Customer::where('msisdn', $msisdn)->first();

        if (!$customerByMsisdn) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'login_customer_via_app_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Le client avec le numéro de téléphone fourni n’existe pas.']
                    ]
                ]
            ];
            Log::warning('Login failed: MSISDN not found', ['msisdn' => $msisdn]);
            return response()->json($response, 200);
        }
       
        // Now check if passcode matches
        $customer = Customer::where('msisdn', $msisdn)->where('passcode', $passcode)->where('status', 'active')->first();

        if (!$customer) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'login_customer_via_app_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Le code secret saisi est incorrect.']
                    ]
                ]
            ];
            Log::warning('Login failed: Incorrect passcode', ['msisdn' => $msisdn]);
            return response()->json($response, 200);
        }

        // Proceed with login
        if ($customer->user_type == 'customer') {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'customer_id'],
                        'value' => ['value' => $customer->id]
                    ],
                    [
                        'key' => ['value' => 'customer_first_name'],
                        'value' => ['value' => $customer->first_name]
                    ],
                    [
                        'key' => ['value' => 'customer_last_name'],
                        'value' => ['value' => $customer->last_name]
                    ],
                    [
                        'key' => ['value' => 'msisdn'],
                        'value' => ['value' => $customer->msisdn]
                    ],
                    [
                        'key' => ['value' => 'date_of_birth'],
                        'value' => ['value' => $customer->date_of_birth]
                    ],
                    [
                        'key' => ['value' => 'user_type'],
                        'value' => ['value' => $customer->user_type]
                    ],
                    [
                        'key' => ['value' => 'customer_status'],
                        'value' => ['value' => $customer->status]
                    ],
                    [
                        'key' => ['value' => 'customer_registration_date'],
                        'value' => ['value' => $customer->created_at->toDateTimeString()]
                    ]
                ]
            ];

             Log::info('Customer Login App user:', [
            'date' => $response
        ]);


        } elseif ($customer->user_type == 'merchant_agent') {
            $agent = Agent::where('msisdn', $msisdn)->first();

            if ($agent) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'merchant_agent_name'],
                            'value' => ['value' => $agent->agent_name]
                        ],
                        [
                            'key' => ['value' => 'merchant_agent_id'],
                            'value' => ['value' => $agent->id]
                        ],
                        [
                            'key' => ['value' => 'merchant_id'],
                            'value' => ['value' => $agent->merchant_id]
                        ],
                        [
                            'key' => ['value' => 'merchant_name'],
                            'value' => ['value' => $agent->merchant_name]
                        ],
                        [
                            'key' => ['value' => 'msisdn'],
                            'value' => ['value' => $agent->msisdn]
                        ],
                        [
                            'key' => ['value' => 'user_type'],
                            'value' => ['value' => $customer->user_type]
                        ],
                        [
                            'key' => ['value' => 'status'],
                            'value' => ['value' => $agent->status]
                        ]
                    ]
                ];


                Log::info('Agent Login App user:', [
            'date' => $response
        ]);


            } else {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'login_customer_via_app_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Aucun agent n’est enregistré avec ce numéro de téléphone']
                        ]
                    ]
                ];
                Log::warning('Login failed: Agent not found', ['msisdn' => $msisdn]);
                return response()->json($response, 200);
            }
        } else {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'login_customer_via_app_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Unknown user type.']
                    ]
                ]
            ];
            Log::warning('Login failed: Unknown user type', ['msisdn' => $msisdn, 'user_type' => $customer->user_type]);
            return response()->json($response, 200);
        }

        // Log session data
        USSDSession::create([
            'msisdn' => $msisdn,
            'language_code' => $request->languageCode,
            'session_identifier' => $request->sessionIdentifier,
            'journey_identifier' => $request->journeyIdentifier,
            'request' => json_encode($request->all()),
            'response' => json_encode($response),
        ]);

        return response()->json($response);
    }








    //Register new customer 

    public function registerCustomer(Request $request)
    {
        // Validate the request structure
        $validator = Validator::make($request->all(), [
            'arguments' => 'required|array',
            'arguments.*.key.value' => 'required|string',
            'arguments.*.value.value' => 'nullable|string',
            'languageCode' => 'required|string',
            'sessionIdentifier' => 'required|string',
            'journeyIdentifier' => 'required|string',
        ]);

        if ($validator->fails()) {
            $response = ['error' => $validator->errors()];
            Log::error('Customer registration failed: Validation errors', $response);
            return response()->json($response, 200);
        }

        // Extract values
        $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
        $firstName = $this->getArgumentValue($request->arguments, 'customer_first_name');
        $lastName = $this->getArgumentValue($request->arguments, 'customer_last_name');
        $gender = $this->getArgumentValue($request->arguments, 'gender');
        $dateOfBirth = $this->getArgumentValue($request->arguments, 'date_of_birth');
        $passcode = $this->generateOtp();

        // Validate first name
        if (!$firstName || strlen($firstName) < 3 || ctype_digit($firstName)) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Un prenom valide doit comporter un minimum de trois caracteres.']
                    ]
                ]
            ];
            Log::warning('Customer registration failed: Invalid first name', $response);
            return response()->json($response, 200);
        }

        // Validate last name
        if (!$lastName || strlen($lastName) < 3 || ctype_digit($lastName)) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Nom de famille valide doit comporter un minimum de trois caracteres.']
                    ]
                ]
            ];
            Log::warning('Customer registration failed: Invalid last name', $response);
            return response()->json($response, 200);
        }

        /*

        // Validate date of birth (should be in YYYYMMDD format)
        if ($dateOfBirth && !preg_match('/^\d{8}$/', $dateOfBirth)) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Merci de respecter le format suivant : AAAAMMJJ']
                    ]
                ]
            ];
            Log::warning('Customer registration failed: Invalid date of birth', $response);
            return response()->json($response, 200);
        }
        */

        /*

        // Validate date of birth
        if ($dateOfBirth) {
            if (preg_match('/^\d{4}$/', $dateOfBirth)) {
                // If only the year is provided (YYYY), convert it to YYYY0101
                $dateOfBirth = $dateOfBirth . '0101';
            } elseif (!preg_match('/^\d{8}$/', $dateOfBirth)) {
                // If input is not in YYYYMMDD format, return error
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'register_customer_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Merci de respecter le format suivant : AAAAMMJJ']
                        ]
                    ]
                ];
                Log::warning('Customer registration failed: Invalid date of birth', $response);
                return response()->json($response, 200);
            }
        }
        */


        // Log received parameters after validation
        Log::info('Received registration parameters:', [
            'msisdn' => $msisdn,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => $gender,
            'date_of_birth' => $dateOfBirth
        ]);

        // Check if msisdn already exists
        if (Customer::where('msisdn', $msisdn)->exists()) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'The msisdn already exists']
                    ]
                ]
            ];
            Log::warning('Customer registration failed: MSISDN already exists', $response);
            return response()->json($response, 200);
        }

        // Create a new customer
        $customer = Customer::create([
            'msisdn' => $msisdn,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => $gender,
            'date_of_birth' => $dateOfBirth,
            'passcode' => $passcode,
            'registration_date' => now(),
            'user_type' => 'customer',
            'status' => 'active',
            'created_at' => now(),
        ]);

        // Prepare success response
        $response = [
            'arguments' => [
                [
                    'key' => ['value' => 'register_customer_result'],
                    'value' => ['value' => 'SUCCEEDED']
                ]
            ]
        ];

        // Log the final success response
        Log::info('Customer registration succeeded:', $response);

        // Log session data
        $this->logSessionData($request, $response);

        return response()->json($response, 200);
    }

    public function registerCustomerViaApp(Request $request)
    {
        // Validate the request structure
        $validator = Validator::make($request->all(), [
            'arguments' => 'required|array',
            'arguments.*.key.value' => 'required|string',
            'arguments.*.value.value' => 'nullable|string',
            'languageCode' => 'required|string',
            'sessionIdentifier' => 'required|string',
            'journeyIdentifier' => 'required|string',
        ]);

        if ($validator->fails()) {
            $response = ['error' => $validator->errors()];
            Log::error('Customer registration failed: Validation errors', $response);
            return response()->json($response, 200);
        }

        // Extract values
        $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
        $msisdn = ltrim($msisdn, '+');  // Remove leading '+' if present to match DB format
        $firstName = $this->getArgumentValue($request->arguments, 'customer_first_name');
        $lastName = $this->getArgumentValue($request->arguments, 'customer_last_name');
        $gender = $this->getArgumentValue($request->arguments, 'gender');
        $dateOfBirth = $this->getArgumentValue($request->arguments, 'date_of_birth');
        $passcode = $this->getArgumentValue($request->arguments, 'passcode');

        // Validate first name
        if (!$firstName || strlen($firstName) < 3 || ctype_digit($firstName)) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Un prenom valide doit comporter un minimum de trois caracteres.']
                    ]
                ]
            ];
            Log::warning('Customer registration failed: Invalid first name', $response);
            return response()->json($response, 200);
        }

        // Validate last name
        if (!$lastName || strlen($lastName) < 3 || ctype_digit($lastName)) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Nom de famille valide doit comporter un minimum de trois caracteres.']
                    ]
                ]
            ];
            Log::warning('Customer registration failed: Invalid last name', $response);
            return response()->json($response, 200);
        }

        //Only MTN Numbers accepted

        if (!str_starts_with($msisdn, '24206')) {
        $response = [
            'arguments' => [
                [
                    'key' => ['value' => 'register_customer_result'],
                    'value' => ['value' => 'FAILED']
                ],
                [
                    'key' => ['value' => 'failure_reason'],
                    'value' => ['value' => 'Seuls les numéros MTN sont autorisés.']
                ]
            ]
        ];

        Log::warning('Customer registration failed: Non-MTN number attempted', $response);
        return response()->json($response, 200);
    }

        /*

        // Validate date of birth (should be in YYYYMMDD format)
        if ($dateOfBirth && !preg_match('/^\d{8}$/', $dateOfBirth)) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Merci de respecter le format suivant : AAAAMMJJ']
                    ]
                ]
            ];
            Log::warning('Customer registration failed: Invalid date of birth', $response);
            return response()->json($response, 200);
        }
        */

        /*

        // Validate date of birth
        if ($dateOfBirth) {
            if (preg_match('/^\d{4}$/', $dateOfBirth)) {
                // If only the year is provided (YYYY), convert it to YYYY0101
                $dateOfBirth = $dateOfBirth . '0101';
            } elseif (!preg_match('/^\d{8}$/', $dateOfBirth)) {
                // If input is not in YYYYMMDD format, return error
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'register_customer_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Merci de respecter le format suivant : AAAAMMJJ']
                        ]
                    ]
                ];
                Log::warning('Customer registration failed: Invalid date of birth', $response);
                return response()->json($response, 200);
            }
        }
        */


        // Log received parameters after validation
        Log::info('Received registration parameters:', [
            'msisdn' => $msisdn,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => $gender,
            'date_of_birth' => $dateOfBirth
        ]);

        
        // Check if msisdn already exists with status = pending
        $existing = Customer::where('msisdn', $msisdn)->where('status', 'pending');

        if ($existing->exists()) {
            // Delete the existing record
            $existing->delete();

            Log::info('Customer registration: Existing pending MSISDN deleted', [
                'msisdn' => $msisdn
            ]);
        }

        // Check if msisdn already exists
        if (Customer::where('msisdn', $msisdn)->where('status','active')->exists()) {
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'The msisdn already exists']
                    ]
                ]
            ];
            Log::warning('Customer registration failed: MSISDN already exists', $response);
            return response()->json($response, 200);
        }

        // Create a new customer
        $customer = Customer::create([
            'msisdn' => $msisdn,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => $gender,
            'date_of_birth' => $dateOfBirth,
            'passcode' => $passcode,
            'registration_date' => now(),
            'user_type' => 'customer',
            'status' => 'pending',
            'created_at' => now(),
        ]);

        // Prepare success response
        $response = [
            'arguments' => [
                [
                    'key' => ['value' => 'register_customer_result'],
                    'value' => ['value' => 'SUCCEEDED']
                ]
            ]
        ];

        /*


        //////////////// send SMS 1 ///////////////////////////////////////////////

                $sms_message = 'Bonjour, votre code de securite MamboPay  a usage unique est '.$passcode.'. Merci de votre confiance et a tres bientot sur MamboPay.';
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $msisdn
                ];

                Log::info('New App registration - OTP sent via SMS to:', ['receiver' => $msisdn]);

                // Send the request
                try {
                    $smsResponse = $client->post('https://sms.mtncongo.net/api/sms/', [  // Renamed to $smsResponse to avoid conflict
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $smsResponse->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 1//////////////////////////////////////////


                */

        // Log the final success response
        Log::info('Customer registration via app succeeded:', $response);

        // Log session data
        $this->logSessionData($request, $response);

        return response()->json($response, 200);
    }

    public function generateOtp($length = 4)
            {
                if ($length < 2) {
                    throw new InvalidArgumentException("Length must be at least 2 digits");
                }

                // Minimum = 10^(length-1), Maximum = (10^length) - 1
                $min = pow(10, $length - 1);
                $max = pow(10, $length) - 1;

                return (string) rand($min, $max);
            }

    public function verifyCustomerViaApp(Request $request)
    {
        // Validate the request structure
        $validator = Validator::make($request->all(), [
            'arguments' => 'required|array',
            'arguments.*.key.value' => 'required|string',
            'arguments.*.value.value' => 'nullable|string',
            'languageCode' => 'required|string',
            'sessionIdentifier' => 'required|string',
            'journeyIdentifier' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 200);
        }

        $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
        $otp = $this->getArgumentValue($request->arguments, 'otp');

        // Validate OTP
        if (empty($otp) || !preg_match('/^\d{9}$/', $otp)) {
            $response = [
                'arguments' => [
                    ['key' => ['value' => 'verify_otp_result'], 'value' => ['value' => 'FAILED']],
                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Invalid OTP']],
                ]
            ];
            Log::error('Customer verification failed: Invalid OTP', ['otp' => $otp]);
            return response()->json($response, 200);
        }

        // Prepend country code 242 to OTP
        $full_otp_with_country_code = '242' . $otp;

        // Validate full_otp_with_country_code
        if (!preg_match('/^\d{12}$/', $full_otp_with_country_code)) {
            $response = [
                'arguments' => [
                    ['key' => ['value' => 'verify_otp_result'], 'value' => ['value' => 'FAILED']],
                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Invalid OTP with country code']],
                ]
            ];
            Log::error('Customer verification failed: Invalid OTP with country code', ['full_otp_with_country_code' => $full_otp_with_country_code]);
            return response()->json($response, 200);
        }

        // Validate original msisdn
        if (empty($msisdn) || !preg_match('/^\d{12}$/', $msisdn)) {
            $response = [
                'arguments' => [
                    ['key' => ['value' => 'verify_otp_result'], 'value' => ['value' => 'FAILED']],
                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Invalid MSISDN']],
                ]
            ];
            Log::error('Customer verification failed: Invalid MSISDN', ['msisdn' => $msisdn]);
            return response()->json($response, 200);
        }

        try {
            // Find customer with the original MSISDN and pending status
            $customer = Customer::where('msisdn', $msisdn)
                ->where('status', 'pending')
                ->first();

            if (!$customer) {
                $response = [
                    'arguments' => [
                        ['key' => ['value' => 'verify_otp_result'], 'value' => ['value' => 'FAILED']],
                        ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Compte non valide ou code invalide']],
                    ]
                ];
                Log::error('Customer verification failed: Customer not found with original MSISDN', ['msisdn' => $msisdn]);
                return response()->json($response, 200);
            }

            // Check if MSISDN matches full_otp_with_country_code; if not, update the customer record
            if ($msisdn !== $full_otp_with_country_code) {
                Log::info('MSISDN does not match OTP with country code, updating customer MSISDN', [
                    'original_msisdn' => $msisdn,
                    'new_msisdn' => $full_otp_with_country_code
                ]);

                // Check if the new MSISDN is already taken by another customer
                $existingCustomer = Customer::where('msisdn', $full_otp_with_country_code)->first();
                if ($existingCustomer) {
                    $response = [
                        'arguments' => [
                            ['key' => ['value' => 'verify_otp_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Le nouveau numéro est déjà utilisé par un autre compte']],
                        ]
                    ];
                    Log::error('Customer verification failed: New MSISDN already exists', ['new_msisdn' => $full_otp_with_country_code]);
                    return response()->json($response, 200);
                }

                // Update the customer's MSISDN
                $customer->update([
                    'msisdn' => $full_otp_with_country_code
                ]);
            }

            // Update customer status to active and clear OTP
            $customer->update([
                'status' => 'active',
                'otp' => null, // Clear OTP after successful verification
            ]);

            // Prepare success response with customer details
            $response = [
                'arguments' => [
                    ['key' => ['value' => 'verify_otp_result'], 'value' => ['value' => 'SUCCEEDED']],
                    ['key' => ['value' => 'id'], 'value' => ['value' => $customer->id]],
                    ['key' => ['value' => 'msisdn'], 'value' => ['value' => $customer->msisdn]],
                    ['key' => ['value' => 'firstName'], 'value' => ['value' => $customer->first_name]],
                    ['key' => ['value' => 'lastName'], 'value' => ['value' => $customer->last_name]],
                    ['key' => ['value' => 'gender'], 'value' => ['value' => $customer->gender]],
                    ['key' => ['value' => 'status'], 'value' => ['value' => $customer->status]],
                    ['key' => ['value' => 'user_type'], 'value' => ['value' => $customer->user_type]],
                ]
            ];

            Log::info('Customer verification succeeded:', ['msisdn' => $customer->msisdn, 'response' => $response]);
            $this->logSessionData($request, $response);

            return response()->json($response, 200);
        } catch (\Exception $e) {
            $response = [
                'arguments' => [
                    ['key' => ['value' => 'verify_otp_result'], 'value' => ['value' => 'FAILED']],
                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Server error: ' . $e->getMessage()]],
                ]
            ];
            Log::error('Customer verification failed: Server error', ['msisdn' => $msisdn, 'error' => $e->getMessage()]);
            return response()->json($response, 200);
        }
    }


    // New endpoint to search vouchers by msisdn and aggregate amounts
    public function searchByMsisdn($msisdn)
    {
        $vouchers = CustomerVoucher::select('voucher_name', DB::raw('SUM(amount) as total_amount'))
            ->where('msisdn', $msisdn)
            ->groupBy('voucher_name')
            ->get();

        if ($vouchers->isEmpty()) {
            return response()->json(['message' => 'No vouchers found for the given MSISDN'], 200);
        }

        return response()->json($vouchers);
    }

    /**
     * Get customer voucher by ID.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function getCustomerVoucherById($id)
    {
        $voucher = CustomerVoucher::find($id);

        if (!$voucher) {
            return response()->json(['message' => 'Voucher not found'], 200);
        }

        return response()->json($voucher);
    }

    /**
     * Get customer voucher by voucher code.
     *
     * @param  string  $voucher_code
     * @return \Illuminate\Http\Response
     */


    public function createVoucherTxnSummary(Request $request)
    {
        $request->validate([
            'arguments' => 'required|array',
            'arguments.*.key.value' => 'required|string',
            'arguments.*.value.value' => 'nullable|string',
            'languageCode' => 'required|string',
            'sessionIdentifier' => 'required|string',
            'journeyIdentifier' => 'required|string',
        ]);

        // Extract data from the request
        $arguments = collect($request->input('arguments'));
        $operationName = $arguments->where('key.value', 'operation_name')->first()['value']['value'];
        $msisdn = $arguments->where('key.value', 'ACCOUNT_HOLDER_MSISDN')->first()['value']['value'];
        $sessionIdentifier = $request->sessionIdentifier;
        $journeyIdentifier = $request->journeyIdentifier;

        // Query the database for customer vouchers
        $customerVouchers = CustomerVoucher::where('msisdn', $msisdn)
            ->where('session_identifier', $sessionIdentifier)
            ->where('journey_identifier', $journeyIdentifier)
            ->where('status', 'pending') //voucher summary is only pending before it is committed and status changed to active.
            ->get();

        // Build the response arguments
        $responseArguments = [];
        $responseArguments[] = [
            'key' => ['value' => 'operation_name'],
            'value' => ['value' => $operationName]
        ];

        foreach ($customerVouchers as $voucher) {
            $responseArguments[] = [
                'key' => ['value' => 'voucher_id'],
                'value' => ['value' => (string)$voucher->voucher_id]
            ];
            $responseArguments[] = [
                'key' => ['value' => 'voucher_name'],
                'value' => ['value' => $voucher->voucher_name]
            ];
            $responseArguments[] = [
                'key' => ['value' => 'voucher_code'],
                'value' => ['value' => $voucher->voucher_code]
            ];
            $responseArguments[] = [
                'key' => ['value' => 'amount'],
                'value' => ['value' => $voucher->amount]
            ];
            $responseArguments[] = [
                'key' => ['value' => 'status'],
                'value' => ['value' => $voucher->status]
            ];
        }

        // Check if vouchers exist
        $exists = $customerVouchers->isNotEmpty() ? 'true' : 'false';

        $responseArguments[] = [
            'key' => ['value' => 'exists'],
            'value' => ['value' => $exists]
        ];

        // Prepare the response
        $response = [
            'arguments' => $responseArguments
        ];

        // Log the request and response
        USSDSession::create([
            'msisdn' => $msisdn,
            'language_code' => $request->languageCode,
            'session_identifier' => $sessionIdentifier,
            'journey_identifier' => $journeyIdentifier,
            'request' => json_encode($request->all()),
            'response' => json_encode($response),
        ]);

        return response()->json($response, 201);
    }






    // Method to create a voucher.....in future you will just need the msisdn, voucher code, sessionidentifier and journey identifier and convert status to active
            
        public function createVoucher(Request $request)
        {
            // Step 1: Validate the input arguments
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                $response = ['error' => $validator->errors()];
                Log::info('createVoucher - Validation Failed', ['response' => $response]);
                return response()->json($response, 200);
            }

            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            // Step 2: Extract the necessary values from the request
            $customerId = $this->getArgumentValue($request->arguments, 'customer_id');
            $merchantId = $this->getArgumentValue($request->arguments, 'merchant_id');
            $voucherValidityId = $this->getArgumentValue($request->arguments, 'voucher_validity_id');
            $voucherAmount = $this->getArgumentValue($request->arguments, 'voucher_amount');
            $voucherBeneficiaryPhoneNumber = $this->getArgumentValue($request->arguments, 'voucher_beneficiary_phone_number');
            $sessionIdentifier = $request->sessionIdentifier;
            $journeyIdentifier = $request->journeyIdentifier;
            $status = 'PENDING';

            $merchant_locked = 'true';
            $locked_merchant_id = $merchantId;  

            $commission_fees = ceil(0.03 * $voucherAmount);
            $wallet_collection_fees = ceil(0.03 * $voucherAmount);
            $wallet_payout_fees = ceil(0.01 * $voucherAmount);


            $total_fees = $this->roundToNearestFiveOrZero($commission_fees + $wallet_collection_fees + $wallet_payout_fees);

            // Calculate total and round it to the nearest allowed denomination
            // Call the function properly using `$this->` since it is defined in the same class
            $voucherAmount_plus_fees = $voucherAmount + $total_fees;
           

            // Check if merchant_id contains '_ALL' and extract the numeric part before it
            if (strpos($merchantId, '_TLM') !== false) {
                $merchantId = explode('_TLM', $merchantId)[0]; // Extract everything before '_TLM'
                $merchant_locked = 'false';
                $merchantId = $locked_merchant_id; // Update merchantId with the extracted value
                $categoryId = $merchantId;
            }

                

            // Check if customer ID or merchant ID is missing
            if (!$customerId || !$merchantId) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'customer_id and merchant_id are required']
                        ]
                    ]
                ];
                Log::info('createVoucher - Missing customer_id or merchant_id', ['response' => $response]);
                return response()->json($response, 200);
            }

            if (!preg_match('/^(242)?06\d{7}$/', $voucherBeneficiaryPhoneNumber)) {  
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'create_voucher_failure_reason'],
                            'value' => ['value' => 'Desole, Le format du numero de telephone est invalide. Il doit commencer par 06 et suivi de 7 chiffres.']
                        ]
                    ]
                ];
                Log::info('createVoucher - Invalid phone number format', ['response' => $response]);
                return response()->json($response, 200);
            }



            if ($voucherAmount < 10 || $voucherAmount > 1000000) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'create_voucher_failure_reason'],
                            'value' => ['value' => 'Desole, Le montant doit etre compris entre 1 000 FCFA et 1 000 000 FCFA.']
                        ]
                    ]
                ];
                Log::info('createVoucher - wrong amount range', ['response' => $response]);
                return response()->json($response, 200);
            }

            // Check if merchant_locked is missing or invalid
            if (!isset($merchant_locked) || !in_array($merchant_locked, ['true', 'false'], true)) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'merchant_locked parameter is required and must be true or false']
                        ]
                    ]
                ];
                Log::info('createVoucher - Invalid merchant_locked parameter', ['response' => $response]);
                return response()->json($response, 200);
            }

            /*

            // Step 3: Query the voucherValidity table to get the no_of_days
            $voucherValidity = VoucherValidity::find($voucherValidityId);
            if (!$voucherValidity) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Invalid voucher_validity_id']
                        ]
                    ]
                ];
                Log::info('createVoucher - Invalid voucher_validity_id', ['response' => $response]);
                return response()->json($response, 200);
            }

            // Step 4: Calculate voucher_expiry_date (current date + no_of_days)
            $voucherExpiryDate = now()->addDays($voucherValidity->no_of_days);

            */

            $voucherValidityId = $this->getArgumentValue($request->arguments, 'voucher_validity_id');

            try {
                $voucherExpiryDate = Carbon::parse($voucherValidityId);
            } catch (\Carbon\Exceptions\InvalidFormatException $e) {
                // Step 3: Query the voucherValidity table to get the no_of_days
                $voucherValidity = VoucherValidity::find($voucherValidityId);
                if (!$voucherValidity) {
                    $response = [
                        'arguments' => [
                            [
                                'key' => ['value' => 'create_voucher_result'],
                                'value' => ['value' => 'FAILED']
                            ],
                            [
                                'key' => ['value' => 'failure_reason'],
                                'value' => ['value' => 'Invalid voucher_validity_id']
                            ]
                        ]
                    ];
                    Log::info('createVoucher - Invalid voucher_validity_id', ['response' => $response]);
                    return response()->json($response, 200);
                }
                // Step 4: Calculate voucher_expiry_date (current date + no_of_days)
                $voucherExpiryDate = now()->addDays($voucherValidity->no_of_days);
            }

            // Step 6: Retrieve customer name from the Customer model
            $customer = Customer::find($customerId);
            if (!$customer) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Invalid customer_id']
                        ]
                    ]
                ];
                Log::info('createVoucher - Invalid customer_id', ['response' => $response]);
                return response()->json($response, 200);
            }


            if (strpos($merchantId, '_TLM') === false) { // i.e if merchantID does not contain _TLM i.e Normal merchant IDs (without '_TLM')
                // Step: Retrieve the merchant using the Merchant model
                $merchant = Merchant::find($merchantId);
                
                if (!$merchant) {
                    $response = [
                        'arguments' => [
                            [
                                'key'   => ['value' => 'create_voucher_result'],
                                'value' => ['value' => 'FAILED']
                            ],
                            [
                                'key'   => ['value' => 'failure_reason'],
                                'value' => ['value' => 'Invalid merchant_id']
                            ]
                        ]
                    ];
                    Log::info('createVoucher - Invalid merchant_id', ['response' => $response]);
                    return response()->json($response, 200);
                }
            }



            
            
            if (strpos($merchantId, '_TLM') !== false) {                
                $categoryId = $merchantId;
            }else{
                 $categoryId = $merchant->category_id;
            }

            if (!$categoryId) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Merchant does not have a category_id']
                        ]
                    ]
                ];
                Log::info('createVoucher - Merchant missing category_id', ['response' => $response]);
                return response()->json($response, 200);
            }

            // Step 6 (continued): Retrieve voucher category from VoucherCategory model
            $voucher = VoucherCategory::find($categoryId);
            if (!$voucher) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED']
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Invalid category_id']
                        ]
                    ]
                ];
                Log::info('createVoucher - Invalid category_id', ['response' => $response]);
                return response()->json($response, 200);
            }

            $customerName = $customer->first_name . ' ' . $customer->last_name;

            // Step 7: Auto-generate a unique voucher code and unique external txn id
            $voucherCode = $this->generateUniqueVoucherCode();
            $xReferenceId = Uuid::uuid4()->toString();

            // Preprocess the phone number
            if (isset($voucherBeneficiaryPhoneNumber)) {
                // Get the last 9 digits of the phone number
                $lastNineDigits = substr($voucherBeneficiaryPhoneNumber, -9);
                // Append '242' to the extracted digits
                $formattedPhoneNumber = '242' . $lastNineDigits;
            } else {
                $formattedPhoneNumber = null; // Handle the case where the phone number is not set
            }

            // Log the creation request details before creating the voucher
            Log::info('createVoucher - Creating customer voucher', [
                'payload' => [
                    'customer_id'           => $customerId,
                    'customer_name'         => $customerName,
                    'receiver_msisdn'       => $voucherBeneficiaryPhoneNumber,
                    'formatted_phone_number'=> $formattedPhoneNumber,
                    'voucher_code'          => $voucherCode,
                    'voucher_amount'        => $voucherAmount,
                    'external_txn_id'       => $xReferenceId,
                    'payment_method'        => 'MobileMoney',
                    'payment_provider'      => 'MTN CongoBrazzaville',
                    'merchant_locked'       => $merchant_locked,
                    'locked_merchant_id'    => $locked_merchant_id,
                    'commission_fees'     => $commission_fees,
                    'wallet_collection_fees'=> $wallet_collection_fees,
                    'wallet_payout_fees' => $wallet_payout_fees,
                    'total_fees'  => $total_fees,
                ]
            ]);

            // Step 8: Create a new customer voucher with the additional fields
            $customerVoucher = CustomerVoucher::create([
                'customer_id'         => $customerId,
                'customer_name'       => $customerName,
                'receiver_msisdn'     => $formattedPhoneNumber, // Use the formatted phone number
                'voucher_name'        => $voucher->category_name,
                'coupon_name'         => $voucher->coupon_name,
                'voucher_id'          => $voucher->id,
                'voucher_code'        => $voucherCode,
                'amount'              => $voucherAmount,
                'payment_method'      => 'MobileMoney',
                'payment_provider'    => 'MTN CongoBrazzaville',
                'external_txn_id'     => $xReferenceId,
                'transaction_status'  => 'PENDING',
                'status'              => $status,
                'merchant_locked'     => $merchant_locked, // true or false
                'locked_merchant_id'  => $locked_merchant_id, // only works in case merchant_locked is true
                'session_identifier'  => $sessionIdentifier,
                'journey_identifier'  => $journeyIdentifier,
                'merchant_name' => (strpos($merchantId, '_TLM') !== false) ? 'Tous Les Merchands' : $merchant->merchant_name, 
                'voucher_expiry_date' => $voucherExpiryDate,
                'sender_msisdn'       => $msisdn,
                'merchant_id' => (strpos($merchantId, '_TLM') !== false) ? 1 : $merchantId, //assign id = 1 if Tous Les Merchands else maintain original
                'status_message'      => 'En attente de paiement',
                'commission_fees'     => $commission_fees,
                'wallet_collection_fees'=> $wallet_collection_fees,
                'wallet_payout_fees' => $wallet_payout_fees,
                'total_fees'  => $total_fees,
            ]);

            // Step 9: Fetch the newly created voucher record from the database to ensure all fields are up-to-date
            $createdVoucher = CustomerVoucher::find($customerVoucher->id);

            // Prepare the response in the key-value format including the voucher ID
            $responseArguments = [
                [
                    'key'   => ['value' => 'create_voucher_result'],
                    'value' => ['value' => 'SUCCEEDED']
                ],
                [
                    'key'   => ['value' => 'voucher_id'],
                    'value' => ['value' => $createdVoucher->id]  // Include the voucher ID
                ],
                [
                    'key'   => ['value' => 'voucher_expiry_date'],
                    'value' => ['value' => $createdVoucher->voucher_expiry_date]
                ],
                [
                    'key'   => ['value' => 'voucher_status'],
                    'value' => ['value' => $createdVoucher->status]
                ],
                [
                    'key'   => ['value' => 'status_message'],
                    'value' => ['value' => $createdVoucher->status_message]
                ],
                [
                    'key'   => ['value' => 'receiver_msisdn'],
                    'value' => ['value' => $createdVoucher->receiver_msisdn]
                ],
                [
                    'key'   => ['value' => 'customer_name'],
                    'value' => ['value' => $createdVoucher->customer_name]
                ],
                [
                    'key'   => ['value' => 'merchant_locked'],
                    'value' => ['value' => $createdVoucher->merchant_locked]
                ]
            ];

            // Log the successful voucher creation
            Log::info('createVoucher - Voucher created successfully', [
                'voucher_id'          => $createdVoucher->id,
                'voucher_code'        => $createdVoucher->voucher_code,
                'voucher_expiry_date' => $createdVoucher->voucher_expiry_date,
                'status'              => $createdVoucher->status
            ]);

            
            // Initiate MobileMoney Payment
            // Dispatch the job with the necessary parameters
            SendMoMoApiRequest::dispatch($msisdn, $voucherAmount_plus_fees, $xReferenceId);
            // Dispatch the CheckTransactionStatus job to monitor the transaction
            CheckTransactionStatus::dispatch($xReferenceId);            

            // Step 11: Prepare and log the USSD response
            $response = ['arguments' => $responseArguments];
            Log::info('createVoucher - Final Response', $response);
            return response()->json($response);
        }

        // Helper method to get the value of a specific argument
        protected function getArgumentValue($arguments, $key)
        {
            foreach ($arguments as $argument) {
                if ($argument['key']['value'] === $key) {
                    return $argument['value']['value'];
                }
            }
            return null;
        }

               




        // Method to get a customer voucher by ID
        public function getVoucherByID(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()], 200);
            }

            $voucherID = $this->getArgumentValue($request->arguments, 'VOUCHER_ID');
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            if (!$voucherID || !$msisdn) {
                return response()->json(['error' => 'VOUCHER_ID and ACCOUNT_HOLDER_MSISDN are required'], 200);
            }

            // Calculate the total amount of all active vouchers with the given voucher ID and MSISDN
            $totalAmount = CustomerVoucher::where('voucher_id', $voucherID)
                ->where('msisdn', $msisdn)
                ->where('status', 'active')
                ->sum('amount');

            $voucher = CustomerVoucher::where('voucher_id', $voucherID)
                ->where('msisdn', $msisdn)
                ->where('status', 'active')
                ->first();

            if (!$voucher) {
                return response()->json(['error' => 'Voucher not found'], 200);
            }

            $voucher_name = $voucher->voucher_name;

            // Format the response in the key-value format
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'voucher_id'],
                        'value' => ['value' => $voucherID]
                    ],
                    [
                        'key' => ['value' => 'msisdn'],
                        'value' => ['value' => $msisdn]
                    ],
                    [
                        'key' => ['value' => 'voucher_name'],
                        'value' => ['value' => $voucher_name]
                    ],
                    [
                        'key' => ['value' => 'status'],
                        'value' => ['value' => $voucher->status]  // Use the actual status from the voucher
                    ],
                    [
                        'key' => ['value' => 'status_message'],
                        'value' => ['value' => $voucher->status_message]  // Use the actual status from the voucher
                    ],
                    [
                        'key' => ['value' => 'amount'],
                        'value' => ['value' => $totalAmount]
                    ],
                ]
            ];

            // Log the session data
            $this->logSessionData($request, $response);

            return response()->json($response);
        }




        // Log session data
        protected function logSessionData(Request $request, $response)
        {
            USSDSession::create([
                'msisdn' => $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN'),
                'language_code' => $request->languageCode,
                'session_identifier' => $request->sessionIdentifier,
                'journey_identifier' => $request->journeyIdentifier,
                'request' => json_encode($request->all()),
                'response' => json_encode($response),
            ]);
        }




// Method to get a customer voucher by Voucher Code

        public function getCustomerVoucherByCode(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                $response = response()->json(['error' => $validator->errors()], 200);
                \Log::info('Validation failed response', ['response' => $response->getContent()]);
                return $response;
            }

            $voucherCode = $this->getArgumentValue($request->arguments, 'voucher_code');
            $agentMsisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            // Check if the agent exists in the agents table
            $agent = Agent::where('msisdn', $agentMsisdn)->first();
            if (!$agent) {
                $responseData = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'get_customer_voucher_by_code_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'MSISDN is not an Agent'],
                        ]
                    ]
                ];
                $response = response()->json($responseData, 200);
                \Log::info('Agent not found response', ['response' => $response->getContent()]);
                return $response;
            }

            if (!$voucherCode) {
                $response = response()->json(['error' => 'voucher_code is required'], 200);
                \Log::info('Voucher code missing response', ['response' => $response->getContent()]);
                return $response;
            }

            // Retrieve the voucher by code and MSISDN
            $voucher = CustomerVoucher::where('voucher_code', $voucherCode)
                ->where('status', 'active')
                ->first();

            if (!$voucher) {
                $responseData = [
                    'arguments' => [  
                        [
                            'key' => ['value' => 'get_customer_voucher_by_code_result'],
                            'value' => ['value' => 'VOUCHER_DOES_NOT_EXIST'],
                        ]                   
                    ]
                ];
                $response = response()->json($responseData, 200);
                \Log::info('Voucher does not exist response', ['response' => $response->getContent()]);
                return $response;
            }

            // Check if the voucher exists in the VoucherRedemption table
            $redeemedAmount = VoucherRedemption::where('voucher_code', $voucher->voucher_code)
                ->sum('amount'); // Get the total redeemed amount

            // Calculate the remaining balance
            $remainingBalance = $voucher->amount - $redeemedAmount;

            // Ensure the balance is never negative
            $remainingBalance = max($remainingBalance, 0);

            // Format the response in the key-value format
            $responseData = [
                'arguments' => [
                    [
                        'key' => ['value' => 'get_customer_voucher_by_code_result'],
                        'value' => ['value' => 'VOUCHER_EXISTS'],
                    ],
                    [
                        'key' => ['value' => 'voucher_id'],
                        'value' => ['value' => (string)$voucher->voucher_id],
                    ],
                    [
                        'key' => ['value' => 'voucher_name'],
                        'value' => ['value' => $voucher->voucher_name]
                    ],
                    [
                        'key' => ['value' => 'voucher_code'],
                        'value' => ['value' => $voucher->voucher_code]
                    ],
                    [
                        'key' => ['value' => 'beneficiary_msisdn'],
                        'value' => ['value' => $voucher->receiver_msisdn]
                    ],
                    [
                        'key' => ['value' => 'merchant_name'],
                        'value' => ['value' => $voucher->merchant_name]
                    ],
                    [
                        'key' => ['value' => 'status'],
                        'value' => ['value' => $voucher->status]
                    ],
                    [
                        'key' => ['value' => 'status_message'],
                        'value' => ['value' => $voucher->status_message]
                    ],
                    [
                        'key' => ['value' => 'amount'],
                        'value' => [
                            'value' => (strpos((string)$remainingBalance, '.00') !== false)
                                ? substr((string)$remainingBalance, 0, -3)
                                : (string)$remainingBalance
                        ],
                    ],
                ]
            ];

            return response()->json($responseData, 200);


            // Log the session data
            $this->logSessionData($request, $responseData);

            $response = response()->json($responseData);
            \Log::info('Success response', ['response' => $response->getContent()]);

            return $response;
        }



        //getOTPViaApp
        public function getOTPViaApp(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()], 200);
            }

            
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            $msisdn = ltrim($msisdn, '+');  // Remove leading '+' if present to match DB format

            // Retrieve the customer by MSISDN (now without '+')
            $customer = Customer::where('msisdn', $msisdn)
                ->where('status', 'active')
                ->first();

            if (!$customer) {
                return response()->json([
                    'arguments' => [                      
                    ]
                ], 200);
            }

            // Format the response in the key-value format
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'id'],
                        'value' => ['value' =>$customer->id],
                    ],
                    [
                        'key' => ['value' => 'msisdn'],
                        'value' => ['value' => $customer->msisdn]
                    ],
                    [
                        'key' => ['value' => 'firstName'],
                        'value' => ['value' => $customer->first_name]
                    ],
                    [
                        'key' => ['value' => 'lastName'],
                        'value' => ['value' => $customer->last_name]
                    ],
                    [
                        'key' => ['value' => 'gender'],
                        'value' => ['value' => $customer->gender]
                    ],
                    [
                        'key' => ['value' => 'status'],
                        'value' => ['value' => $customer->status]
                    ],
                    [
                        'key' => ['value' => 'user_type'],
                        'value' => ['value' => $customer->user_type] 
                    ],                    
                ]
            ];

            \Log::info('Successful app get_otp response', ['response' => $response]);

            /*

            //////////////// send SMS 1 ///////////////////////////////////////////////

                $sms_message = 'Bonjour, votre code de securite MamboPay  a usage unique est '.$customer->passcode.'. Merci de votre confiance et a tres bientot sur MamboPay.';
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $msisdn
                ];

                Log::info('New App Login - OTP sent via SMS to:', ['receiver' => $msisdn]);

                // Send the request
                try {
                    $smsResponse = $client->post('https://sms.mtncongo.net/api/sms/', [  // Renamed to $smsResponse to avoid conflict
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $smsResponse->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 1//////////////////////////////////////////

                */

            // Log the session data
            $this->logSessionData($request, $response);

            return response()->json($response);
        }



        public function getReceivedVoucherByCode(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()], 200);
            }

            $voucherCode = $this->getArgumentValue($request->arguments, 'voucher_code');
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            if (!$voucherCode || !$msisdn) {
                return response()->json(['error' => 'voucher_code is required'], 200);
            }

            // Retrieve the voucher by code and MSISDN
            $voucher = CustomerVoucher::where('voucher_code', $voucherCode)
                ->where('receiver_msisdn', $msisdn)
                ->where('status', 'active')
                ->first();

            if (!$voucher) {
                return response()->json([
                    'arguments' => [                      
                    ]
                ], 200);
            }

            // Format the response in the key-value format
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'voucher_id'],
                        'value' => ['value' => (string)$voucher->voucher_id],
                    ],
                    [
                        'key' => ['value' => 'voucher_name'],
                        'value' => ['value' => $voucher->voucher_name]
                    ],
                    [
                        'key' => ['value' => 'voucher_code'],
                        'value' => ['value' => $voucher->voucher_code]
                    ],
                    [
                        'key' => ['value' => 'sender_msisdn'],
                        'value' => ['value' => $voucher->sender_msisdn]
                    ],
                    [
                        'key' => ['value' => 'merchant_name'],
                        'value' => ['value' => $voucher->merchant_name]
                    ],
                    [
                        'key' => ['value' => 'status'],
                        'value' => ['value' => $voucher->status]
                    ],
                    [
                        'key' => ['value' => 'status_message'],
                        'value' => ['value' => $voucher->status_message]  // Use the actual status from the voucher
                    ],
                    [
                        'key' => ['value' => 'amount'],
                        'value' => [
                        'value' => (strpos((string)$voucher->amount, '.00') !== false)
                            ? substr((string)$voucher->amount, 0, -3)
                            : (string)$voucher->amount
                    ],

                    ],
                ]
            ];

            // Log the session data
            $this->logSessionData($request, $response);

            return response()->json($response);
        }




         public function getGeneratedVoucherByCode(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()], 200);
            }

            $voucherCode = $this->getArgumentValue($request->arguments, 'voucher_code');
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            if (!$voucherCode || !$msisdn) {
                return response()->json(['error' => 'voucher_code is required'], 200);
            }

            // Retrieve the voucher by code and MSISDN
            $voucher = CustomerVoucher::where('voucher_code', $voucherCode)
                ->where('sender_msisdn', $msisdn)
                ->where('status', 'active')
                ->first();

            if (!$voucher) {
                return response()->json([
                    'arguments' => [                      
                    ]
                ], 200);
            }

            // Format the response in the key-value format
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'voucher_id'],
                        'value' => ['value' => (string)$voucher->voucher_id],
                    ],
                    [
                        'key' => ['value' => 'voucher_name'],
                        'value' => ['value' => $voucher->voucher_name]
                    ],
                    [
                        'key' => ['value' => 'voucher_code'],
                        'value' => ['value' => $voucher->voucher_code]
                    ],
                    [
                        'key' => ['value' => 'beneficiary_msisdn'],
                        'value' => ['value' => $voucher->receiver_msisdn]
                    ],
                    [
                        'key' => ['value' => 'merchant_name'],
                        'value' => ['value' => $voucher->merchant_name]
                    ],
                    [
                        'key' => ['value' => 'status'],
                        'value' => ['value' => $voucher->status]
                    ],
                    [
                        'key' => ['value' => 'status_message'],
                        'value' => ['value' => $voucher->status_message]  // Use the actual status from the voucher
                    ],
                    [
                        'key' => ['value' => 'amount'],
                        'value' => [
                        'value' => (strpos((string)$voucher->amount, '.00') !== false)
                            ? substr((string)$voucher->amount, 0, -3)
                            : (string)$voucher->amount
                    ],

                    ],
                ]
            ];

            // Log the session data
            $this->logSessionData($request, $response);

            return response()->json($response);
        }







        public function getPosBalance(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()], 200);
            }

            $agent_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
       

            // Calculate sum of completed voucher redemptions
            $totalVouchersRedeemed = VoucherRedemption::where('agent_msisdn', $agent_msisdn)
                ->where('status', 'completed')
                ->sum('amount');

            // Calculate sum of completed agent payouts
            $totalPayouts = AgentPayout::where('agent_msisdn', $agent_msisdn)
                ->where('status', 'completed')
                ->sum('total_payout_amount');

            // Calculate POS Balance
            $posBalance = $totalVouchersRedeemed - $totalPayouts;

            if (!$posBalance) {
                return response()->json([
                    'arguments' => [                      
                    ]
                ], 200);
            }

            // Format the response in the key-value format
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'pos_balance'],
                        'value' => ['value' => $posBalance]
                    ]             
                ]
            ];

            // Log the session data
            $this->logSessionData($request, $response);

            return response()->json($response);
        }




        public function withdrawPosFunds(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json(['error' => $validator->errors()], 200);
            }

            // Extract values from the request
            $withdraw_amount = $this->getArgumentValue($request->arguments, 'withdraw_amount');
            $agent_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            if (!$withdraw_amount) {
                return response()->json(['error' => 'Withdraw Amount is missing.'], 200);
            }

            // Retrieve the agent
            $agent = Agent::where('msisdn', $agent_msisdn)->first();

            if (!$agent) {
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'withdraw_pos_funds'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Agent Not Found'],
                        ]
                    ]
                ], 200);
            }

            // Calculate the total balance (sum of completed redemptions)
            $totalRedemptions = VoucherRedemption::where('agent_msisdn', $agent_msisdn)
                ->where('status', 'completed')
                ->sum('amount');

            // Calculate the total payouts for the agent
            $totalPayouts = AgentPayout::where('agent_msisdn', $agent_msisdn)
                ->where('status', 'completed')
                ->sum('total_payout_amount');

            // Retrieve transaction fee percentage for withdrawals
            $transactionFee = TransactionFee::where('transaction_type', 'withdraw')
                ->where('status', 'active')
                ->first();

            if (!$transactionFee) {
                return response()->json(['error' => 'Transaction fee configuration missing.'], 200);
            }    

            // Calculate fee and the total deduction
            $feePercentage = $transactionFee->percentage_charge;
            $feeAmount = ($feePercentage / 100) * $withdraw_amount;
            

            // Calculate the current POS balance
            $POS_Balance = $totalRedemptions - $totalPayouts;

            // Calculate the redeemable amount
            $redeemable_amount = $POS_Balance - $feeAmount;

            // Calculate the total payout after the fee
            $totalPayoutAmount = $withdraw_amount + $feeAmount;  //this is the total reduced from the entire agent wallet though of this amount, withdraw_amount is deposited into the agent's Mobile Money account and $feeAmount is deposited in MamboPay's business account.

            // Check if the withdrawal amount is greater than the current balance
            if ($withdraw_amount > $redeemable_amount) {
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'withdraw_pos_funds'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Insufficient Balance'],
                        ],
                        [
                            'key' => ['value' => 'current_balance'],
                            'value' => ['value' => $POS_Balance],
                        ],
                        [
                            'key' => ['value' => 'applicable_fees'],
                            'value' => ['value' => $feeAmount],
                        ],
                    ]
                ], 200);
            }

            // Create the AgentPayout record
            $payout = AgentPayout::create([
                'merchant_name' => $agent->merchant_name,
                'merchant_id'   => $agent->merchant_id,
                'agent_name'    => $agent->agent_name,
                'agent_msisdn'  => $agent->msisdn,
                'txn_id'        => 'TXN' . now()->timestamp . rand(1000, 9999),
                'status'        => 'completed',
                'amount'        => $withdraw_amount,
                'transaction_fees' => $feeAmount,  // Store the fee amount
                'total_payout_amount' => $totalPayoutAmount, // Store the total payout after fee
            ]);


            // Format the response
            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'merchant_name'],
                        'value' => ['value' => $payout->merchant_name],
                    ],
                    [
                        'key' => ['value' => 'merchant_id'],
                        'value' => ['value' => $payout->merchant_id],
                    ],
                    [
                        'key' => ['value' => 'agent_name'],
                        'value' => ['value' => $payout->agent_name],
                    ],
                    [
                        'key' => ['value' => 'agent_msisdn'],
                        'value' => ['value' => $payout->agent_msisdn],
                    ],
                    [
                        'key' => ['value' => 'txn_id'],
                        'value' => ['value' => $payout->txn_id],
                    ],
                    [
                        'key' => ['value' => 'status'],
                        'value' => ['value' => $payout->status],
                    ],
                    [
                        'key' => ['value' => 'amount'],
                        'value' => ['value' => $payout->amount],
                    ],
                    [
                        'key' => ['value' => 'applicable_fees'],
                        'value' => ['value' => $feeAmount],
                    ],
                    [
                        'key' => ['value' => 'current_balance'],
                        'value' => ['value' => $POS_Balance - $totalPayoutAmount],
                    ],
                    [
                        'key' => ['value' => 'created_at'],
                        'value' => ['value' => $payout->created_at->format('d-m-Y h:i A')],
                    ],
                ]
            ];

            //ADD MM Payout of $withdraw_amount to the $agent_msisdn

            // Log the session data
            $this->logSessionData($request, $response);

            return response()->json($response);
        }


        public function cancelVoucher(Request $request)
        {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'error'],
                            'value' => ['value' => $validator->errors()->first()],
                        ]
                    ]
                ];
                Log::info('cancelVoucher - Validation Failed', $response);
                return response()->json($response, 200);
            }

            // Extract values from the request
            $voucherCode = $this->getArgumentValue($request->arguments, 'voucher_code');
            $customerMsisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');            

            if (!$voucherCode) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'cancel_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Coupon Code does not exist.  Merci davoir utilise MAMBOPAY'],
                        ]
                    ]
                ];
                Log::info('cancelVoucher - Missing Required Values', $response);
                return response()->json($response, 200);
            }


            $voucher = CustomerVoucher::where('voucher_code', $voucherCode)
            ->where('status', 'active')
            ->first();

            if (!$voucher) {
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'cancel_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Coupon does not exist'], // Voucher Invalid or Already Redeemed
                        ]
                    ]
                ], 200);
            }

            // Now, it's safe to access $voucher->voucher_id
            $cancelled_voucher = $voucher->update(['status'=>'cancelled']);
            

            //////////////// send SMS 1 ///////////////////////////////////////////////

            $formatted_amount = ((float)$voucher->amount == (int)$voucher->amount)
                ? (string)(int)$voucher->amount
                : (string)$voucher->amount;

                /*
                $sms_message = 'Bonjour, votre coupon '.$voucher->voucher_name.' pour la somme de  ' .$formatted_amount. ' FCFA a été annulé par ' .$voucher->sender_msisdn. '. Merci d’avoir choisi MamboPay.'; 
                */
                
                $sms_message = 'Bonjour, votre MamboPay '.$voucher->voucher_name.' reçu du ' .$voucher->sender_msisdn. ' pour la somme de ' .$formatted_amount. ' FCFA  vient d’être annulé . Mambopay vous remercie de votre confiance.';
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn = $voucher->receiver_msisdn;
                $sms_receiver_msisdn = preg_replace('/\D/', '', $sms_receiver_msisdn);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 1//////////////////////////////////////////


                //////////////// send SMS 2 ///////////////////////////////////////////////
                /*
                $sms_message2 = 'Bonjour, le coupon '.$voucher->voucher_name.' d’une valeur de '.$formatted_amount.' FCFA que vous avez acheté pour le '.$voucher->receiver_msisdn.' a été annulé. Merci d’avoir choisi MamboPay.';
                */

                $sms_message2 = 'Bonjour, votre geste d’amour '.$voucher->voucher_name.' d’une valeur de ' .$formatted_amount. ' FCFA,  effectué pour le ' .$voucher->receiver_msisdn. ' vient d’être annulé. Merci d’avoir choisi MamboPay.';
                
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn2 = $voucher->sender_msisdn;
                $sms_receiver_msisdn2 = preg_replace('/\D/', '', $sms_receiver_msisdn2);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message2,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn2
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn2]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 2//////////////////////////////////////////  


                $cancel_msisdn = $voucher->sender_msisdn;
                $cancel_amount = ((float)$voucher->amount == (int)$voucher->amount)
                                ? (string)(int)$voucher->amount
                                : (string)$voucher->amount;

                $ext_id_txn_tracker = $voucher->ext_id;


                // Dipatch Mobile Money deposit for Agents                
                MakeMobileMoneyDeposit::dispatch($cancel_msisdn, $cancel_amount, $ext_id_txn_tracker);
                // Dispatch the txn deposit status job to monitor the transaction
                CheckMobileMoneyDepositStatus::dispatch($ext_id_txn_tracker);


                // Prepare the successful response
                $response = [
                    'arguments' => [
                        [
                            'key'   => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'CANCELLED'],
                        ],
                        [
                            'key'   => ['value' => 'success_message'],
                            'value' => ['value' => 'Bon Mambopay annulé avec succès'],
                        ],
                        [
                            'key'   => ['value' => 'voucher_name'],
                            'value' => ['value' => $voucher->voucher_name],
                        ],
                        [
                            'key'   => ['value' => 'cancelled_voucher_code'],
                            'value' => ['value' => $voucher->voucher_code],
                        ],
                    ]
                ];            


                Log::info('cancelVoucher - Success Response', $response);
                return response()->json($response);
            
        }




        //redeem voucher

        public function redeemVoucher(Request $request)
        {
            try {
                $voucherCode = $request->input('voucher_code');
                $amount = (float) $request->input('amount');
                $agentMsisdn = $request->input('agent_msisdn');
                $branchId = $request->input('branch_id');

                $voucher = CustomerVoucher::where('voucher_code', $voucherCode)->first();
                if (!$voucher) {
                    return response()->json(['error' => 'Invalid voucher code.'], 404);
                }

                // Ensure amount is valid
                if ($amount <= 0 || $amount > $voucher->amount) {
                    return response()->json(['error' => 'Invalid redemption amount.'], 400);
                }

                // Get merchant & branch info (if any)
                $agent = $voucher->merchant;
                $branch = $branchId ? $agent->branches()->find($branchId) : null;
                $collection_msisdn = $branch ? $branch->collection_msisdn : $agent->collection_msisdn;

                // Generate tracking IDs
                $ext_id_txn_tracker = Uuid::uuid4()->toString();
                $txn_id = $this->generateTransactionId();

                // Create a pending voucher redemption record
                VoucherRedemption::create([
                    'voucher_name' => $voucher->voucher_name,
                    'voucher_id' => $voucher->id,
                    'voucher_code' => $voucher->voucher_code,
                    'amount' => $amount,
                    'collection_msisdn' => $collection_msisdn,
                    'merchant_name' => $agent->merchant_name,
                    'merchant_id' => $agent->merchant_id,
                    'agent_name' => $agent->agent_name ?? 'N/A',
                    'agent_msisdn' => $agentMsisdn,
                    'txn_id' => $txn_id,
                    'ext_id' => $ext_id_txn_tracker,
                    'status' => 'PAYOUT_PENDING',
                ]);

                // Dispatch mobile money payout request
                MakeMobileMoneyDeposit::dispatch($collection_msisdn, $amount, $ext_id_txn_tracker);

                // Schedule a status check
                CheckMobileMoneyDepositStatus::dispatch($ext_id_txn_tracker)->delay(now()->addSeconds(30));

                // Respond immediately
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'PROCESSING'],
                        ],
                        [
                            'key' => ['value' => 'success_message'],
                            'value' => ['value' => 'Votre demande de rédemption est en cours de traitement.'],
                        ],
                    ]
                ], 200);

            } catch (\Exception $e) {
                Log::error('Error in redeemVoucher: ' . $e->getMessage());
                return response()->json(['error' => 'Une erreur est survenue.'], 500);
            }
        }

        

        //Redeem Voucher via 3PP App
        public function redeemVoucherViaApp(Request $request)
        {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'arguments' => 'required|array',
                'arguments.*.key.value' => 'required|string',
                'arguments.*.value.value' => 'nullable|string',
                'languageCode' => 'required|string',
                'sessionIdentifier' => 'required|string',
                'journeyIdentifier' => 'required|string',
            ]);

            if ($validator->fails()) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'error'],
                            'value' => ['value' => $validator->errors()->first()],
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Validation Failed', $response);
                return response()->json($response, 200);
            }

            // Extract values from the request  
            $ext_reference_id = $this->getArgumentValue($request->arguments, 'ext_reference_id');          
            $agentCode = $this->getArgumentValue($request->arguments, 'agent_code');
            $amount = $this->getArgumentValue($request->arguments, 'redeem_amount');
            $voucherCode = $this->getArgumentValue($request->arguments, 'voucher_code');
            $xReferenceId = Uuid::uuid4()->toString();

            if (!$agentCode || !$amount || !$voucherCode || !$ext_reference_id) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Ce coupon a deja ete entierement utilise et presente un solde nul.  Merci davoir utilise MAMBOPAY'],
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Missing Required Values', $response);
                return response()->json($response, 200);
            }

            // Check if the agent exists in the agents table
            $agent = Agent::where('agent_code', $agentCode)->first();
            if (!$agent) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'code invalide ou agent non autorisé'], // Agent not found AGENT_NOT_ALLOWED
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Agent Not Found', $response);
                return response()->json($response, 200);
            }

            $ext_id_check = VoucherRedemption::where('ext_tracking_id', $ext_reference_id)->exists();
            if ($ext_id_check) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'DUPLICATE_EXTERNAL_TXN_REFERENCE'], // Agent not found
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Duplicate external txn reference', $response);
                return response()->json($response, 200);
            }

            // Find the expired voucher by checking for the modified code
            $expired_voucher = CustomerVoucher::where('voucher_code', $voucherCode)
                ->where('current_state', 'expired')
                ->first();

            if ($expired_voucher) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Coupon expire, nous ne pouvons traiter votre demande'], // Expired
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Voucher Expired', $response);
                return response()->json($response, 200);
            }



            // Find the active voucher by code
            $fully_redeemed_voucher = CustomerVoucher::where('voucher_code', $voucherCode)
                ->where('status', 'active')
                ->where('current_state', 'fully_redeemed')
                ->first();

            if ($fully_redeemed_voucher) {
                // Fetch the most recent redemption date for the voucher
                $redeemed_date = VoucherRedemption::where('voucher_code', $fully_redeemed_voucher->voucher_code)
                    ->latest()  // Get the most recent redemption
                    ->value('created_at'); // Retrieve the 'created_at' field only
                
                // Format the redeemed_date to DD-MM-YYYY HH:MM:SS format
                $redeemed_date = \Carbon\Carbon::parse($redeemed_date)->format('d-m-Y H:i:s');

                // Prepare the failure response with the formatted redemption date
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Coupon deja encaisse depuis le ' . $redeemed_date], // Voucher Invalid or Already Redeemed
                        ]
                    ]
                ];
                
                // Log the failure
                Log::info('redeemVoucher - Voucher already FULLY_REDEEMED', $response);
                
                // Return the failure response
                return response()->json($response, 200);
            }


            // Find the active voucher by code
            $partially_redeemed_voucher = CustomerVoucher::where('voucher_code', $voucherCode)
                ->where('status', 'active')
                ->where('current_state', 'partially_redeemed')
                ->first();

            if ($partially_redeemed_voucher) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Code invalide, Le coupon a deja ete partiellement utilise. Veuillez utiliser le nouveau code recu.'], // Voucher Invalid or Already Redeemed
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Voucher already PARTIALLY_REDEEMED', $response);
                return response()->json($response, 200);
            }

            // Check if the voucher is expired
            // Find the active voucher by code
            $fully_redeemed_voucher = CustomerVoucher::where('voucher_code', $voucherCode)
                ->where('status', 'active')
                ->where('current_state', 'fully_redeemed')
                ->first();

            if ($fully_redeemed_voucher) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Coupon expire, nous ne pouvons traiter votre demande'], // Voucher Invalid or Already Redeemed
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Voucher already FULLY_REDEEMED', $response);
                return response()->json($response, 200);
            }


            $voucher = CustomerVoucher::where('voucher_code', $voucherCode)
            ->where('status', 'active')
            ->where('current_state', 'active')
            ->first();

            if (!$voucher) {
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Coupon does not exist'], // Voucher Invalid or Already Redeemed
                        ]
                    ]
                ], 200);
            }

            // Now, it's safe to access $voucher->voucher_id
            $voucherId = $voucher->voucher_id;

            // Check if the voucher is allowed for the agent's merchant
            $merchantId = $agent->merchant_id;

            $Voucher_isLocked = CustomerVoucher::where('merchant_locked', 'true')
                            ->where('voucher_code', $voucherCode)
                            ->where('status', 'active')
                            ->exists();

            if ($Voucher_isLocked) {
                $isAllowedMerchant = CustomerVoucher::where('merchant_id', $merchantId)
                            ->where('merchant_locked', 'true')
                            ->where('voucher_code', $voucherCode)
                            ->where('status', 'active')
                            ->exists();

                if (!$isAllowedMerchant) {
                    $response = [
                        'arguments' => [
                            [
                                'key' => ['value' => 'redeem_voucher_result'],
                                'value' => ['value' => 'code invalide ou agent non autorisé'], // Agent not allowed to redeem AGENT_NOT_ALLOWED
                            ]
                        ]
                    ];
                    Log::info('redeemVoucher - Voucher Locked and Agent Not Allowed', $response);
                    return response()->json($response, 200);
                }
            } 

            // Ensure the redemption amount does not exceed the voucher balance
            if ($amount > $voucher->amount) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Le montant utilisé ne peut pas dépasser le solde disponible sur votre bon Mambopay.'],
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Redemption Amount Exceeds Voucher Balance', $response);
                return response()->json($response, 200);
            }

            $newVoucherCode = null; // Initialize newVoucherCode
            $newVoucherAmount = null; // Initialize newVoucherAmount

            // Get the current timestamp in milliseconds
            $timestampMillis = round(microtime(true) * 1000);
            

            $branch = MerchantBranch::find($agent->branch_id);

            // Check if branch is null or if collection_msisdn is null
            if (!$branch || $branch->collection_msisdn === null) {
                // Return a failure response
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'There is no Collection Number Configured for this Agent'],
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Missing Branch or Collection MSISDN', [
                    'branch_id' => $agent->branch_id,
                    'branch' => $branch
                ]);
                return response()->json($response, 200);
            }

            // Safe to access collection_msisdn now
            $collection_msisdn = $branch->collection_msisdn;



            if ($amount == $voucher->amount) {
                // Fully redeemed
                $voucher->current_state = 'fully_redeemed';
                $voucher->voucher_code = $voucher->voucher_code;
                $voucher->payment_method = 'MTN Mobile Money';
                $voucher->payment_provider = 'MTN CongoBrazzaville';
                $voucher->transaction_status = 'fully redeemed ' . $amount;
                $voucher->merchant_msisdn = $agent->msisdn;
                $voucher->merchant_name = $agent->merchant_name;
                $voucher->agent_msisdn = $agent->msisdn;
                $voucher->agent_name = $agent->agent_name;
                $voucher->status_message = 'Utilise';
                $voucher->save();

                $ext_id_txn_tracker = Uuid::uuid4()->toString();

                // Record the redemption transaction
                VoucherRedemption::create([
                    'voucher_name'   => $voucher->voucher_name,
                    'voucher_id'     => $voucher->voucher_id,
                    'voucher_code'   => $voucher->voucher_code,
                    'amount'         => $amount,
                    'collection_msisdn' => $branch ? $branch->collection_msisdn : null, // Fetch from MerchantBranch
                    'merchant_name'  => $agent->merchant_name,
                    'merchant_id'    => $agent->merchant_id,
                    'agent_name'     => $agent->agent_name,
                    'agent_msisdn'   => $agent->msisdn,
                    'txn_id'         => $this->generateTransactionId(), //this is the id from the 3PP service provider $ext_reference_id
                    'ext_id'         => $ext_id_txn_tracker,
                    'ext_tracking_id'=> $ext_reference_id,    //this is the id from the 3PP service provider
                    'status'         => 'completed',
                ]);

                $newVoucherCode = 'N/A'; // No new voucher code for full redemption
                $newVoucherAmount = 'N/A'; // No new voucher amount for full redemption
                $redeemVoucherResult = 'REDEEMED';

                // Dipatch Mobile Money deposit for Agents                
                MakeMobileMoneyDeposit::dispatch($collection_msisdn, $amount, $ext_id_txn_tracker);
                // Dispatch the txn deposit status job to monitor the transaction
                CheckMobileMoneyDepositStatus::dispatch($ext_id_txn_tracker);



                //////////////// send SMS 1 ///////////////////////////////////////////////

                //$sms_message = 'Bonjour, vous avez utilisé la totalité de votre coupon '.$voucher->voucher_name.' pour la somme de  ' .$amount. ' FCFA. Merci d’avoir choisi MamboPay.'; 

                $sms_message = 'Bravo! Vous venez d’apporter un sourire au  '.$voucher->sender_msisdn.' . Votre geste d’amour '.$voucher->voucher_name.' à été entièrement utilisé pour un montant de ' .$amount. ' FCFA.  MamboPay vous  en félicite.';

                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn = $voucher->receiver_msisdn;
                $sms_receiver_msisdn = preg_replace('/\D/', '', $sms_receiver_msisdn);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 1//////////////////////////////////////////





                //////////////// send SMS 2 ///////////////////////////////////////////////

                $sms_message2 = 'Bonjour, le coupon '.$voucher->voucher_name.' que vous avez acheté pour le '.$voucher->receiver_msisdn.' vient d’être entièrement utilisé chez '.$voucher->merchant_name.' pour un montant de '.$amount.' FCFA. Merci d’avoir choisi MamboPay.';
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn2 = $voucher->sender_msisdn;
                $sms_receiver_msisdn2 = preg_replace('/\D/', '', $sms_receiver_msisdn2);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message2,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn2
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn2]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 2//////////////////////////////////////////                


            } else {
                // Update the partial voucher record with the remaining balance
                $newVoucherCode = $this->generateUniqueVoucherCode();
                $newVoucherAmount = $voucher->amount - $amount; // Remaining balance
                $redeemVoucherResult = 'PARTIALLY_REDEEMED';



                CustomerVoucher::create([
                    'customer_name'         => $voucher->customer_name,
                    'receiver_msisdn'       => $voucher->receiver_msisdn,
                    'voucher_name'          => $voucher->voucher_name,
                    'voucher_expiry_date'   => $voucher->voucher_expiry_date,
                    'voucher_id'            => $voucher->voucher_id,
                    'voucher_code'          => $newVoucherCode,
                    'amount'                => $newVoucherAmount,
                    'status'                => 'active',
                    'current_state'         => 'active',
                    'session_identifier'    => $request->sessionIdentifier,
                    'journey_identifier'    => $request->journeyIdentifier,
                    'agent_msisdn'          => $agent->msisdn,
                    'agent_name'            => $agent->agent_name,
                    'merchant_id'           => $voucher->merchant_id,
                    'merchant_name'         => $voucher->merchant_name,
                    'coupon_name'           => $voucher->coupon_name,
                    'sender_msisdn'         => $voucher->sender_msisdn,
                    'merchant_locked'       => $voucher->merchant_locked,
                    'locked_merchant_id'    => $voucher->locked_merchant_id,
                    'status_message'        => 'En attente de paiement',
                ]);

                // Update the partially redeemed voucher
                $voucher->current_state = 'partially_redeemed';
                $voucher->voucher_code = $voucher->voucher_code;
                $voucher->payment_method = 'MTN Mobile Money';
                $voucher->payment_provider = 'MTN CongoBrazzaville';
                $voucher->transaction_status = 'paritally redeemed ' . $amount;
                $voucher->merchant_msisdn = $agent->msisdn;
                $voucher->merchant_name = $agent->merchant_name;
                $voucher->agent_msisdn = $agent->msisdn;
                $voucher->agent_name = $agent->agent_name;
                $voucher->save();

                $ext_id_txn_tracker = Uuid::uuid4()->toString();

                // Record the redemption transaction
                VoucherRedemption::create([
                    'voucher_name'   => $voucher->voucher_name,
                    'voucher_id'     => $voucher->voucher_id,
                    'voucher_code'   => $voucher->voucher_code,
                    'amount'         => $amount,
                    'collection_msisdn' => $branch ? $branch->collection_msisdn : null, // Fetch from MerchantBranch
                    'merchant_name'  => $agent->merchant_name,
                    'merchant_id'    => $agent->merchant_id,
                    'agent_name'     => $agent->agent_name,
                    'agent_msisdn'   => $agent->msisdn,
                    'txn_id'         => $this->generateTransactionId(),  
                    'ext_id'         => $ext_id_txn_tracker,
                    'ext_tracking_id'=> $ext_reference_id,    //this is the id from the 3PP service provider
                    'status'         => 'completed',
                ]);


                // Dipatch Mobile Money deposit for Agents                
                MakeMobileMoneyDeposit::dispatch($collection_msisdn, $amount, $ext_id_txn_tracker);
                // Dispatch the txn deposit status job to monitor the transaction
                CheckMobileMoneyDepositStatus::dispatch($ext_id_txn_tracker);



                //////////////// send SMS 1 ///////////////////////////////////////////////

                //$sms_message = 'Bonjour, vous avez partiellement utilisé votre coupon '.$voucher->coupon_name.' a hauteur de ' .$amount. ' FCFA. Votre nouveau code coupon est : '.$newVoucherCode.' d’une valeur de '.$newVoucherAmount.' FCFA. Merci d’avoir choisi MamboPay.';

                $sms_message = 'Bravo!, vous avez partiellement utilisé votre MAMBOPAY '.$voucher->coupon_name.'  a hauteur de ' . $amount . ' FCFA. Votre nouveau code coupon  est : '.$newVoucherCode.' pour un solde de '.$newVoucherAmount.' FCFA. MamboPay reste à votre service';

                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn = $voucher->receiver_msisdn;
                $sms_receiver_msisdn = preg_replace('/\D/', '', $sms_receiver_msisdn);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 1//////////////////////////////////////////


                //////////////// send SMS 2 ///////////////////////////////////////////////
                /*
                $sms_message2 = 'Bonjour, le coupon '.$voucher->voucher_name.' que vous avez acheté pour le '.$voucher->receiver_msisdn.' vient d’être partiellement utilisé chez '.$voucher->merchant_name.' pour un montant de '.$amount.' FCFA. Merci d’avoir choisi MamboPay.';
                */

                $sms_message2 = 'Bravo! vous venez d’apporter un sourire au  '.$voucher->receiver_msisdn.' . Votre geste d’amour '.$voucher->voucher_name.' vient d’etre partiellement utilisé chez '.$voucher->merchant_name.' pour un montant de '.$amount.' FCFA.  MamboPay vous en Félicite';
                                
                
                $client = new Client();
                $headers = [
                    'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                    'Content-Type' => 'application/json',
                    'Cookie' => 'sessionid=zoj8kqrza1i9ui9lgdxhc82tixbmdxfh'
                ];

                // Sanitize the phone number to ensure it only contains digits
                $sms_receiver_msisdn2 = $voucher->sender_msisdn;
                $sms_receiver_msisdn2 = preg_replace('/\D/', '', $sms_receiver_msisdn2);

                // Define the body as an array and encode it into JSON
                $body = [
                    'msg' => $sms_message2,  // Assuming you want to send the receiver's message
                    'sender' => 'MamboPay',
                    'receivers' => $sms_receiver_msisdn2
                ];

                Log::info('Phone number for SMS:', ['receiver' => $sms_receiver_msisdn2]);

                // Send the request
                try {
                    $response = $client->post('https://sms.mtncongo.net/api/sms/', [
                        'headers' => $headers,
                        'json' => $body,
                        'verify' => false // Disable SSL verification (not recommended for production)
                    ]);                    
                    
                    // Log the response body or handle it as needed
                    Log::info('SMS Sent Response: ' . $response->getBody());
                } catch (\Exception $e) {
                    // Log the error in case of failure
                    Log::error('Error sending SMS: ' . $e->getMessage());
                }

                //////////////////////end SEND SMS 2//////////////////////////////////////////



            }

            /*
                // Initiate MobileMoney Payment
            // Dispatch the job with the necessary parameters
            SendMoMoApiRequest::dispatch($msisdn, $voucherAmount, $xReferenceId);
            // Dispatch the CheckTransactionStatus job to monitor the transaction
            CheckTransactionStatus::dispatch($xReferenceId);
            
            */

            // Prepare the successful response
            $response = [
                'arguments' => [
                    [
                        'key'   => ['value' => 'redeem_voucher_result'],
                        'value' => ['value' => $redeemVoucherResult],
                    ],
                    [
                        'key'   => ['value' => 'success_message'],
                        'value' => ['value' => 'Bon Mambopay encaissé avec succès'],
                    ],
                    [
                        'key'   => ['value' => 'voucher_name'],
                        'value' => ['value' => $voucher->voucher_name],
                    ],                    
                    [
                        'key'   => ['value' => 'transaction_id'],
                        'value' => ['value' => $ext_id_txn_tracker],
                    ],
                    [
                        'key'   => ['value' => 'ext_reference_id'],
                        'value' => ['value' => $ext_reference_id],
                    ],
                ]
            ];            


            Log::info('redeemVoucher - Success Response', $response);
            return response()->json($response);
        }



       protected function generateUniqueVoucherCode()
        {
            do {
                // Generate a 6-digit numeric code
                $newVoucherCode = mt_rand(100000, 999999);
                
                // Check if the code already exists in the database
                $exists = CustomerVoucher::where('voucher_code', $newVoucherCode)->exists();
            } while ($exists);

            return $newVoucherCode;
        }

        protected function generateTransactionId()
        {
            return (string) \Str::uuid();
        }

        protected function generateExternalId()
        {
            return 'EXT-' . now()->timestamp . '-' . mt_rand(1000, 9999);
        }











        ////////////////////////////////////////////////////////////////// GET_DYNAMIC_OPTIONS////////////////////////////////////////////////////







        //listCouponCategoriesViaApp

        protected function listCouponCategoriesViaApp(Request $request)
        {
            // Retrieve active categories
            $categories = VoucherCategory::where('status', 'active')
                ->orderByRaw('CAST(ranking AS UNSIGNED) ASC')
                ->get();


            // Adjust the response to use custom keys
            $formattedResponse = [];
            foreach ($categories as $category) {
                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'coupon_id'], //this is in actual sense voucher_category_id but 3PP dictates this
                            'value' => ['value' => $category->id], // Mapping 'id' to 'voucher_category_id'
                        ],
                        [
                            'key' => ['value' => 'coupon_name'], //this is in actual sense voucher_category_name but 3PP dictates this
                            'value' => ['value' => $category->category_name], // Mapping 'category_name' to 'voucher_category_name'
                        ]
                    ]
                ];
            }

            return response()->json($formattedResponse);
        }


        //resendMobileMoneyAsReconcilliation

        protected function resendMobileMoneyAsReconcilliation(Request $request)
        {
            // Step 1: Retrieve parameters from the request
            $reconcilliation_msisdn = $this->getArgumentValue($request->arguments, 'reconcilliation_msisdn');
            if (!$reconcilliation_msisdn) {
                return response()->json(['error' => 'reconcilliation_msisdn is required'], 200);
            }

            $reconcilliation_amount = $this->getArgumentValue($request->arguments, 'reconcilliation_amount');
            if (!$reconcilliation_amount) {
                return response()->json(['error' => 'reconcilliation_amount is required'], 200);
            }

            //has to be strictly in this format: 9e49eb59-a11a-4ba9-b85a-3f4cb980650e

            $reconcilliation_txn_id = $this->getArgumentValue($request->arguments, 'reconcilliation_txn_id');
            if (!$reconcilliation_txn_id) {
                return response()->json(['error' => 'reconcilliation_txn_id is required'], 200);
            }

            // ✅ Log crucial payment request data
            Log::info('Reconciliation payment request initiated', [
                'msisdn'    => $reconcilliation_msisdn,
                'amount'    => $reconcilliation_amount,
                'txn_id'    => $reconcilliation_txn_id,
                'timestamp' => now()->toDateTimeString(),
            ]);

            // ✅ Dispatch Mobile Money deposit for Agents
            MakeMobileMoneyDeposit::dispatch($reconcilliation_msisdn, $reconcilliation_amount, $reconcilliation_txn_id);

            // ✅ Dispatch the transaction status job
            CheckMobileMoneyDepositStatus::dispatch($reconcilliation_txn_id);

            // ✅ Structured response
            $formattedResponse['argumentsList'][] = [
                'arguments' => [
                    [
                        'key' => ['value' => 'reconcilliation_result'],
                        'value' => ['value' => 'SENT FOR PAYMENT PROCESSING'],
                    ],
                    [
                        'key' => ['value' => 'reconcilliation_msisdn'],
                        'value' => ['value' => $reconcilliation_msisdn],
                    ],
                    [
                        'key' => ['value' => 'reconcilliation_txn_id'],
                        'value' => ['value' => $reconcilliation_txn_id],
                    ],
                ],
            ];

            return response()->json($formattedResponse);
        }



        protected function listVoucherCategories(Request $request)
        {
            // Retrieve active categories
            $categories = VoucherCategory::where('status', 'active')
                ->orderByRaw('CAST(ranking AS UNSIGNED) ASC')
                ->get();


            // Adjust the response to use custom keys
            $formattedResponse = [];
            foreach ($categories as $category) {
                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'merchant_category_id'], //this is in actual sense voucher_category_id but 3PP dictates this
                            'value' => ['value' => $category->id], // Mapping 'id' to 'voucher_category_id'
                        ],
                        [
                            'key' => ['value' => 'merchant_category_name'], //this is in actual sense voucher_category_name but 3PP dictates this
                            'value' => ['value' => $category->category_name], // Mapping 'category_name' to 'voucher_category_name'
                        ]
                    ]
                ];
            }

            return response()->json($formattedResponse);
        }


        protected function listVoucherValidities(Request $request)
        {
            // Retrieve active categories
            $validities = voucherValidity::where('status', 'active')->get();

            // Adjust the response to use custom keys
            $formattedResponse = [];
            foreach ($validities as $validity) {
                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'voucher_validity_id'], //this is in actual sense voucher_category_id but 3PP dictates this
                            'value' => ['value' => $validity->id], // Mapping 'id' to 'voucher_category_id'
                        ],
                        [
                            'key' => ['value' => 'voucher_validity_name'], //this is in actual sense voucher_category_name but 3PP dictates this
                            'value' => ['value' => $validity->validity_name], // Mapping 'category_name' to 'voucher_category_name'
                        ]
                    ]
                ];
            }

            return response()->json($formattedResponse);
        }


        /*
        protected function listMerchantByVoucherCategory(Request $request)
        {
            // Step 1: Retrieve merchant_category_id from the request arguments
            $merchant_category_id = $this->getArgumentValue($request->arguments, 'merchant_category_id');
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$merchant_category_id) {
                return response()->json(['error' => 'merchant_category_id is required'], 200);
            }

            // Step 2: Query the MerchantVoucherCategory table using the merchant_category_id to get related merchant_ids
            $merchantVoucherCategories = MerchantVoucherCategory::where('voucher_id', $merchant_category_id)->pluck('merchant_id')->toArray();
            if (empty($merchantVoucherCategories)) {
                return response()->json(['error' => 'No merchants found for the provided merchant_category_id'], 200);
            }

            // Step 3: Query the Merchant table using the retrieved merchant_ids
           $merchants = Merchant::whereIn('id', $merchantVoucherCategories)
            ->where('status', 'active')
            ->where('ussd_display', 'yes')
            ->orderByRaw('CASE WHEN ranking IS NULL OR ranking = "N/A" THEN created_at ELSE ranking END')
            ->take(8)
            ->get();


            // Step 4: Format the response with custom keys for merchant_id and merchant_name
            $formattedResponse = [];
            foreach ($merchants as $merchant) {
                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'merchant_id'],
                            'value' => ['value' => $merchant->id],
                        ],
                        [
                            'key' => ['value' => 'merchant_name'],
                            'value' => ['value' => $merchant->merchant_name],
                        ],
                    ],
                ];
            }

            // Step 5: Append the 9th merchant with fixed values
            $formattedResponse['argumentsList'][] = [
                'arguments' => [
                    [
                        'key' => ['value' => 'merchant_id'],
                        'value' => ['value' => $merchant_category_id . '_TLM'], // Append 'TLM' to the merchant_category_id
                    ],
                    [
                        'key' => ['value' => 'merchant_name'],
                        'value' => ['value' => 'Tous les Marchands'], // Fixed merchant_name
                    ],
                ],
            ];

            // Step 6: Return the formatted response
            return response()->json($formattedResponse);
        }
        */

        protected function listMerchantByVoucherCategory(Request $request)
        {
            // Step 1: Retrieve merchant_category_id and msisdn
            $merchant_category_id = $this->getArgumentValue($request->arguments, 'merchant_category_id');
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            if (!$merchant_category_id) {
                return response()->json(['error' => 'merchant_category_id is required'], 200);
            }

            // 🔹 Special Case 1: merchant_category_id = 3 and msisdn = 242067077777
            if ((int)$merchant_category_id === 3 && $msisdn === '242067077777') {
                $formattedResponse = [
                    "argumentsList" => [
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => 56],
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "IHEM (JONH) 50000"],
                                ],
                            ],
                        ],
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => 148],
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "IGT (MARY) 70000"],
                                ],
                            ],
                        ],
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => 207],
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "CS La Poudriere (JOYCE) 80000"],
                                ],
                            ],
                        ],
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => 23],
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "EPCOM (JAMES) 75000"],
                                ],
                            ],
                        ],
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => "3_TLM"],
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "Tous les Marchands"],
                                ],
                            ],
                        ],
                    ],
                ];

                return response()->json($formattedResponse, 200);
            }

            // 🔹 Special Case 2: merchant_category_id = 14 and msisdn = 242067077777
            if ((int)$merchant_category_id === 14 && $msisdn === '242067077777') {
                $formattedResponse = [
                    "argumentsList" => [
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => 56],
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "NGOMA OUENDZE 80000F"],
                                ],
                            ],
                        ],
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => 148],
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "MAYIKA. TAKANGAI 50000F"],
                                ],
                            ],
                        ],
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => 207],
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "GYM VICKYING 25000F"],
                                ],
                            ],
                        ],
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => 23],
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "GYM CONTENEUR 40000F"],
                                ],
                            ],
                        ],
                        [
                            "arguments" => [
                                [
                                    "key" => ["value" => "merchant_id"],
                                    "value" => ["value" => "3_TLM"], // <- Confirm this should not be "14_TLM"
                                ],
                                [
                                    "key" => ["value" => "merchant_name"],
                                    "value" => ["value" => "Tous les Marchands"],
                                ],
                            ],
                        ],
                    ],
                ];

                return response()->json($formattedResponse, 200);
            }

            // 🔹 Default Case: Continue as usual
            $merchantVoucherCategories = MerchantVoucherCategory::where('voucher_id', $merchant_category_id)
                ->pluck('merchant_id')
                ->toArray();

            if (empty($merchantVoucherCategories)) {
                return response()->json(['error' => 'No merchants found for the provided merchant_category_id'], 200);
            }

            $merchants = Merchant::whereIn('id', $merchantVoucherCategories)
                ->where('status', 'active')
                ->where('ussd_display', 'yes')
                ->orderByRaw('CASE WHEN ranking IS NULL OR ranking = "N/A" THEN created_at ELSE ranking END')
                ->take(8)
                ->get();

            $formattedResponse = [];
            foreach ($merchants as $merchant) {
                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'merchant_id'],
                            'value' => ['value' => $merchant->id],
                        ],
                        [
                            'key' => ['value' => 'merchant_name'],
                            'value' => ['value' => $merchant->merchant_name],
                        ],
                    ],
                ];
            }

            // Add the "Tous les Marchands" entry
            $formattedResponse['argumentsList'][] = [
                'arguments' => [
                    [
                        'key' => ['value' => 'merchant_id'],
                        'value' => ['value' => $merchant_category_id . '_TLM'],
                    ],
                    [
                        'key' => ['value' => 'merchant_name'],
                        'value' => ['value' => 'Tous les Marchands'],
                    ],
                ],
            ];

            return response()->json($formattedResponse, 200);
        }




        protected function listMerchantByVoucherCategoryViaApp(Request $request)
        {
            // Step 1: Retrieve merchant_category_id from the request arguments
            $merchant_category_id = $this->getArgumentValue($request->arguments, 'merchant_category_id');
            if (!$merchant_category_id) {
                return response()->json(['error' => 'merchant_category_id is required'], 200);
            }

            // Step 2: Query the MerchantVoucherCategory table using the merchant_category_id to get related merchant_ids
            $merchantVoucherCategories = MerchantVoucherCategory::where('voucher_id', $merchant_category_id)->pluck('merchant_id')->toArray();
            if (empty($merchantVoucherCategories)) {
                return response()->json(['error' => 'No merchants found for the provided merchant_category_id'], 200);
            }

            // Step 3: Query the Merchant table using the retrieved merchant_ids
           $merchants = Merchant::whereIn('id', $merchantVoucherCategories)
            ->where('status', 'active')
            ->get();


            // Step 4: Format the response with custom keys for merchant_id and merchant_name
            $formattedResponse = [];
            foreach ($merchants as $merchant) {
                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'merchant_id'],
                            'value' => ['value' => $merchant->id],
                        ],
                        [
                            'key' => ['value' => 'merchant_name'],
                            'value' => ['value' => $merchant->merchant_name],
                        ],
                        [
                            'key' => ['value' => 'merchant_address'],
                            'value' => ['value' => $merchant->address],
                        ],
                         [
                            'key' => ['value' => 'logoUrl'],
                            'value' => ['value' => $merchant->logo_url],
                        ],
                    ],
                ];
            }

            // Step 5: Append the 9th merchant with fixed values
            $formattedResponse['argumentsList'][] = [
                'arguments' => [
                    [
                        'key' => ['value' => 'merchant_id'],
                        'value' => ['value' => $merchant_category_id . '_TLM'], // Append 'TLM' to the merchant_category_id
                    ],
                    [
                        'key' => ['value' => 'merchant_name'],
                        'value' => ['value' => 'Tous les Marchands'], // Fixed merchant_name
                    ],
                ],
            ];

            // Step 6: Return the formatted response
            return response()->json($formattedResponse);
        }




        protected function listMerchantCategories(Request $request)
        {
            // Step 1: Retrieve ACCOUNT_HOLDER_MSISDN from the request
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$msisdn) {
                return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN is required'], 200);
            }

            // Step 2: Query the Merchant table using the msisdn
            $agent = Agent::where('msisdn', $msisdn)->first();
            if (!$agent) {
                return response()->json(['error' => 'Merchant/Agent not found for the provided MSISDN'], 200);
            }

            // Step 3: Retrieve the merchant_id from the result
            $merchant_id = $agent->merchant_id;

            // Step 4: Query the MerchantVoucherCategory table using the merchant_id to get voucher_ids
            $merchantVoucherCategories = MerchantVoucherCategory::where('merchant_id', $merchant_id)->pluck('voucher_id')->toArray();
            if (empty($merchantVoucherCategories)) {
                return response()->json(['error' => 'No voucher categories found for the merchant'], 200);
            }

            // Step 5: Retrieve voucher categories using the voucher_ids
            $categories = VoucherCategory::whereIn('id', $merchantVoucherCategories)
                        ->where('status', 'active')
                        ->get();

            // Step 6: Format the response with custom keys for voucher_category_id and voucher_category_name
            $formattedResponse = [];
            foreach ($categories as $category) {
                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'voucher_category_id'],
                            'value' => ['value' => $category->id], // Mapping 'id' to 'voucher_category_id'
                        ],
                        [
                            'key' => ['value' => 'voucher_category_name'],
                            'value' => ['value' => $category->category_name], // Mapping 'category_name' to 'voucher_category_name'
                        ],
                    ]
                ];
            }

            // Step 7: Return the formatted response
            return response()->json($formattedResponse);
        }

        protected function listCustomerGeneratedVouchers(Request $request)
        {
            $beneficiary_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$beneficiary_msisdn) {
                return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN is required'], 200);
            }            

            // Get today's date in Africa/Brazzaville timezone
            $today = Carbon::today(config('app.timezone')); // 2023-10-10 00:00:00

            $vouchers = CustomerVoucher::where('sender_msisdn', $beneficiary_msisdn)
                ->whereDate('voucher_expiry_date', '>=', $today) // Include today and future
                ->where('status', 'active')
                ->get();           

            // Initialize the formatted response
            $formattedResponse = [
                'argumentsList' => []
            ];

            // Prepare the formatted response
            foreach ($vouchers as $voucher) {
                // Check if merchant_locked is false. If so, set merchant_name to "Tous les marchands".
                $displayedMerchantName = ($voucher->merchant_locked === 'false' || $voucher->merchant_locked === false)
                    ? 'Tous les marchands'
                    : $voucher->merchant_name;

                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'voucher_id'],
                            'value' => ['value' => (string)$voucher->voucher_id], // Mapping 'voucher_id' to 'voucher_id'
                        ],
                        [
                            'key' => ['value' => 'merchant_name'],
                            'value' => ['value' => $displayedMerchantName], // Adjusted merchant_name based on merchant_locked
                        ],
                        [
                            'key' => ['value' => 'voucher_amount'],
                            'value' => [
                                'value' => ((float)$voucher->amount == (int)$voucher->amount)
                                    ? (string)(int)$voucher->amount
                                    : (string)$voucher->amount
                            ],
                        ],
                        [
                            'key' => ['value' => 'voucher_code'],
                            'value' => ['value' => $voucher->voucher_code], // Mapping 'voucher_code' to 'voucher_code'
                        ],
                        [
                            'key' => ['value' => 'coupon_name'],
                            'value' => ['value' => $voucher->coupon_name ?? 'N/A'], // Mapping 'coupon_name' to 'coupon_name'
                        ],
                        [
                            'key' => ['value' => 'receiver_msisdn'],
                            'value' => ['value' => $voucher->receiver_msisdn], // Mapping 'receiver_msisdn' to 'receiver_msisdn'
                        ],
                        [
                            'key' => ['value' => 'voucher_status'],
                            'value' => ['value' => $voucher->status], // Mapping 'status' to 'voucher_status'
                        ],
                        [
                            'key' => ['value' => 'voucher_expiry_date'],
                            'value' => ['value' => \Carbon\Carbon::parse($voucher->voucher_expiry_date)->format('d-m-Y')],
                        ],
                        [
                            'key' => ['value' => 'status_message'],
                            'value' => ['value' => $voucher->status_message],
                        ]
                    ]
                ];
            }

            // Log the formatted response
            \Log::info('listCustomerGeneratedVouchers response: ' . json_encode($formattedResponse));

            // Return the formatted response
            return response()->json(['argumentsList' => $formattedResponse['argumentsList']]);
        }



        protected function listCustomerReceivedVouchers(Request $request) 
        {
            $beneficiary_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$beneficiary_msisdn) {
                return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN is required'], 200);
            }

            // Retrieve customer vouchers based on beneficiary's msisdn (receiver_msisdn)
            // Get today's date in Africa/Brazzaville timezone
            $today = Carbon::today(config('app.timezone')); // 2023-10-10 00:00:00

            $vouchers = CustomerVoucher::where('receiver_msisdn', $beneficiary_msisdn)
                ->whereDate('voucher_expiry_date', '>=', $today) // Include today and future
                ->where('status', 'active')
                ->where('current_state', 'active') //added by myself but could be remove if it causes issues on USSD
                ->get();

            // Initialize the formatted responselistCustomerReceivedVouchers
            $formattedResponse = [
                'argumentsList' => []
            ];            

            // Prepare the formatted response
            foreach ($vouchers as $voucher) {
                // Check merchant_locked. If it's 'false', display "Tous les marchands"
                $displayedMerchantName = ($voucher->merchant_locked === 'false' || $voucher->merchant_locked === false)
                    ? 'Tous les marchands'
                    : $voucher->merchant_name;

                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'voucher_id'],
                            'value' => ['value' => (string)$voucher->voucher_id], // Mapping 'voucher_id' to 'voucher_id'
                        ],
                        [
                            'key' => ['value' => 'voucher_name'],
                            'value' => ['value' => $voucher->voucher_name], // Mapping 'voucher_name' to 'voucher_name'
                        ],
                        [
                            'key' => ['value' => 'voucher_amount'],
                            'value' => [
                                'value' => ((float)$voucher->amount == (int)$voucher->amount)
                                    ? (string)(int)$voucher->amount
                                    : (string)$voucher->amount
                            ],
                        ],
                        [
                            'key' => ['value' => 'voucher_code'],
                            'value' => ['value' => $voucher->voucher_code], // Mapping 'voucher_code' to 'voucher_code'
                        ],
                        [
                            'key' => ['value' => 'coupon_name'],
                            'value' => ['value' => $voucher->coupon_name ?? 'N/A'], // Mapping 'coupon_name' to 'coupon_name'
                        ],
                        [
                            'key' => ['value' => 'sender_msisdn'],
                            'value' => ['value' => $voucher->sender_msisdn], // Mapping 'sender_msisdn' to 'sender_msisdn'
                        ],
                        [
                            'key' => ['value' => 'merchant_name'],
                            'value' => [
                                            'value' => $displayedMerchantName == 'Tous les marchands'
                                                ? 'Tous les marchands (' . $voucher->voucher_name . ')'
                                                : $displayedMerchantName
                                        ],
                        ],
                        [
                            'key' => ['value' => 'voucher_status'],
                            'value' => ['value' => $voucher->status], // Mapping 'status' to 'voucher_status'
                        ],
                        [
                            'key' => ['value' => 'voucher_expiry_date'],
                            'value' => ['value' => Carbon::parse($voucher->voucher_expiry_date)->format('d-m-Y')], // Correctly format date
                        ],
                        [
                            'key' => ['value' => 'status_message'],
                            'value' => ['value' => $voucher->status_message],
                        ]
                    ]
                ];
            }

            // Log the formatted response
            Log::info('listCustomerREceivedVouchers response: ' . json_encode($formattedResponse));


            // Return the formatted response
            return response()->json(['argumentsList' => $formattedResponse['argumentsList']]);
        }


        protected function listCustomerSentVouchers(Request $request) 
        {
            $beneficiary_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$beneficiary_msisdn) {
                return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN is required'], 200);
            }

            // Retrieve customer vouchers based on beneficiary's msisdn (receiver_msisdn)
            // Get today's date in Africa/Brazzaville timezone
            $today = Carbon::today(config('app.timezone')); // 2023-10-10 00:00:00

            $vouchers = CustomerVoucher::where('sender_msisdn', $beneficiary_msisdn)
                ->whereDate('voucher_expiry_date', '>=', $today) // Include today and future
                ->where('status', 'active')
                ->where('current_state', 'active') //added by myself but could be remove if it causes issues on USSD
                ->get();

            // Initialize the formatted responselistCustomerReceivedVouchers
            $formattedResponse = [
                'argumentsList' => []
            ];            

            // Prepare the formatted response
            foreach ($vouchers as $voucher) {
                // Check merchant_locked. If it's 'false', display "Tous les marchands"
                $displayedMerchantName = ($voucher->merchant_locked === 'false' || $voucher->merchant_locked === false)
                    ? 'Tous les marchands'
                    : $voucher->merchant_name;

                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'voucher_id'],
                            'value' => ['value' => (string)$voucher->voucher_id], // Mapping 'voucher_id' to 'voucher_id'
                        ],
                        [
                            'key' => ['value' => 'voucher_name'],
                            'value' => ['value' => $voucher->voucher_name], // Mapping 'voucher_name' to 'voucher_name'
                        ],
                        [
                            'key' => ['value' => 'voucher_amount'],
                            'value' => [
                                'value' => ((float)$voucher->amount == (int)$voucher->amount)
                                    ? (string)(int)$voucher->amount
                                    : (string)$voucher->amount
                            ],
                        ],
                        [
                            'key' => ['value' => 'voucher_code'],
                            'value' => ['value' => $voucher->voucher_code], // Mapping 'voucher_code' to 'voucher_code'
                        ],
                        [
                            'key' => ['value' => 'coupon_name'],
                            'value' => ['value' => $voucher->coupon_name ?? 'N/A'], // Mapping 'coupon_name' to 'coupon_name'
                        ],
                        [
                            'key' => ['value' => 'sender_msisdn'],
                            'value' => ['value' => $voucher->sender_msisdn], // Mapping 'sender_msisdn' to 'sender_msisdn'
                        ],
                        [
                            'key' => ['value' => 'receiver_msisdn'],
                            'value' => ['value' => $voucher->receiver_msisdn], 
                        ],
                        [
                            'key' => ['value' => 'merchant_name'],
                            'value' => [
                                            'value' => $displayedMerchantName == 'Tous les marchands'
                                                ? 'Tous les marchands (' . $voucher->voucher_name . ')'
                                                : $displayedMerchantName
                                        ],
                        ],
                        [
                            'key' => ['value' => 'voucher_status'],
                            'value' => ['value' => $voucher->status], // Mapping 'status' to 'voucher_status'
                        ],
                        [
                            'key' => ['value' => 'voucher_expiry_date'],
                            'value' => ['value' => Carbon::parse($voucher->voucher_expiry_date)->format('d-m-Y')], // Correctly format date
                        ],
                        [
                            'key' => ['value' => 'status_message'],
                            'value' => ['value' => $voucher->status_message],
                        ]
                    ]
                ];
            }

            // Log the formatted response
            Log::info('listCustomerREceivedVouchers response: ' . json_encode($formattedResponse));


            // Return the formatted response
            return response()->json(['argumentsList' => $formattedResponse['argumentsList']]);
        }


        protected function listLast5Transaction(Request $request)
        {
            $agent_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$agent_msisdn) {
                return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN is required'], 200);
            }

            // Retrieve the last 5 transactions for a given agent with 'completed' status
            $vouchers = VoucherRedemption::where('agent_msisdn', $agent_msisdn)
                        ->where('status', 'completed')
                        ->orderBy('created_at', 'desc') // Order by creation date in descending order
                        ->take(5) // Limit the results to 5
                        ->get();

            // Initialize the formatted response
            $formattedResponse = [
                'argumentsList' => []
            ];            

            // Prepare the formatted response
            foreach ($vouchers as $voucher) {
                $formattedResponse['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'voucher_id'],
                            'value' => ['value' => (string)$voucher->voucher_id], // Mapping 'voucher_id' to 'voucher_id'
                        ],
                        [
                            'key' => ['value' => 'voucher_name'],
                            'value' => ['value' => $voucher->voucher_name], // Mapping 'voucher_name' to 'voucher_name'
                        ],
                        [
                            'key' => ['value' => 'voucher_amount'],
                            'value' => [
                                'value' => ((float)$voucher->amount == (int)$voucher->amount)
                                    ? (string)(int)$voucher->amount
                                    : (string)$voucher->amount
                            ],
                        ],
                        [
                            'key' => ['value' => 'voucher_code'],
                            'value' => ['value' => strtok($voucher->voucher_code, '_')], 
                        ],
                        [
                            'key' => ['value' => 'merchant_name'],
                            'value' => ['value' => $voucher->merchant_name], // Mapping 'status' to 'voucher_status'
                        ],
                        [
                            'key' => ['value' => 'agent_name'],
                            'value' => ['value' => $voucher->agent_name], // Mapping 'status' to 'voucher_status'
                        ],
                        [
                            'key' => ['value' => 'redeem_date'],
                            'value' => ['value' => Carbon::parse($voucher->created_at)->format('d-m-Y H:i')], // Format the date
                        ],
                        [
                            'key' => ['value' => 'voucher_status'],
                            'value' => ['value' => $voucher->status], // Mapping 'status' to 'voucher_status'
                        ]
                    ]
                ];
            }

            // Return the formatted response
            return response()->json(['argumentsList' => $formattedResponse['argumentsList']]);
        }



        protected function listMerchantsByVoucherCategory(Request $request)
        {
            $categoryId = $this->getArgumentValue($request->arguments, 'VOUCHER_CATEGORY_ID');
            if (!$categoryId) {
                return response()->json(['error' => 'voucher_category_id is required'], 200);
            }

            // Logic to retrieve and return merchants based on voucher category
            $merchants = DB::table('merchants')
                ->join('merchant_voucher_categories', 'merchants.id', '=', 'merchant_voucher_categories.merchant_id')
                ->where('merchant_voucher_categories.voucher_id', $categoryId)
                ->select('merchants.*')
                ->get();

            
            //$merchants = Merchant::where('voucher_category_id', $categoryId)->get();
            return $this->formatDynamicResponse($merchants, 'id', 'merchant_name');
        }

        protected function formatDynamicResponse($items, $idKey, $nameKey)
        {
            $response = [
                'argumentsList' => [],
            ];

            foreach ($items as $item) {
                $response['argumentsList'][] = [
                    'arguments' => [
                        [
                            'key' => ['value' => $idKey],
                            'value' => ['value' => $item->$idKey],
                        ],
                        [
                            'key' => ['value' => $nameKey],
                            'value' => ['value' => $item->$nameKey],
                        ],
                    ],
                ];
            }

            return response()->json($response);
        }



        protected function formatDynamicResponseWithMultipleArguments($items, ...$arguments)
        {
            $response = [];

            foreach ($items as $item) {
                $argumentsList = [];
                foreach ($arguments as $argument) {
                    $argumentsList[] = [
                        'key' => [
                            'value' => $argument
                        ],
                        'value' => [
                            'value' => $item->$argument
                        ]
                    ];
                }
                $response[] = [
                    'arguments' => $argumentsList
                ];
            }

            return [
                'argumentsList' => $response
            ];
        }


        

            protected function roundToNearestFiveOrZero($amount) {
                // Extract the last digit
                $lastDigit = $amount % 10;

                // Determine how to adjust
                if ($lastDigit < 3) {
                    // If the last digit is 0, 1, or 2 → round down to nearest 0
                    return $amount - $lastDigit;
                } elseif ($lastDigit < 8) {
                    // If the last digit is 3, 4, 5, 6, or 7 → round to 5
                    return $amount + (5 - $lastDigit);
                } else {
                    // If the last digit is 8 or 9 → round up to 0 of the next ten
                    return $amount + (10 - $lastDigit);
                }
            }

            
     

    
}
