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
use App\Models\AppCustomer;
use App\Models\Agent;
use App\Models\Merchant;
use App\Models\MerchantBranch;
use App\Models\VoucherRedemption; 
use App\Models\VoucherCategory;
use App\Models\MerchantVoucherCategory; 
use App\Models\voucherValidity;
use App\Models\PrintJob;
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
use Illuminate\Support\Facades\Http;
use App\Models\CustomerVoucherCategory;
use App\Models\CustomerVoucherTopup;
use App\Services\VoucherTopupService;
use App\Jobs\CheckVoucherTopupStatus;
use App\Models\CustomerInvoice;
use App\Models\CustomerPaymentAttempt;
use App\Models\CustomerPaymentReminder;
use App\Models\CustomerPaymentSchedule;
use App\Support\Msisdn;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use App\Models\CustomerBill;
use App\Services\CustomerBillingService;
use App\Jobs\InitiateAirtelCollection;
use App\Jobs\InitiateAirtelVoucherCollection;
use App\Jobs\InitiateAirtelTopupCollection;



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
            'register_customer_via_3pp_app' => 'registerCustomerVia3ppApp',
            'login_customer_via_app' => 'loginCustomerViaApp', 
            'login_customer_via_3pp_app' => 'loginCustomerVia3ppApp', 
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
            'create_voucher_via_app' => 'createVoucherViaApp',
            'create_voucher_topup' => 'createVoucherTopup',
            'create_voucher_topup_via_app' => 'createVoucherTopupViaApp',
            'get_customer_voucher_topup_status' => 'getCustomerVoucherTopupStatus',
            'create_customer_invoice_via_app' => 'createCustomerInvoiceViaApp',
            'configure_customer_invoice_payment_via_app' => 'configureCustomerInvoicePaymentViaApp',
            'pay_customer_invoice_via_app' => 'payCustomerInvoiceViaApp',
            'send_customer_invoice_reminder_via_app' => 'sendCustomerInvoiceReminderViaApp',
            // Billing and invoice operations are App-only.
            'create_customer_bill_via_app' => 'createCustomerBillViaApp',
            'configure_customer_bill_payment_via_app' => 'configureCustomerBillPaymentViaApp',
            'pay_customer_bill_via_app' => 'payCustomerBillViaApp',
            'cancel_customer_bill_via_app' => 'cancelCustomerBillViaApp',
            'cancel_customer_invoice_via_app' => 'cancelCustomerInvoiceViaApp',
        ];

        if (!array_key_exists($operationName, $routes)) {
            return response()->json(['error' => 'Invalid operation name'], 200);
        }

        // Call the corresponding method
        $method = $routes[$operationName];

        try {
            return $this->$method($request);
        } catch (\Throwable $exception) {
            Log::error('Dynamic operation failed', [
                'operation_name' => $operationName,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return response()->json([
                'arguments' => [
                    [
                        'key' => ['value' => 'create_voucher_result'],
                        'value' => ['value' => 'FAILED'],
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => 'Server error while creating voucher'],
                    ],
                ],
            ], 200);
        }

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
            'list_customer_voucher_topups' => 'listCustomerVoucherTopups',
            'list_customer_payable_invoices_via_app' => 'listCustomerPayableInvoicesViaApp',
            'list_customer_receivable_invoices_via_app' => 'listCustomerReceivableInvoicesViaApp',
            'list_customer_sent_invoices_via_app' => 'listCustomerSentInvoicesViaApp',
            'get_customer_invoice_by_id_via_app' => 'getCustomerInvoiceByIdViaApp',
            'list_customer_payment_attempts_via_app' => 'listCustomerPaymentAttemptsViaApp',
            // Billing and invoice listing operations are App-only.
            'list_customer_bills_via_app' => 'listCustomerBillsViaApp',
            'get_customer_bill_by_id_via_app' => 'getCustomerBillByIdViaApp',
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
        // === VALIDATION (unchanged) ===
        $validator = Validator::make($request->all(), [
            'arguments' => 'required|array',
            'arguments.*.key.value' => 'required|string',
            'arguments.*.value.value' => 'nullable|string',
            'languageCode' => 'required|string',
            'sessionIdentifier' => 'required|string',
            'journeyIdentifier' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'arguments' => [
                    ['key' => ['value' => 'error'], 'value' => ['value' => $validator->errors()->first()]]
                ]
            ], 200);
        }

        $amount = $this->getArgumentValue($request->arguments, 'redeem_amount');
        $agentCode = $this->getArgumentValue($request->arguments, 'agent_code');
        $voucherCode = $this->getArgumentValue($request->arguments, 'voucher_code');
        $customerMsisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

        if (!$customerMsisdn || !$amount || !$agentCode || !$voucherCode) {
            return response()->json([
                'arguments' => [
                    ['key' => ['value' => 'redeem_voucher_by_customer_result'], 'value' => ['value' => 'FAILED']],
                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Missing required fields']]
                ]
            ], 200);
        }

        // === AGENT & VOUCHER CHECKS (unchanged) ===
        $agent = Agent::where('agent_code', $agentCode)->where('status', 'active')->first();
        if (!$agent) {
            return response()->json([
                'arguments' => [
                    ['key' => ['value' => 'redeem_voucher_by_customer_result'], 'value' => ['value' => 'code invalide ou agent non autorisé']]
                ]
            ], 200);
        }

        $voucher = CustomerVoucher::where('voucher_code', $voucherCode)
            ->where('status', 'active')
            ->first();

        $expiryAt = Carbon::parse($voucher->voucher_expiry_date)->endOfDay();    

        if (!$voucher || Carbon::now()->greaterThan($expiryAt)) {
            return response()->json([
                'arguments' => [
                    ['key' => ['value' => 'redeem_voucher_by_customer_result'], 'value' => ['value' => 'FAILED']],
                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Voucher invalide ou expiré']]
                ]
            ], 200);
        }


        
            $voucher_to_be_redeemed = CustomerVoucher::where('voucher_code', $voucherCode)->first();
            if (!$voucher_to_be_redeemed) {
                return $this->responseError('Voucher introuvable'); // or your own format
            }

            /*

            if ($voucher_to_be_redeemed->voucher_id != $agent->category->id) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_by_customer_result'],
                            'value' => ['value' => 'Bon incompatible! Ne peut être encaissé auprès de ce marchand. Merci.'], 
                        ]
                    ]
                ];

                Log::info('redeemVoucher - Agent Category Mismatch', [
                    'agent_category' => $agent->category->id ?? null,
                    'voucher_category' => $voucher_to_be_redeemed->voucher_id,
                    'agent_code' => $agent->agent_code,
                    'voucher_code' => $voucher_to_be_redeemed->voucher_code,
                ]);

                return response()->json($response, 200);
            }

            */

            $categoryAllowed = strtoupper((string) $voucher_to_be_redeemed->voucher_type) === 'MULTIPLE'
                ? $voucher_to_be_redeemed->categories()
                    ->where('category_id', $agent->category->id)
                    ->exists()
                : (int) $voucher_to_be_redeemed->voucher_id === (int) $agent->category->id;

            if (!$categoryAllowed) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_by_customer_result'],
                            'value' => ['value' => 'Bon incompatible! Ne peut être encaissé auprès de ce marchand. Merci.'],
                        ],
                    ],
                ];

                return response()->json($response, 200);
            }

            /*

            if ($voucher_to_be_redeemed->merchant_locked=="true" && $voucher_to_be_redeemed->merchant_id != $agent->merchant_id) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_by_customer_result'],
                            'value' => ['value' => 'Bon incompatible! Ne peut être encaissé auprès de ce marchand. Merci.'], 
                        ]
                    ]
                ];

                Log::info('redeemVoucher - Locked Voucher Agent Category Mismatch', [
                    'agent_category' => $agent->category->id ?? null,
                    'voucher_category' => $voucher_to_be_redeemed->voucher_id,
                    'agent_code' => $agent->agent_code,
                    'voucher_code' => $voucher_to_be_redeemed->voucher_code,
                ]);

                return response()->json($response, 200);
            }

            */

            // Category-specific merchant lock for Multiple Vouchers.
            // For Single Vouchers, fall back to the existing master-table lock fields.
            $categoryLink = strtoupper((string) $voucher_to_be_redeemed->voucher_type) === 'MULTIPLE'
                ? $voucher_to_be_redeemed->categories()
                    ->where('category_id', $agent->category->id)
                    ->first()
                : null;

            $lockedMerchantId = $categoryLink?->merchant_id
                ?: (is_numeric($voucher_to_be_redeemed->merchant_id)
                    ? (int) $voucher_to_be_redeemed->merchant_id
                    : null);

            $merchantIsLocked = $categoryLink?->merchant_id !== null
                ? true
                : filter_var(
                    $voucher_to_be_redeemed->merchant_locked,
                    FILTER_VALIDATE_BOOLEAN
                  );

            if ($merchantIsLocked && (!$lockedMerchantId || (int) $lockedMerchantId !== (int) $agent->merchant_id)) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_by_customer_result'],
                            'value' => ['value' => 'Bon incompatible! Ne peut être encaissé auprès de ce marchand. Merci.'],
                        ],
                    ],
                ];

                Log::info('redeemVoucher - Merchant lock mismatch', [
                    'voucher_type' => $voucher_to_be_redeemed->voucher_type,
                    'agent_category' => $agent->category->id ?? null,
                    'voucher_category' => $voucher_to_be_redeemed->voucher_id,
                    'locked_merchant_id' => $lockedMerchantId,
                    'agent_merchant_id' => $agent->merchant_id,
                    'agent_code' => $agent->agent_code,
                    'voucher_code' => $voucher_to_be_redeemed->voucher_code,
                ]);

                return response()->json($response, 200);
            }





        if ($amount > $voucher->amount) {
            return response()->json([
                'arguments' => [
                    ['key' => ['value' => 'redeem_voucher_by_customer_result'], 'value' => ['value' => 'FAILED']],
                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Montant dépasse le solde']]
                ]
            ], 200);
        }

        // === MERCHANT LOCK & ALLOWANCE CHECKS (unchanged) ===
        // ... [keep your existing logic] ...

        // === CREATE PENDING REDEMPTION ===
        $ext_id_txn_tracker = Uuid::uuid4()->toString();
        $agentMsisdn = $agent->msisdn;

        VoucherRedemption::create([
            'voucher_name' => $voucher->voucher_name,
            'voucher_id' => $voucher->voucher_id,
            'voucher_code' => $voucher->voucher_code,
            'amount' => $amount,
            'merchant_name' => $agent->merchant_name,
            'merchant_id' => $agent->merchant_id,
            'agent_name' => $agent->agent_name,
            'agent_msisdn' => $agentMsisdn,
            'txn_id' => $this->generateTransactionId(),
            'ext_id' => $ext_id_txn_tracker,
            'status' => 'PENDING_PAYOUT',
        ]);

        // === FIND COLLECTION MSISDN ===
        $merchantBranch = MerchantBranch::where('merchant_id', $agent->merchant_id)
            ->where('branch_name', $agent->branch_name)
            ->first();

        if ($merchantBranch && $merchantBranch->collection_msisdn) {
            MakeMobileMoneyDeposit::dispatch($merchantBranch->collection_msisdn, $amount, $ext_id_txn_tracker);
            CheckMobileMoneyDepositStatus::dispatch($ext_id_txn_tracker)->delay(now()->addSeconds(10));
        } else {
            Log::error("No collection MSISDN for agent {$agentMsisdn}");
        }

        // === RETURN PENDING TO USSD ===
        $newVoucherCode = $amount < $voucher->amount ? $this->generateUniqueVoucherCode() : 'N/A';
        $newVoucherAmount = $amount < $voucher->amount ? ($voucher->amount - $amount) : 'N/A';


        //Send FCM PUSH Notification to server to print//////
                
        /*    
                
                //end FCM Push notification//////////////////////////

        if ($amount == $voucher->amount) {

            //make HTTP Call here


        $response = [
            'arguments' => [
                ['key' => ['value' => 'redeem_voucher_by_customer_result'], 'value' => ['value' => 'REDEEMED']],
                ['key' => ['value' => 'success_message'], 'value' => ['value' => 'Bon Mambopay encaissé avec succès']],
                ['key' => ['value' => 'voucher_name'], 'value' => ['value' => $voucher->voucher_name]],
                ['key' => ['value' => 'new_voucher_code'], 'value' => ['value' => $newVoucherCode]],
                ['key' => ['value' => 'new_voucher_amount'], 'value' => ['value' => $newVoucherAmount]],
            ]
        ];

    }else{

        //make HTTP Call here
        
        $response = [
            'arguments' => [
                ['key' => ['value' => 'redeem_voucher_by_customer_result'], 'value' => ['value' => 'PARTIALLY_REDEEMED']],
                ['key' => ['value' => 'success_message'], 'value' => ['value' => 'Bon Mambopay encaissé avec succès']],
                ['key' => ['value' => 'voucher_name'], 'value' => ['value' => $voucher->voucher_name]],
                ['key' => ['value' => 'new_voucher_code'], 'value' => ['value' => $newVoucherCode]],
                ['key' => ['value' => 'new_voucher_amount'], 'value' => ['value' => $newVoucherAmount]],
            ]
        ];


    }
    */



    if ($amount == $voucher->amount) {

        // Make HTTP Call here
         // Fire-and-forget FCM push
         \Log::info('FCM Print server request (full redemption) sent for agent' . $agent->agent_code);

       try {
        $fcmUrl = 'https://api.mambopay.net/api/test-fcm-push/' . $agent->agent_code;

        $queryParams = [
            'type'          => 'redemption',
            'voucher_code'  => $voucher->voucher_code,
            'redeem_amount' => (string) $amount,
            'new_code'      => $newVoucherCode ?? 'N/A',
            'new_amount'    => $newVoucherAmount ?? 'N/A',
            'message'       => $amount == $voucher->amount
                ? 'Voucher fully redeemed successfully!'
                : 'Voucher partially redeemed. New code: ' . ($newVoucherCode ?? 'N/A'),
            'timestamp'     => now()->toIso8601String(),
        ];

        //store  PrintJob to  BD
            $printJob = \App\Models\PrintJob::create([
                'agent_code'     => $agent->agent_code,
                'type'           => 'redemption',
                'voucher_code'   => $voucher->voucher_code,
                'redeem_amount'  => $amount,
                'new_code'       => $newVoucherCode,
                'new_amount'     => $newVoucherAmount,
                'message'        => $queryParams['message'],
                'payload'        => json_encode($queryParams),
            ]);

        // Fire-and-forget GET request with query params
        Http::async()->get($fcmUrl, $queryParams)
            ->then(function ($fcmResponse) {
                if ($fcmResponse->successful()) {
                    \Log::info('FCM push success:', $fcmResponse->json());
                } else {
                    \Log::error('FCM push failed:', [
                        'status' => $fcmResponse->status(),
                        'body'   => $fcmResponse->body(),
                    ]);
                }
            })->wait(false); // Don't block

    } catch (\Exception $e) {
        \Log::error('FCM push exception: ' . $e->getMessage());
    }

        $response = [
            'arguments' => [
                ['key' => ['value' => 'redeem_voucher_by_customer_result'], 'value' => ['value' => 'REDEEMED']],
                ['key' => ['value' => 'success_message'], 'value' => ['value' => 'Bon Mambopay encaissé avec succès']],
                ['key' => ['value' => 'voucher_name'], 'value' => ['value' => $voucher->voucher_name]],
                ['key' => ['value' => 'new_voucher_code'], 'value' => ['value' => $newVoucherCode]],
                ['key' => ['value' => 'new_voucher_amount'], 'value' => ['value' => $newVoucherAmount]],
            ]
        ];

    } else {

        \Log::info('FCM Print server request (partial redemption) sent for agent' . $agent->agent_code);

        // Make HTTP Call here
         // Fire-and-forget FCM push
          try {
            $fcmUrl = 'https://api.mambopay.net/api/test-fcm-push/' . $agent->agent_code;

            $queryParams = [
                'type'          => 'redemption',
                'voucher_code'  => $voucher->voucher_code,
                'redeem_amount' => (string) $amount,
                'new_code'      => $newVoucherCode ?? 'N/A',
                'new_amount'    => $newVoucherAmount ?? 'N/A',
                'message'       => $amount == $voucher->amount
                    ? 'Voucher fully redeemed successfully!'
                    : 'Voucher partially redeemed. New code: ' . ($newVoucherCode ?? 'N/A'),
                'timestamp'     => now()->toIso8601String(),
            ];

            //store  PrintJob to  BD
            $printJob = \App\Models\PrintJob::create([
                'agent_code'     => $agent->agent_code,
                'type'           => 'redemption',
                'voucher_code'   => $voucher->voucher_code,
                'redeem_amount'  => $amount,
                'new_code'       => $newVoucherCode,
                'new_amount'     => $newVoucherAmount,
                'message'        => $queryParams['message'],
                'payload'        => json_encode($queryParams),
            ]);

            // Fire-and-forget GET request with query params
            Http::async()->get($fcmUrl, $queryParams)
                ->then(function ($fcmResponse) {
                    if ($fcmResponse->successful()) {
                        \Log::info('FCM push success:', $fcmResponse->json());
                    } else {
                        \Log::error('FCM push failed:', [
                            'status' => $fcmResponse->status(),
                            'body'   => $fcmResponse->body(),
                        ]);
                    }
                })->wait(false); // Don't block

        } catch (\Exception $e) {
            \Log::error('FCM push exception: ' . $e->getMessage());
        }

        $response = [
            'arguments' => [
                ['key' => ['value' => 'redeem_voucher_by_customer_result'], 'value' => ['value' => 'PARTIALLY_REDEEMED']],
                ['key' => ['value' => 'success_message'], 'value' => ['value' => 'Bon Mambopay encaissé avec succès']],
                ['key' => ['value' => 'voucher_name'], 'value' => ['value' => $voucher->voucher_name]],
                ['key' => ['value' => 'new_voucher_code'], 'value' => ['value' => $newVoucherCode]],
                ['key' => ['value' => 'new_voucher_amount'], 'value' => ['value' => $newVoucherAmount]],
            ]
        ];

    }





        Log::info('Redeem - PENDING', ['ext_id' => $ext_id_txn_tracker, 'response' => $response]);
        return response()->json($response, 200);
    }

    public function printJobList($agentCode)
    {
        return PrintJob::where('agent_code',$agentCode)
            ->latest()
            ->take(10)
            ->get();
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




     public function loginCustomerVia3ppApp(Request $request)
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
        $customerByMsisdn = AppCustomer::where('msisdn', $msisdn)->first();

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
        $customer = AppCustomer::where('msisdn', $msisdn)->where('passcode', $passcode)->where('status', 'active')->first();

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
                        'value' => ['value' => 'Un compte est déjà enregistré avec ce numéro']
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
        $customer_check = Customer::where('msisdn', $msisdn)
                    ->where('status', 'active')
                    ->first();

        if ($customer_check) {

            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => [
                            'value' => 'Un compte est déjà enregistré avec ce numéro. Utilisez ce code PIN pour vous connecter : ' . $customer_check->passcode
                        ]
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

       

        // Log the final success response
        Log::info('Customer registration via app succeeded:', $response);

        // Log session data
        $this->logSessionData($request, $response);

        return response()->json($response, 200);
    }





    //////////////3PP////////////

     public function registerCustomerVia3ppApp(Request $request)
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

        // Log received parameters after validation
        Log::info('Received registration parameters:', [
            'msisdn' => $msisdn,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => $gender,
            'date_of_birth' => $dateOfBirth
        ]);

        
        // Check if msisdn already exists with status = pending
        $existing = AppCustomer::where('msisdn', $msisdn)->where('status', 'pending');

        if ($existing->exists()) {
            // Delete the existing record
            $existing->delete();

            Log::info('Customer registration: Existing pending MSISDN deleted', [
                'msisdn' => $msisdn
            ]);
        }
       

        // Check if msisdn already exists
        $customer_check = AppCustomer::where('msisdn', $msisdn)
                    ->where('status', 'active')
                    ->first();

        if ($customer_check) {

            $response = [
                'arguments' => [
                    [
                        'key' => ['value' => 'register_customer_result'],
                        'value' => ['value' => 'FAILED']
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => [
                            'value' => 'Un compte est déjà enregistré avec ce numéro. Utilisez ce code PIN pour vous connecter : ' . $customer_check->passcode
                        ]
                    ]
                ]
            ];

            Log::warning('Customer registration failed: MSISDN already exists', $response);

            return response()->json($response, 200);
        }

        // Create a new customer
        $customer = AppCustomer::create([
            'msisdn' => $msisdn,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => $gender,
            'date_of_birth' => $dateOfBirth,
            'passcode' => $passcode,
            'registration_date' => now(),
            'user_type' => 'customer',
            'status' => 'active',
            'thirdparty' => 'MamboGIFT',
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
        Log::info('Customer registration via app succeeded:', $response);

        // Log session data
        $this->logSessionData($request, $response);

        return response()->json($response, 200);
    }




    ///////////end 3PP///////////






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




    /////////////// NEW CREATE VOUCHER METHOD TO SUPPORT APP /////////



        public function createVoucherViaApp(Request $request)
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

            $provider = strtoupper((string) (
                $this->getArgumentValue($request->arguments, 'momo_provider') ?: 'MTN'
            ));

            if (!in_array($provider, ['MTN', 'AIRTEL'], true)) {
                return response()->json([
                    'arguments' => [
                        ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                        ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Unsupported Mobile Money provider']],
                    ],
                ], 200);
            }

            $voucherType = strtoupper($this->getArgumentValue($request->arguments, 'voucher_type') ?: 'SINGLE');
            $categoriesJson = $this->getArgumentValue($request->arguments, 'voucher_categories_json');
            $categorySelections = [];

            if ($voucherType === 'MULTIPLE') {
                $categorySelections = json_decode($categoriesJson ?: '[]', true);

                if (!is_array($categorySelections) || count($categorySelections) < 2) {
                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'At least two voucher categories are required']],
                        ],
                    ], 200);
                }

                $categoryIds = array_values(array_unique(array_filter(array_map(
                    fn ($item) => (string) ($item['category_id'] ?? ''),
                    $categorySelections
                ))));

                if (count($categoryIds) !== count($categorySelections)) {
                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Duplicate or invalid category selection']],
                        ],
                    ], 200);
                }

                $categories = VoucherCategory::whereIn('id', $categoryIds)->get()->keyBy(fn ($category) => (string) $category->id);
                if ($categories->count() !== count($categoryIds)) {
                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'One or more voucher categories are invalid']],
                        ],
                    ], 200);
                }

                foreach ($categorySelections as $selection) {
                    $categoryId = (string) ($selection['category_id'] ?? '');
                    $merchantIdForCategory = $selection['merchant_id'] ?? null;

                    if ($merchantIdForCategory && !str_ends_with((string) $merchantIdForCategory, '_TLM')) {
                        $merchantBelongsToCategory = MerchantVoucherCategory::where('merchant_id', $merchantIdForCategory)
                            ->where('voucher_id', $categoryId)
                            ->exists();

                        if (!$merchantBelongsToCategory) {
                            return response()->json([
                                'arguments' => [
                                    ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'A selected merchant does not belong to its category']],
                                ],
                            ], 200);
                        }
                    }
                }

                // Backward compatibility: the legacy create path still needs one merchant_id.
                $firstSelection = $categorySelections[0];
                $firstCategoryId = (string) ($firstSelection['category_id'] ?? '');
                $firstMerchantId = $firstSelection['merchant_id'] ?? null;

                if ($firstCategoryId === '') {
                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'The first category is invalid']],
                        ],
                    ], 200);
                }

                $merchantId = $firstMerchantId ?: ($firstCategoryId . '_TLM');
            }

            $sessionIdentifier = $request->sessionIdentifier;
            $journeyIdentifier = $request->journeyIdentifier;
            $status = 'PENDING';


            // Check if merchant_id contains '_ALL' and extract the numeric part before it
            $rawMerchantId = (string) $merchantId;
            $isAnyMerchant = str_ends_with($rawMerchantId, '_TLM');

            $merchant_locked = $isAnyMerchant ? 'false' : 'true';
            $locked_merchant_id = $isAnyMerchant ? null : (int) $rawMerchantId;

            if ($isAnyMerchant) {
                $categoryId = (int) str_replace('_TLM', '', $rawMerchantId);
                $merchant = null;
            } else {
                $merchant = Merchant::find((int) $rawMerchantId);
                if (!$merchant) {
                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Invalid merchant_id']],
                        ],
                    ], 200);
                }
                $categoryId = (int) $merchant->category_id;
            }


            $commission_fees = ceil(0.0 * $voucherAmount);
            $wallet_collection_fees = ceil(0.035 * $voucherAmount);
            $wallet_payout_fees = ceil(0.0 * $voucherAmount);


            $total_fees = $this->roundToNearestFiveOrZero($commission_fees + $wallet_collection_fees + $wallet_payout_fees);

            // Calculate total and round it to the nearest allowed denomination
            // Call the function properly using `$this->` since it is defined in the same class
            $voucherAmount_plus_fees = $voucherAmount + $total_fees;
           
              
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
            $voucherValidityId = (int) $this->getArgumentValue(
                $request->arguments,
                'voucher_validity_id'
            );

            $voucherValidity = VoucherValidity::find($voucherValidityId);

            if (!$voucherValidity) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Invalid voucher_validity_id'],
                        ],
                    ],
                ];

                Log::warning('createVoucherViaApp - Invalid voucher validity', [
                    'voucher_validity_id' => $voucherValidityId,
                ]);

                return response()->json($response, 200);
            }

            $customMessage = trim((string) $this->getArgumentValue(
                $request->arguments,
                'custom_message'
            ));

            $scheduleEnabled = filter_var(
                $this->getArgumentValue($request->arguments, 'schedule_enabled'),
                FILTER_VALIDATE_BOOLEAN
            );

            $scheduledForRaw = $this->getArgumentValue(
                $request->arguments,
                'scheduled_for'
            );

            $scheduledFor = null;

            if ($customMessage !== '') {
                $customMessage = mb_substr($customMessage, 0, 180);
            }

            if ($scheduleEnabled) {
                if (!$scheduledForRaw) {
                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'scheduled_for is required when scheduling is enabled']],
                        ],
                    ], 200);
                }

                try {
                    // Flutter sends an ISO-8601 UTC value ending in Z.
                    $scheduledFor = Carbon::parse($scheduledForRaw)->utc();
                } catch (\Throwable $exception) {
                    Log::warning('createVoucherViaApp - Invalid scheduled_for', [
                        'scheduled_for' => $scheduledForRaw,
                        'message' => $exception->getMessage(),
                    ]);

                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Invalid scheduled activation date']],
                        ],
                    ], 200);
                }

                if (!$scheduledFor->isFuture()) {
                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'The activation date must be in the future']],
                        ],
                    ], 200);
                }

                // Scheduled vouchers begin their validity period at maturity.
                $validityStart = $scheduledFor->copy();
            } else {
                // Immediate vouchers begin their validity period immediately.
                $validityStart = now()->utc();
            }

            $voucherExpiryDate = $validityStart
                ->copy()
                ->addDays((int) $voucherValidity->no_of_days);




            $customMessage = trim((string) $this->getArgumentValue($request->arguments, 'custom_message'));
            $scheduleEnabled = filter_var(
                $this->getArgumentValue($request->arguments, 'schedule_enabled'),
                FILTER_VALIDATE_BOOLEAN,
            );
            $scheduledForRaw = trim((string) $this->getArgumentValue($request->arguments, 'scheduled_for'));
            $scheduledFor = null;

            if ($customMessage !== '') {
                $customMessage = mb_substr($customMessage, 0, 180);
            }

            if ($scheduleEnabled) {
                try {
                    $scheduledFor = Carbon::parse($scheduledForRaw)->utc();
                } catch (\Throwable $exception) {
                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Invalid scheduled activation date']],
                        ],
                    ], 200);
                }

                if (!$scheduledFor->isFuture()) {
                    return response()->json([
                        'arguments' => [
                            ['key' => ['value' => 'create_voucher_result'], 'value' => ['value' => 'FAILED']],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'The activation date must be in the future']],
                        ],
                    ], 200);
                }

              
            } else {
                $scheduledFor = null;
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
                    'payment_provider' => $provider === 'AIRTEL'
                        ? 'Airtel Money CongoBrazzaville'
                        : 'MTN CongoBrazzaville',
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
                'payment_provider'    => $provider === 'AIRTEL'
                    ? 'Airtel Money CongoBrazzaville'
                    : 'MTN CongoBrazzaville',
                'external_txn_id'     => $xReferenceId,
                'transaction_status'  => 'PENDING',
                'status'              => $status,
                'merchant_locked'     => $merchant_locked, // true or false
                'locked_merchant_id'  => $locked_merchant_id, // only works in case merchant_locked is true
                'session_identifier'  => $sessionIdentifier,
                'journey_identifier'  => $journeyIdentifier,
                'merchant_name' => $isAnyMerchant
                    ? 'Tous Les Marchands'
                    : $merchant->merchant_name,
                'voucher_expiry_date' => $voucherExpiryDate,
                'sender_msisdn'       => $msisdn,
                'merchant_id' => $isAnyMerchant
                    ? null
                    : $merchant->id,
                'status_message'      => 'En attente de paiement',
                'commission_fees'     => $commission_fees,
                'wallet_collection_fees'=> $wallet_collection_fees,
                'wallet_payout_fees' => $wallet_payout_fees,
                'total_fees'  => $total_fees,
                'voucher_type' => $voucherType,
                'initial_amount' => $voucherAmount,
                'topup_total_amount' => 0,
                'topup_count' => 0,
                'balance_version' => 1,
                'custom_message' => $customMessage !== '' ? $customMessage : null,
                'schedule_enabled' => $scheduleEnabled,
                'scheduled_for' => $scheduledFor,
                'availability_status' => $scheduleEnabled ? 'SCHEDULED' : 'ACTIVE',
                'activated_at' => $scheduleEnabled ? null : now()->utc(),
            ]);

            if ($voucherType === 'MULTIPLE') {
                foreach ($categorySelections as $selection) {
                    $categoryId = (int) $selection['category_id'];
                    $merchantIdForCategory = $selection['merchant_id'] ?? null;
                    $category = VoucherCategory::findOrFail($categoryId);
                    $merchant = $merchantIdForCategory && !str_ends_with((string) $merchantIdForCategory, '_TLM')
                        ? Merchant::find($merchantIdForCategory)
                        : null;

                    CustomerVoucherCategory::create([
                        'customer_voucher_id' => $customerVoucher->id,
                        'category_id' => $category->id,
                        'category_name' => $category->category_name,
                        'merchant_id' => $merchant?->id,
                        'merchant_name' => $merchant?->merchant_name,
                    ]);
                }
            } else {
                CustomerVoucherCategory::create([
                    'customer_voucher_id' => $customerVoucher->id,
                    'category_id' => $customerVoucher->voucher_id,
                    'category_name' => $customerVoucher->voucher_name,
                    'merchant_id' => $customerVoucher->merchant_locked === 'true'
                        ? (is_numeric($customerVoucher->merchant_id) ? $customerVoucher->merchant_id : null)
                        : null,
                    'merchant_name' => $customerVoucher->merchant_name,
                ]);
            }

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
                ],
                [
                    'key' => ['value' => 'voucher_type'],
                    'value' => ['value' => $createdVoucher->voucher_type],
                ],
                [
                    'key' => ['value' => 'voucher_categories_json'],
                    'value' => ['value' => json_encode($createdVoucher->categories->map(fn ($category) => [
                        'category_id' => (string) $category->category_id,
                        'category_name' => $category->category_name,
                        'merchant_id' => $category->merchant_id,
                        'merchant_name' => $category->merchant_name,
                    ])->values())],
                ],
                [
                    'key' => ['value' => 'custom_message'],
                    'value' => ['value' => $customerVoucher->custom_message ?? ''],
                ],
                [
                    'key' => ['value' => 'schedule_enabled'],
                    'value' => ['value' => $customerVoucher->schedule_enabled ? 'true' : 'false'],
                ],
                [
                    'key' => ['value' => 'is_scheduled'],
                    'value' => ['value' => $customerVoucher->schedule_enabled ? 'true' : 'false'],
                ],
                [
                    'key' => ['value' => 'scheduled_for'],
                    'value' => ['value' => optional($customerVoucher->scheduled_for)->toIso8601String() ?? ''],
                ],
                [
                    'key' => ['value' => 'availability_status'],
                    'value' => ['value' => $customerVoucher->availability_status],
                ],
            ];

            // Log the successful voucher creation
            Log::info('createVoucher - Voucher created successfully', [
                'voucher_id'          => $createdVoucher->id,
                'voucher_code'        => $createdVoucher->voucher_code,
                'voucher_expiry_date' => $createdVoucher->voucher_expiry_date,
                'status'              => $createdVoucher->status
            ]);

            
            // Initiate only through the selected provider for the App journey.
            if ($provider === 'AIRTEL') {
                InitiateAirtelVoucherCollection::dispatch(
                    voucherId: $createdVoucher->id,
                    payerMsisdn: $msisdn,
                    amount: $voucherAmount_plus_fees,
                    reference: $xReferenceId,
                )->onQueue('payments');
            } else {
                // Preserve the existing MTN App behavior.
                SendMoMoApiRequest::dispatch($msisdn, $voucherAmount_plus_fees, $xReferenceId);
                CheckTransactionStatus::dispatch($xReferenceId);
            }     

            // Step 11: Prepare and log the USSD response
            $response = ['arguments' => $responseArguments];
            Log::info('createVoucher - Final Response', $response);
            return response()->json($response);
        }

    

    ///////////// END METHOD /////////////////////////////////////////



        public function createVoucherTopupViaApp(Request $request)
        {
            $voucherId = $this->getArgumentValue(
                $request->arguments ?? [],
                'voucher_id'
            );

            $amount = (float) $this->getArgumentValue(
                $request->arguments ?? [],
                'topup_amount'
            );

            $msisdn = $this->getArgumentValue(
                $request->arguments ?? [],
                'ACCOUNT_HOLDER_MSISDN'
            );

            $reference = $this->getArgumentValue(
                $request->arguments ?? [],
                'topup_reference'
            ) ?: Uuid::uuid4()->toString();

            $provider = strtoupper((string) (
                $this->getArgumentValue(
                    $request->arguments ?? [],
                    'momo_provider'
                ) ?: 'MTN'
            ));

            if (!in_array($provider, ['MTN', 'AIRTEL'], true)) {
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'topup_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Unsupported Mobile Money provider'],
                        ],
                    ],
                ], 200);
            }

            if (!$voucherId || !$msisdn || $amount <= 0) {
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'topup_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => [
                                'value' => 'voucher_id, topup_amount and ACCOUNT_HOLDER_MSISDN are required',
                            ],
                        ],
                    ],
                ], 200);
            }

            $voucher = $this->findVoucherForAccount(
                (string) $voucherId,
                (string) $msisdn
            );

            if (!$voucher) {
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'topup_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Voucher not found for this account'],
                        ],
                    ],
                ], 200);
            }

            try {
                $topup = app(VoucherTopupService::class)->createPending(
                    voucher: $voucher,
                    reference: $reference,
                    amount: $amount,
                    payerMsisdn: $msisdn,
                    sessionIdentifier: $request->sessionIdentifier,
                    journeyIdentifier: $request->journeyIdentifier,
                );

                if ($provider === 'AIRTEL') {
                    InitiateAirtelTopupCollection::dispatch(
                        topupId: $topup->id,
                        payerMsisdn: $msisdn,
                        amount: $amount,
                        reference: $reference,
                    )->onQueue('payments');
                } else {
                    SendMoMoApiRequest::dispatch(
                        $msisdn,
                        $amount,
                        $reference
                    );

                    CheckVoucherTopupStatus::dispatch($reference)
                        ->delay(now()->addSeconds(10));
                }

                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'topup_result'],
                            'value' => ['value' => 'PENDING'],
                        ],
                        [
                            'key' => ['value' => 'topup_id'],
                            'value' => ['value' => (string) $topup->id],
                        ],
                        [
                            'key' => ['value' => 'topup_reference'],
                            'value' => ['value' => $topup->topup_reference],
                        ],
                        [
                            'key' => ['value' => 'topup_amount'],
                            'value' => ['value' => (string) $topup->amount],
                        ],
                        [
                            'key' => ['value' => 'voucher_amount'],
                            'value' => ['value' => (string) $voucher->amount],
                        ],
                    ],
                ], 200);
            } catch (\Illuminate\Validation\ValidationException $exception) {
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'topup_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => [
                                'value' => $exception->validator->errors()->first(),
                            ],
                        ],
                    ],
                ], 200);
            } catch (\Throwable $exception) {
                Log::error('createVoucherTopupViaApp failed', [
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);

                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'topup_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => [
                                'value' => 'Unable to initiate voucher top-up',
                            ],
                        ],
                    ],
                ], 200);
            }
        }




        protected function findVoucherForAccount(string $voucherId, string $msisdn): ?CustomerVoucher
        {
            return CustomerVoucher::whereKey($voucherId)
                ->where(function ($query) use ($msisdn) {
                    $query->where('sender_msisdn', $msisdn)
                        ->orWhere('receiver_msisdn', $msisdn);
                })
                ->first();
        }


        public function createVoucherTopup(Request $request)
        {
            $voucherId = $this->getArgumentValue($request->arguments, 'voucher_id');
            $amount = (float) $this->getArgumentValue($request->arguments, 'topup_amount');
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            $reference = $this->getArgumentValue($request->arguments, 'topup_reference') ?: Uuid::uuid4()->toString();

            if (!$voucherId || !$msisdn || $amount <= 0) {
                return response()->json([
                    'arguments' => [
                        ['key' => ['value' => 'topup_result'], 'value' => ['value' => 'FAILED']],
                        ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'voucher_id, topup_amount and ACCOUNT_HOLDER_MSISDN are required']],
                    ],
                ], 200);
            }

            $voucher = $this->findVoucherForAccount($voucherId, $msisdn);
            if (!$voucher) {
                return response()->json([
                    'arguments' => [
                        ['key' => ['value' => 'topup_result'], 'value' => ['value' => 'FAILED']],
                        ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Voucher not found for this account']],
                    ],
                ], 200);
            }

            try {
                $topup = app(VoucherTopupService::class)->createPending(
                    voucher: $voucher,
                    reference: $reference,
                    amount: $amount,
                    payerMsisdn: $msisdn,
                    sessionIdentifier: $request->sessionIdentifier,
                    journeyIdentifier: $request->journeyIdentifier,
                );

                SendMoMoApiRequest::dispatch($msisdn, $amount, $reference);
                CheckVoucherTopupStatus::dispatch($reference)->delay(now()->addSeconds(10));

                return response()->json([
                    'arguments' => [
                        ['key' => ['value' => 'topup_result'], 'value' => ['value' => 'PENDING']],
                        ['key' => ['value' => 'topup_id'], 'value' => ['value' => (string) $topup->id]],
                        ['key' => ['value' => 'topup_reference'], 'value' => ['value' => $topup->topup_reference]],
                        ['key' => ['value' => 'topup_amount'], 'value' => ['value' => (string) $topup->amount]],
                        ['key' => ['value' => 'voucher_amount'], 'value' => ['value' => (string) $voucher->amount]],
                    ],
                ], 200);
            } catch (\Illuminate\Validation\ValidationException $e) {
                return response()->json([
                    'arguments' => [
                        ['key' => ['value' => 'topup_result'], 'value' => ['value' => 'FAILED']],
                        ['key' => ['value' => 'failure_reason'], 'value' => ['value' => $e->validator->errors()->first()]],
                    ],
                ], 200);
            }
        }


        public function getCustomerVoucherTopupStatus(Request $request)
        {
            $topupId = $this->getArgumentValue($request->arguments, 'topup_id');
            $voucherId = $this->getArgumentValue($request->arguments, 'voucher_id');
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            $voucher = $this->findVoucherForAccount((string) $voucherId, (string) $msisdn);
            $topup = $voucher
                ? CustomerVoucherTopup::where('id', $topupId)->where('customer_voucher_id', $voucher->id)->first()
                : null;

            if (!$topup) {
                return response()->json([
                    'arguments' => [
                        ['key' => ['value' => 'topup_result'], 'value' => ['value' => 'FAILED']],
                        ['key' => ['value' => 'failure_reason'], 'value' => ['value' => 'Top-up not found']],
                    ],
                ], 200);
            }

            return response()->json([
                'arguments' => [
                    ['key' => ['value' => 'topup_id'], 'value' => ['value' => (string) $topup->id]],
                    ['key' => ['value' => 'topup_reference'], 'value' => ['value' => $topup->topup_reference]],
                    ['key' => ['value' => 'topup_status'], 'value' => ['value' => $topup->status]],
                    ['key' => ['value' => 'topup_amount'], 'value' => ['value' => (string) $topup->amount]],
                    ['key' => ['value' => 'previous_amount'], 'value' => ['value' => (string) $topup->previous_amount]],
                    ['key' => ['value' => 'new_amount'], 'value' => ['value' => (string) $topup->new_amount]],
                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => $topup->failure_reason]],
                ],
            ], 200);
        }


        protected function listCustomerVoucherTopups(Request $request)
        {
            $voucherId = $this->getArgumentValue($request->arguments, 'voucher_id');
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            $voucher = $this->findVoucherForAccount((string) $voucherId, (string) $msisdn);

            if (!$voucher) {
                return response()->json(['argumentsList' => []], 200);
            }

            $topups = CustomerVoucherTopup::where('customer_voucher_id', $voucher->id)
                ->latest()
                ->get();

            return response()->json([
                'argumentsList' => $topups->map(fn ($topup) => [
                    'arguments' => [
                        ['key' => ['value' => 'topup_id'], 'value' => ['value' => (string) $topup->id]],
                        ['key' => ['value' => 'voucher_id'], 'value' => ['value' => (string) $voucher->id]],
                        ['key' => ['value' => 'topup_reference'], 'value' => ['value' => $topup->topup_reference]],
                        ['key' => ['value' => 'topup_amount'], 'value' => ['value' => (string) $topup->amount]],
                        ['key' => ['value' => 'previous_amount'], 'value' => ['value' => (string) $topup->previous_amount]],
                        ['key' => ['value' => 'new_amount'], 'value' => ['value' => (string) $topup->new_amount]],
                        ['key' => ['value' => 'topup_status'], 'value' => ['value' => $topup->status]],
                        ['key' => ['value' => 'created_at'], 'value' => ['value' => optional($topup->created_at)->toIso8601String()]],
                        ['key' => ['value' => 'completed_at'], 'value' => ['value' => optional($topup->completed_at)->toIso8601String()]],
                        ['key' => ['value' => 'failure_reason'], 'value' => ['value' => $topup->failure_reason]],
                    ],
                ])->values(),
            ], 200);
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

            $commission_fees = ceil(0.0 * $voucherAmount);
            $wallet_collection_fees = ceil(0.035 * $voucherAmount);
            $wallet_payout_fees = ceil(0.0 * $voucherAmount);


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

            $voucherValidityId = (int) $this->getArgumentValue(
                $request->arguments,
                'voucher_validity_id'
            );

            $voucherValidity = VoucherValidity::find($voucherValidityId);

            if (!$voucherValidity) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'create_voucher_result'],
                            'value' => ['value' => 'FAILED'],
                        ],
                        [
                            'key' => ['value' => 'failure_reason'],
                            'value' => ['value' => 'Invalid voucher_validity_id'],
                        ],
                    ],
                ];

                Log::warning('createVoucherViaApp - Invalid voucher validity', [
                    'voucher_validity_id' => $voucherValidityId,
                    'response' => $response,
                ]);

                return response()->json($response, 200);
            }

            $voucherExpiryDate = now()->addDays((int) $voucherValidity->no_of_days);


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
                    'payment_provider'      => $provider === 'AIRTEL'
                        ? 'Airtel Money CongoBrazzaville'
                        : 'MTN CongoBrazzaville',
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
                'voucher_type' => 'SINGLE',
                'initial_amount' => $voucherAmount,
                'topup_total_amount' => 0,
                'topup_count' => 0,
                'balance_version' => 1,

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

            $voucherID = $this->getArgumentValue($request->arguments, 'voucher_id');
            $msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');

            if (!$voucherID || !$msisdn) {
                return response()->json(['error' => 'VOUCHER_ID and ACCOUNT_HOLDER_MSISDN are required'], 200);
            }

            $voucher = CustomerVoucher::where('id', $voucherID)->first();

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
                        'key' => ['value' => 'sender_msisdn'],
                        'value' => ['value' => $voucher->sender_msisdn]
                    ],
                     [
                        'key' => ['value' => 'receiver_msisdn'],
                        'value' => ['value' => $voucher->receiver_msisdn]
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
                        'value' => ['value' => $voucher->amount]
                    ],
                    [
                        'key' => ['value' => 'voucher_type'],
                        'value' => ['value' => $voucher->voucher_type ?: 'SINGLE'],
                    ],
                    [
                        'key' => ['value' => 'voucher_amount'],
                        'value' => ['value' => (string) $voucher->amount],
                    ],
                    [
                        'key' => ['value' => 'voucher_categories_json'],
                        'value' => ['value' => json_encode($voucher->categories()->get()->map(fn ($category) => [
                            'category_id' => (string) $category->category_id,
                            'category_name' => $category->category_name,
                            'merchant_id' => $category->merchant_id,
                            'merchant_name' => $category->merchant_name,
                        ])->values())],
                    ],
                    [
                        'key' => ['value' => 'topup_total_amount'],
                        'value' => ['value' => (string) $voucher->topup_total_amount],
                    ],
                    [
                        'key' => ['value' => 'topup_count'],
                        'value' => ['value' => (string) $voucher->topup_count],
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
                        'value' => [
                            'value' => iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $voucher->status_message)
                        ],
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
                        'value' => [
                            'value' => iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $voucher->status_message)
                        ],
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

                // Check if the agent exists in the agents table
                $agent_to_redeem = Agent::where('msisdn', $agentMsisdn)->first();
                if (!$agent_to_redeem) {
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

                $voucher_to_be_redeemed = CustomerVoucher::where('voucher_code', $voucherCode)->first();
                if (!$voucher_to_be_redeemed) {
                    return $this->responseError('Voucher introuvable'); // or your own format
                }

                if ($voucher_to_be_redeemed->voucher_id != $agent->category->id) {
                    $response = [
                        'arguments' => [
                            [
                                'key' => ['value' => 'redeem_voucher_result'],
                                'value' => ['value' => 'Bon incompatible! Ne peut être encaissé auprès de ce marchand. Merci.'], 
                            ]
                        ]
                    ];

                    Log::info('redeemVoucher - Agent Category Mismatch', [
                        'agent_category' => $agent_to_redeem->category->id ?? null,
                        'voucher_category' => $voucher_to_be_redeemed->voucher_id,
                        'agent_code' => $agent_to_redeem->agent_code,
                        'voucher_code' => $voucher_to_be_redeemed->voucher_code,
                    ]);

                    return response()->json($response, 200);
                }

                if ($voucher_to_be_redeemed->merchant_locked=="true" && $voucher_to_be_redeemed->merchant_id != $agent->merchant_id) {
                    $response = [
                        'arguments' => [
                            [
                                'key' => ['value' => 'redeem_voucher_result'],
                                'value' => ['value' => 'Bon incompatible! Ne peut être encaissé auprès de ce marchand. Merci.'], 
                            ]
                        ]
                    ];

                    Log::info('redeemVoucher - Locked Voucher Agent Category Mismatch', [
                        'agent_category' => $agent->category->id ?? null,
                        'voucher_category' => $voucher_to_be_redeemed->voucher_id,
                        'agent_code' => $agent->agent_code,
                        'voucher_code' => $voucher_to_be_redeemed->voucher_code,
                    ]);

                    return response()->json($response, 200);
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
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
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
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
                            'value' => ['value' => 'code invalide ou agent non autorisé'], // Agent not found AGENT_NOT_ALLOWED
                        ]
                    ]
                ];
                Log::info('redeemVoucher - Agent Not Found', $response);
                return response()->json($response, 200);
            }

            $voucher_to_be_redeemed = CustomerVoucher::where('voucher_code', $voucherCode)->first();
            if (!$voucher_to_be_redeemed) {
                return $this->responseError('Voucher introuvable'); // or your own format
            }

            if ($voucher_to_be_redeemed->voucher_id != $agent->category->id) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
                            'value' => ['value' => 'Bon incompatible! Ne peut être encaissé auprès de ce marchand. Merci.'], 
                        ]
                    ]
                ];

                Log::info('redeemVoucher - Agent Category Mismatch', [
                    'agent_category' => $agent->category->id ?? null,
                    'voucher_category' => $voucher_to_be_redeemed->voucher_id,
                    'agent_code' => $agent->agent_code,
                    'voucher_code' => $voucher_to_be_redeemed->voucher_code,
                ]);

                return response()->json($response, 200);
            }

            if ($voucher_to_be_redeemed->merchant_locked=="true" && $voucher_to_be_redeemed->merchant_id != $agent->merchant_id) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
                            'value' => ['value' => 'Bon incompatible! Ne peut être encaissé auprès de ce marchand. Merci.'], 
                        ]
                    ]
                ];

                Log::info('redeemVoucher - Locked Voucher Agent Category Mismatch', [
                    'agent_category' => $agent->category->id ?? null,
                    'voucher_category' => $voucher_to_be_redeemed->voucher_id,
                    'agent_code' => $agent->agent_code,
                    'voucher_code' => $voucher_to_be_redeemed->voucher_code,
                ]);

                return response()->json($response, 200);
            }



            $ext_id_check = VoucherRedemption::where('ext_tracking_id', $ext_reference_id)->exists();
            if ($ext_id_check) {
                $response = [
                    'arguments' => [
                        [
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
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
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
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
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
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
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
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
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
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
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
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
                                'key' => ['value' => 'redeem_voucher_via_app_result'],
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
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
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
                            'key' => ['value' => 'redeem_voucher_via_app_result'],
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


                //Send FCM PUSH Notification to server to print//////
                
             // After successful redemption...
                \Log::info("FCM push started for agent: {$agent->agent_code}");
                // Prepare real push data
                $pushData = [
                    'type'          => 'redemption',
                    'agent_code'    => $agent->agent_code,
                    'voucher_code'  => $voucher->voucher_code,
                    'redeem_amount' => (string) $amount,
                    'new_code'      => $newVoucherCode ?? 'N/A',
                    'new_amount'    => $newVoucherAmount ?? 'N/A',
                    'message'       => $amount == $voucher->amount
                        ? 'Voucher fully redeemed successfully!'
                        : 'Voucher partially redeemed. New code: ' . ($newVoucherCode ?? 'N/A'),
                    'timestamp'     => now()->toIso8601String(),
                ];

                // Send using the protected helper
                $success = $this->send_fcm_request(
                    $agent,
                    $pushData,
                    'Voucher Redeemed',
                    $pushData['message']
                );

                // Optional: add more logic based on $success
                if (!$success) {
                    \Log::info("FCM push not sent for agent: {$agent->agent_code}");
                }
                
                //end FCM Push notification//////////////////////////



                //////////////// send SMS 1 ///////////////////////////////////////////////

                //$sms_message = 'Bonjour, vous avez utilisé la totalité de votre coupon '.$voucher->voucher_name.' pour la somme de  ' .$amount. ' FCFA. Merci d’avoir choisi MamboPay.'; 

                $sms_message = 'Mission accomplie! Vous venez d’apporter un sourire au  '.$voucher->sender_msisdn.' . Votre geste d’amour '.$voucher->voucher_name.' à été entièrement utilisé pour un montant de ' .$amount. ' FCFA.  MamboPay vous  en félicite.';

                                
                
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


                //Send FCM PUSH Notification to server to print//////
                
                // Prepare data for the app
                $pushData = [
                    'type'          => 'redemption',
                    'agent_code'    => $agent->agent_code,
                    'voucher_code'  => $voucher->voucher_code,
                    'redeem_amount' => $amount,
                    'new_code'      => $newVoucherCode ?? 'N/A',
                    'new_amount'    => $newVoucherAmount ?? 'N/A',
                    'message'       => $amount == $voucher->amount 
                        ? 'Voucher fully redeemed successfully!'
                        : 'Voucher partially redeemed. New code: ' . ($newVoucherCode ?? 'N/A'),
                    'timestamp'     => now()->toIso8601String(),
                ];

                // Send push
                if ($agent->fcm_token) {
                    $fcm = app(\App\Services\FcmService::class);
                    $fcm->sendToToken(
                        $agent->fcm_token,
                        $pushData,
                        'Voucher Redeemed',           // visible title (optional)
                        $pushData['message']          // visible body (optional)
                    );

                    \Log::info("FCM data pushed to Firebase", $pushData);

                } else {
                    \Log::info("No FCM token for agent: $agent->agent_code");
                }
                
                //end FCM Push notification//////////////////////////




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

                $sms_message2 = 'Mission accomplie! vous venez d’apporter un sourire au  '.$voucher->receiver_msisdn.' . Votre geste d’amour '.$voucher->voucher_name.' vient d’etre partiellement utilisé chez '.$voucher->merchant_name.' pour un montant de '.$amount.' FCFA.  MamboPay vous en Félicite';
                                
                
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
            $categories = VoucherCategory::where('status', 'active')->orderByRaw('CASE WHEN ranking IS NULL OR ranking = "" THEN 1 ELSE 0 END')->orderByRaw('CAST(ranking AS UNSIGNED) ASC')->get();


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
            $categories = VoucherCategory::where('status', 'active')->orderByRaw('CASE WHEN ranking IS NULL OR ranking = "" THEN 1 ELSE 0 END')->orderByRaw('CAST(ranking AS UNSIGNED) ASC')->get();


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
            /*
           $merchants = Merchant::whereIn('id', $merchantVoucherCategories)
            ->where('status', 'active')
            ->get();
            */

            $merchants = Merchant::whereIn('id', $merchantVoucherCategories)
            ->where('status', 'active')
            ->orderByRaw("
                CASE 
                    WHEN ranking IS NULL OR ranking = 'N/A' THEN 1 
                    ELSE 0 
                END
            ")
            ->orderByRaw("CAST(ranking AS UNSIGNED)")
            ->get();


            // Step 4: Format the response with custom keys for merchant_id and merchant_name
            $formattedResponse = [];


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

        /*  ///consumed by App since no ASCI USSD characters

        protected function listCustomerGeneratedVouchers(Request $request)
        {
            $beneficiary_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$beneficiary_msisdn) {
                return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN is required'], 200);
            }            

            // Get today's date in Africa/Brazzaville timezone
            $today = Carbon::today(config('app.timezone')); // 2023-10-10 00:00:00

            $vouchers = CustomerVoucher::with('categories')->where('sender_msisdn', $beneficiary_msisdn)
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
                            'value' => ['value' => (string) $voucher->id],
                        ],
                        [
                            'key' => ['value' => 'voucher_category_id'],
                            'value' => ['value' => (string) $voucher->voucher_id],
                        ],
                        [
                            'key' => ['value' => 'voucher_type'],
                            'value' => ['value' => $voucher->voucher_type ?: 'SINGLE'],
                        ],
                        [
                            'key' => ['value' => 'voucher_categories_json'],
                            'value' => ['value' => json_encode($voucher->categories->map(fn ($category) => [
                                'category_id' => (string) $category->category_id,
                                'category_name' => $category->category_name,
                                'merchant_id' => $category->merchant_id,
                                'merchant_name' => $category->merchant_name,
                            ])->values())],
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
                            'value' => ['value' => VoucherCategory::find($voucher->voucher_id)?->category_name ?? 'N/A'],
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

        */


        protected function listCustomerGeneratedVouchers(Request $request)
        {
            $beneficiary_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$beneficiary_msisdn) {
                return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN is required'], 200);
            }            

            // Get today's date in Africa/Brazzaville timezone
            $today = Carbon::today(config('app.timezone')); // 2023-10-10 00:00:00

            $vouchers = CustomerVoucher::with('categories')->where('sender_msisdn', $beneficiary_msisdn)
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
                            'value' => ['value' => (string) $voucher->id],
                        ],
                        [
                            'key' => ['value' => 'voucher_category_id'],
                            'value' => ['value' => (string) $voucher->voucher_id],
                        ],
                        [
                            'key' => ['value' => 'voucher_type'],
                            'value' => ['value' => $voucher->voucher_type ?: 'SINGLE'],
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
                            'value' => ['value' => VoucherCategory::find($voucher->voucher_id)?->category_name ?? 'N/A'],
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
                            'value' => [
                                'value' => iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $voucher->status_message)
                            ],
                        ]
                    ]
                ];
            }

            // Log the formatted response
            \Log::info('listCustomerGeneratedVouchers response: ' . json_encode($formattedResponse));

            // Return the formatted response
            return response()->json(['argumentsList' => $formattedResponse['argumentsList']]);
        }



        /* //maintain for App not USSD
        protected function listCustomerReceivedVouchers(Request $request) 
        {
            $beneficiary_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$beneficiary_msisdn) {
                return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN is required'], 200);
            }

            // Retrieve customer vouchers based on beneficiary's msisdn (receiver_msisdn)
            // Get today's date in Africa/Brazzaville timezone
            $today = Carbon::today(config('app.timezone')); // 2023-10-10 00:00:00

            $vouchers = CustomerVoucher::with('categories')->where('receiver_msisdn', $beneficiary_msisdn)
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
                            'value' => ['value' => (string) $voucher->id],
                        ],
                        [
                            'key' => ['value' => 'voucher_category_id'],
                            'value' => ['value' => (string) $voucher->voucher_id],
                        ],
                        [
                            'key' => ['value' => 'voucher_type'],
                            'value' => ['value' => $voucher->voucher_type ?: 'SINGLE'],
                        ],
                        [
                            'key' => ['value' => 'voucher_categories_json'],
                            'value' => ['value' => json_encode($voucher->categories->map(fn ($category) => [
                                'category_id' => (string) $category->category_id,
                                'category_name' => $category->category_name,
                                'merchant_id' => $category->merchant_id,
                                'merchant_name' => $category->merchant_name,
                            ])->values())],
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
                            'value' => [
                                'value' => iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $voucher->status_message)
                            ],
                        ]
                    ]
                ];
            }

            // Log the formatted response
            Log::info('listCustomerREceivedVouchers response: ' . json_encode($formattedResponse));


            // Return the formatted response
            return response()->json(['argumentsList' => $formattedResponse['argumentsList']]);
        }
        */


        protected function listCustomerReceivedVouchers(Request $request) 
        {
            $beneficiary_msisdn = $this->getArgumentValue($request->arguments, 'ACCOUNT_HOLDER_MSISDN');
            if (!$beneficiary_msisdn) {
                return response()->json(['error' => 'ACCOUNT_HOLDER_MSISDN is required'], 200);
            }

            // Retrieve customer vouchers based on beneficiary's msisdn (receiver_msisdn)
            // Get today's date in Africa/Brazzaville timezone
            $today = Carbon::today(config('app.timezone')); // 2023-10-10 00:00:00

            $vouchers = CustomerVoucher::with('categories')->where('receiver_msisdn', $beneficiary_msisdn)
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
                            'value' => ['value' => (string) $voucher->id],
                        ],
                        [
                            'key' => ['value' => 'voucher_category_id'],
                            'value' => ['value' => (string) $voucher->voucher_id],
                        ],
                        [
                            'key' => ['value' => 'voucher_type'],
                            'value' => ['value' => $voucher->voucher_type ?: 'SINGLE'],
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
                            'value' => [
                                'value' => iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $voucher->status_message)
                            ],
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


        /**
         * Protected helper: Send FCM push to agent device
         */
        protected function send_fcm_request(Agent $agent, array $pushData, ?string $title = null, ?string $body = null): bool
        {
            if (!$agent->fcm_token) {
                Log::info("No FCM token for agent: {$agent->agent_code}");
                return false;
            }

            $fcm = app(FcmService::class);

            try {
                $messageId = $fcm->sendToToken(
                    $agent->fcm_token,
                    $pushData,
                    $title ?? 'MamboPay Notification',
                    $body ?? $pushData['message'] ?? 'A redemption occurred'
                );

                Log::info('FCM push successful', [
                    'agent_code' => $agent->agent_code,
                    'message_id' => $messageId,
                ]);

                return true;
            } catch (\Exception $e) {
                Log::error('FCM push failed', [
                    'agent_code' => $agent->agent_code,
                    'error'      => $e->getMessage(),
                ]);

                return false;
            }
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


        private function invoiceViewerMsisdn(Request $request): string
        {
            return Msisdn::normalize(
                $this->getArgumentValue(
                    $request->arguments ?? [],
                    'ACCOUNT_HOLDER_MSISDN'
                )
            );
        }


        private function invoiceIntegerArgument(Request $request, string $key): ?int
        {
            $value = $this->getArgumentValue($request->arguments ?? [], $key);

            if ($value === null || $value === '' || !ctype_digit((string) $value)) {
                return null;
            }

            return (int) $value;
        }


        private function invoiceOperationFailure(string $resultKey, string $reason)
        {
            return response()->json([
                'arguments' => [
                    [
                        'key' => ['value' => $resultKey],
                        'value' => ['value' => 'FAILED'],
                    ],
                    [
                        'key' => ['value' => 'failure_reason'],
                        'value' => ['value' => $reason],
                    ],
                ],
            ], 200);
        }

        private function invoiceArgumentValue(mixed $value): ?string
        {
            if ($value === null) {
                return null;
            }

            if ($value instanceof CarbonInterface) {
                return $value->toIso8601String();
            }

            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }

            return (string) $value;
        }


        private function invoiceArguments(CustomerInvoice $invoice, string $viewer): array
        {
            $direction = $invoice->directionFor($viewer);

            $counterpartyMsisdn = $direction === 'PAYABLE'
                ? $invoice->issuer_msisdn
                : $invoice->payer_msisdn;

            $fields = [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                // This is derived on the server. It is not read from the request.
                'invoice_direction' => $direction,
                'invoice_status' => $invoice->status,
                'counterparty_name' => $invoice->counterparty_name,
                'counterparty_msisdn' => $counterpartyMsisdn,
                'amount' => $invoice->amount,
                'amount_paid' => $invoice->amount_paid,
                'remaining_amount' => $invoice->remainingAmount(),
                'currency' => $invoice->currency,
                'issue_date' => $invoice->issued_at,
                'due_date' => $invoice->due_date,
                'recurrence_frequency' => $invoice->recurrence_frequency,
                'recurrence_interval' => $invoice->recurrence_interval,
                'next_due_date' => $invoice->next_due_date,
                'payment_mode' => $invoice->payment_mode,
                'reminder_mode' => $invoice->reminder_mode,
                'scheduled_payment_at' => $invoice->scheduled_payment_at,
                'description' => $invoice->description,
                'creator_msisdn' => $invoice->creator_msisdn,
                'issuer_msisdn' => $invoice->issuer_msisdn,
                'payer_msisdn' => $invoice->payer_msisdn,
            ];

            return collect($fields)
                ->map(function ($value, $key): array {
                    return [
                        'key' => ['value' => $key],
                        'value' => [
                            'value' => $this->invoiceArgumentValue($value),
                        ],
                    ];
                })
                ->values()
                ->all();
        }

        private function billOperationFailure(string $resultKey, string $reason)
        {
            return response()->json([
                'arguments' => [
                    ['key' => ['value' => $resultKey], 'value' => ['value' => 'FAILED']],
                    ['key' => ['value' => 'failure_reason'], 'value' => ['value' => $reason]],
                ],
            ], 200);
        }

        private function billResponse(CustomerBill $bill, string $viewer, string $result = 'SUCCESS', string $resultKey = 'bill_result')
        {
            return response()->json([
                'arguments' => array_merge(
                    [['key' => ['value' => $resultKey], 'value' => ['value' => $result]]],
                    $this->billArguments($bill)
                ),
            ], 200);
        }

        private function billArguments(CustomerBill $bill): array
        {
            $fields = [
                'bill_id' => $bill->id,
                'owner_msisdn' => $bill->owner_msisdn,
                'biller_name' => $bill->biller_name,
                'bill_category' => $bill->bill_category,
                'account_reference' => $bill->account_reference,
                'amount' => $bill->amount,
                'currency' => $bill->currency,
                'due_date' => $bill->due_date,
                'next_due_date' => $bill->next_due_date,
                'recurrence_frequency' => $bill->recurrence_frequency,
                'recurrence_interval' => $bill->recurrence_interval,
                'payment_mode' => $bill->payment_mode,
                'reminder_mode' => $bill->reminder_mode,
                'scheduled_payment_at' => $bill->scheduled_payment_at,
                'momo_provider' => $bill->momo_provider,
                'status' => $bill->status,
                'is_active' => $bill->is_active,
                'notes' => $bill->notes,
            ];

            return collect($fields)->map(function ($value, $key): array {
                if ($value instanceof CarbonInterface) $value = $value->toIso8601String();
                if (is_bool($value)) $value = $value ? 'true' : 'false';
                return [
                    'key' => ['value' => $key],
                    'value' => ['value' => $value === null ? null : (string) $value],
                ];
            })->values()->all();
        }


        private function invoiceListResponse($invoices, string $viewer)
        {
            $argumentsList = $invoices
                ->map(function (CustomerInvoice $invoice) use ($viewer): array {
                    return [
                        'arguments' => $this->invoiceArguments($invoice, $viewer),
                    ];
                })
                ->values()
                ->all();

            return response()->json([
                'argumentsList' => $argumentsList,
            ], 200);
        }

       public function createCustomerInvoiceViaApp(Request $request)
        {
            $viewer = null;
            $idempotencyKey = null;
            $successResponse = null;

            try {
                $arguments = $request->arguments ?? [];

                $viewer = $this->invoiceViewerMsisdn($request);

                $idempotencyKey = trim((string) (
                    $this->getArgumentValue($arguments, 'idempotency_key') ?: ''
                ));

                if ($idempotencyKey === '') {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'idempotency_key is required.'
                    );
                }

                if (!preg_match('/^[A-Za-z0-9:_-]{8,120}$/', $idempotencyKey)) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'Invalid idempotency_key format.'
                    );
                }

                $customer = Customer::where('msisdn', $viewer)->first();

                if (!$customer) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'Customer account was not found for this MSISDN.'
                    );
                }

                $requestedDirection = strtoupper((string) (
                    $this->getArgumentValue($arguments, 'invoice_direction') ?: ''
                ));

                if (!in_array($requestedDirection, ['PAYABLE', 'RECEIVABLE'], true)) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'invoice_direction must be PAYABLE or RECEIVABLE.'
                    );
                }

                $counterpartyName = trim((string) (
                    $this->getArgumentValue($arguments, 'counterparty_name') ?: ''
                ));

                if ($counterpartyName === '') {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'Counterparty name is required.'
                    );
                }

                $counterpartyMsisdn = Msisdn::normalize(
                    $this->getArgumentValue($arguments, 'counterparty_msisdn')
                );

                if ($counterpartyMsisdn === $viewer) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'The invoice counterparty must be different from the account holder.'
                    );
                }

                $amountRaw = $this->getArgumentValue($arguments, 'amount');
                $amount = (float) $amountRaw;

                if (!is_numeric($amountRaw) || $amount <= 0) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'Invoice amount must be greater than zero.'
                    );
                }

                $dueDateRaw = $this->getArgumentValue($arguments, 'due_date');

                if ($dueDateRaw === null || trim((string) $dueDateRaw) === '') {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'due_date is required.'
                    );
                }

                $dueDate = Carbon::parse($dueDateRaw)->utc();

                if (!$dueDate->isFuture()) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'The invoice due date must be in the future.'
                    );
                }

                $frequency = (string) (
                    $this->getArgumentValue($arguments, 'recurrence_frequency') ?: 'oneOff'
                );

                if (!in_array($frequency, ['oneOff', 'weekly', 'monthly', 'quarterly', 'yearly'], true)) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'Invalid recurrence frequency.'
                    );
                }

                $intervalRaw = $this->getArgumentValue($arguments, 'recurrence_interval');
                $interval = max(1, (int) ($intervalRaw ?: 1));

                $requestedPaymentMode = strtoupper((string) (
                    $this->getArgumentValue($arguments, 'payment_mode') ?: 'PROMPT'
                ));

                if (!in_array($requestedPaymentMode, ['PROMPT', 'AUTOMATIC'], true)) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'payment_mode must be PROMPT or AUTOMATIC.'
                    );
                }

                $reminderMode = (string) (
                    $this->getArgumentValue($arguments, 'reminder_mode') ?: 'beforeAndOnDueDate'
                );

                $scheduledPaymentRaw = $this->getArgumentValue(
                    $arguments,
                    'scheduled_payment_at'
                );

                $scheduledPaymentAt = null;

                if ($scheduledPaymentRaw !== null && trim((string) $scheduledPaymentRaw) !== '') {
                    $scheduledPaymentAt = Carbon::parse($scheduledPaymentRaw)->utc();

                    if (!$scheduledPaymentAt->isFuture()) {
                        return $this->invoiceOperationFailure(
                            'invoice_result',
                            'The scheduled payment or follow-up date must be in the future.'
                        );
                    }
                }

                $description = trim((string) (
                    $this->getArgumentValue($arguments, 'description') ?: ''
                ));

                // The app user is always the creator. The direction only determines
                // which stored party is the issuer and which is the payer.
                if ($requestedDirection === 'RECEIVABLE') {
                    $creatorMsisdn = $viewer;
                    $issuerMsisdn = $viewer;
                    $payerMsisdn = $counterpartyMsisdn;
                    $paymentMode = 'PROMPT';
                    $status = 'SENT';
                } else {
                    $creatorMsisdn = $viewer;
                    $issuerMsisdn = $counterpartyMsisdn;
                    $payerMsisdn = $viewer;
                    $paymentMode = $requestedPaymentMode;
                    $status = 'RECEIVED';
                }

                $counterpartyCustomer = Customer::where(
                    'msisdn',
                    $counterpartyMsisdn
                )->first();

                $issuerCustomerId = $requestedDirection === 'PAYABLE'
                    ? $counterpartyCustomer?->id
                    : $customer->id;

                $payerCustomerId = $requestedDirection === 'RECEIVABLE'
                    ? $counterpartyCustomer?->id
                    : $customer->id;

                $successResponse = function (CustomerInvoice $invoice) use ($viewer) {
                    return response()->json([
                        'arguments' => array_merge(
                            [
                                [
                                    'key' => ['value' => 'invoice_result'],
                                    'value' => ['value' => 'SUCCESS'],
                                ],
                            ],
                            $this->invoiceArguments($invoice, $viewer)
                        ),
                    ], 200);
                };

                // If this is a retry, return the original invoice instead of creating
                // another one. The payload comparison prevents reuse of one key for a
                // different invoice.
                $existing = CustomerInvoice::query()
                    ->where('creator_msisdn', $viewer)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    $existingCounterpartyMsisdn = $requestedDirection === 'PAYABLE'
                        ? $existing->issuer_msisdn
                        : $existing->payer_msisdn;

                    $sameRequest =
                        $existingCounterpartyMsisdn === $counterpartyMsisdn
                        && number_format((float) $existing->amount, 2, '.', '')
                            === number_format($amount, 2, '.', '')
                        && optional($existing->due_date)->utc()->format('Y-m-d H:i:s')
                            === $dueDate->format('Y-m-d H:i:s')
                        && $existing->recurrence_frequency === $frequency
                        && (int) $existing->recurrence_interval === $interval
                        && $existing->payment_mode === $paymentMode
                        && $existing->reminder_mode === $reminderMode
                        && optional($existing->scheduled_payment_at)->utc()->format('Y-m-d H:i:s')
                            === optional($scheduledPaymentAt)->format('Y-m-d H:i:s')
                        && (string) ($existing->description ?? '') === $description;

                    if (!$sameRequest) {
                        return $this->invoiceOperationFailure(
                            'invoice_result',
                            'This idempotency_key has already been used for different invoice data.'
                        );
                    }

                    Log::info('createCustomerInvoiceViaApp - Idempotent retry', [
                        'invoice_id' => $existing->id,
                        'idempotency_key' => $idempotencyKey,
                        'viewer_msisdn' => $viewer,
                    ]);

                    return $successResponse($existing->fresh());
                }

                $invoice = DB::transaction(function () use (
                    $customer,
                    $issuerCustomerId,
                    $payerCustomerId,
                    $creatorMsisdn,
                    $issuerMsisdn,
                    $payerMsisdn,
                    $counterpartyName,
                    $amount,
                    $dueDate,
                    $frequency,
                    $interval,
                    $paymentMode,
                    $reminderMode,
                    $scheduledPaymentAt,
                    $status,
                    $description,
                    $viewer,
                    $idempotencyKey
                ): CustomerInvoice {
                    // A simultaneous retry may have inserted the record after the
                    // pre-transaction lookup. Check again while inside the transaction.
                    $existingInsideTransaction = CustomerInvoice::query()
                        ->where('creator_msisdn', $viewer)
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($existingInsideTransaction) {
                        return $existingInsideTransaction->fresh();
                    }

                  $invoice = app(CustomerBillingService::class)->createInvoice([
                        'creator_customer_id' => $customer->id,
                        'creator_msisdn' => $creatorMsisdn,
                        'issuer_customer_id' => $issuerCustomerId,
                        'issuer_msisdn' => $issuerMsisdn,
                        'payer_customer_id' => $payerCustomerId,
                        'payer_msisdn' => $payerMsisdn,
                        'counterparty_name' => $counterpartyName,
                        'amount' => $amount,
                        'amount_paid' => 0,
                        'currency' => 'XAF',
                        'issued_at' => now()->utc(),
                        'due_date' => $dueDate,
                        'recurrence_frequency' => $frequency,
                        'recurrence_interval' => $interval,
                        'next_due_date' => $frequency === 'oneOff' ? null : $dueDate,
                        'payment_mode' => $paymentMode,
                        'reminder_mode' => $reminderMode,
                        'scheduled_payment_at' => $scheduledPaymentAt,
                        'timezone' => $this->getArgumentValue($arguments, 'timezone') ?: 'Africa/Brazzaville',
                        'status' => $status,
                        'description' => $description,
                        'idempotency_key' => $idempotencyKey,
                    ]);

                    // A schedule is created only for the authenticated payer. A
                    // receivable invoice must never create a debit schedule for the
                    // other person. AUTOMATIC one-off invoices also need a schedule.
                    $needsPaymentSchedule =
                        $payerMsisdn === $creatorMsisdn
                        && (
                            $frequency !== 'oneOff'
                            || $scheduledPaymentAt !== null
                            || $paymentMode === 'AUTOMATIC'
                        );

                    if ($needsPaymentSchedule) {
                        CustomerPaymentSchedule::create([
                            'customer_id' => $customer->id,
                            'owner_msisdn' => $payerMsisdn,
                            'bill_id' => null,
                            'invoice_id' => $invoice->id,
                            'schedule_type' => 'INVOICE',
                            'payment_mode' => $paymentMode,
                            'reminder_mode' => $reminderMode,
                            'scheduled_for' => $scheduledPaymentAt,
                            'next_run_at' => $scheduledPaymentAt ?: $dueDate,
                            'timezone' => 'Africa/Brazzaville',
                            'status' => 'ACTIVE',
                            'max_attempts' => 3,
                        ]);
                    }

                    return $invoice->fresh();
                });

                Log::info('createCustomerInvoiceViaApp - Invoice created', [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'viewer_msisdn' => $viewer,
                    'direction' => $invoice->directionFor($viewer),
                    'idempotency_key' => $idempotencyKey,
                ]);

                return $successResponse($invoice);
            } catch (\InvalidArgumentException $exception) {
                return $this->invoiceOperationFailure(
                    'invoice_result',
                    $exception->getMessage()
                );
            } catch (\Illuminate\Database\QueryException $exception) {
                // If two identical requests arrive at exactly the same time, the
                // unique index may reject one insert. Return the committed original.
                if ((string) $exception->getCode() === '23000' && $viewer && $idempotencyKey) {
                    $existing = CustomerInvoice::query()
                        ->where('creator_msisdn', $viewer)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing && $successResponse) {
                        return $successResponse($existing->fresh());
                    }
                }

                Log::error('createCustomerInvoiceViaApp database failure', [
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);

                return $this->invoiceOperationFailure(
                    'invoice_result',
                    'Unable to create invoice.'
                );
            } catch (\Throwable $exception) {
                Log::error('createCustomerInvoiceViaApp failed', [
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);

                return $this->invoiceOperationFailure(
                    'invoice_result',
                    'Unable to create invoice at this time.'
                );
            }
        }


        public function listCustomerPayableInvoicesViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);

                $invoices = CustomerInvoice::query()
                    ->payableTo($viewer)
                    ->whereNotIn('status', ['CANCELED', 'CANCELLED'])
                    ->latest('id')
                    ->get();

                return $this->invoiceListResponse($invoices, $viewer);
            } catch (\Throwable $exception) {
                Log::error('listCustomerPayableInvoicesViaApp failed', [
                    'message' => $exception->getMessage(),
                ]);

                return response()->json(['argumentsList' => []], 200);
            }
        }

        public function listCustomerSentInvoicesViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);

                $invoices = CustomerInvoice::query()
                    ->where('creator_msisdn', $viewer)
                    ->where('issuer_msisdn', $viewer)
                    ->whereNotIn('status', ['CANCELED', 'CANCELLED'])
                    ->latest('id')
                    ->get();

                return $this->invoiceListResponse($invoices, $viewer);
            } catch (\Throwable $exception) {
                Log::error('listCustomerSentInvoicesViaApp failed', [
                    'message' => $exception->getMessage(),
                ]);

                return response()->json(['argumentsList' => []], 200);
            }
        }


        public function getCustomerInvoiceByIdViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $invoiceId = $this->invoiceIntegerArgument($request, 'invoice_id');

                if (!$invoiceId) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'invoice_id is required.'
                    );
                }

                $invoice = CustomerInvoice::query()
                    ->visibleTo($viewer)
                    ->whereKey($invoiceId)
                    ->first();

                if (!$invoice) {
                    return $this->invoiceOperationFailure(
                        'invoice_result',
                        'Invoice not found or not authorized.'
                    );
                }

                return response()->json([
                    'arguments' => $this->invoiceArguments($invoice, $viewer),
                ], 200);
            } catch (\Throwable $exception) {
                Log::error('getCustomerInvoiceByIdViaApp failed', [
                    'message' => $exception->getMessage(),
                ]);

                return $this->invoiceOperationFailure(
                    'invoice_result',
                    'Unable to retrieve invoice.'
                );
            }
        }

        public function listCustomerPaymentAttemptsViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $invoiceId = $this->invoiceIntegerArgument($request, 'invoice_id');

                if (!$invoiceId) {
                    return response()->json(['argumentsList' => []], 200);
                }

                $invoice = CustomerInvoice::query()
                    ->visibleTo($viewer)
                    ->whereKey($invoiceId)
                    ->first();

                if (!$invoice) {
                    return response()->json(['argumentsList' => []], 200);
                }

                $attempts = CustomerPaymentAttempt::query()
                    ->where('invoice_id', $invoice->id)
                    ->latest('id')
                    ->get();

                $argumentsList = $attempts->map(function (CustomerPaymentAttempt $attempt): array {
                    return [
                        'arguments' => [
                            ['key' => ['value' => 'payment_attempt_id'], 'value' => ['value' => (string) $attempt->id]],
                            ['key' => ['value' => 'attempt_reference'], 'value' => ['value' => (string) $attempt->attempt_reference]],
                            ['key' => ['value' => 'amount'], 'value' => ['value' => (string) $attempt->amount]],
                            ['key' => ['value' => 'status'], 'value' => ['value' => (string) $attempt->status]],
                            ['key' => ['value' => 'momo_provider'], 'value' => ['value' => $attempt->momo_provider]],
                            ['key' => ['value' => 'failure_reason'], 'value' => ['value' => $attempt->failure_reason]],
                            ['key' => ['value' => 'requested_at'], 'value' => ['value' => optional($attempt->requested_at)->toIso8601String()]],
                            ['key' => ['value' => 'completed_at'], 'value' => ['value' => optional($attempt->completed_at)->toIso8601String()]],
                        ],
                    ];
                })->values()->all();

                return response()->json(['argumentsList' => $argumentsList], 200);
            } catch (\Throwable $exception) {
                Log::error('listCustomerPaymentAttemptsViaApp failed', [
                    'message' => $exception->getMessage(),
                ]);

                return response()->json(['argumentsList' => []], 200);
            }
        }

       public function configureCustomerInvoicePaymentViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $invoiceId = $this->invoiceIntegerArgument($request, 'invoice_id');

                if (!$invoiceId) {
                    return $this->invoiceOperationFailure(
                        'invoice_payment_result',
                        'invoice_id is required.'
                    );
                }

                $invoice = CustomerInvoice::query()
                    ->visibleTo($viewer)
                    ->whereKey($invoiceId)
                    ->first();

                if (!$invoice) {
                    return $this->invoiceOperationFailure(
                        'invoice_payment_result',
                        'Invoice not found or not authorized.'
                    );
                }

                if (!$invoice->isPayableBy($viewer)) {
                    return $this->invoiceOperationFailure(
                        'invoice_payment_result',
                        'Only the payer can configure payment for this invoice.'
                    );
                }

                $service = app(CustomerBillingService::class);
                $updated = $service->configureInvoicePayment(
                    invoice: $invoice,
                    data: [
                        'payment_mode' => $this->getArgumentValue($request->arguments ?? [], 'payment_mode') ?: 'PROMPT',
                        'reminder_mode' => $this->getArgumentValue($request->arguments ?? [], 'reminder_mode') ?: 'beforeAndOnDueDate',
                        'scheduled_payment_at' => $this->getArgumentValue($request->arguments ?? [], 'scheduled_payment_at'),
                        'timezone' => $this->getArgumentValue($request->arguments ?? [], 'timezone') ?: 'Africa/Brazzaville',
                    ],
                    payerMsisdn: $viewer,
                );

                $scheduledAt = $updated->scheduled_payment_at ?: $updated->due_date;

                CustomerPaymentSchedule::updateOrCreate(
                    [
                        'invoice_id' => $updated->id,
                    ],
                    [
                        'customer_id' => $updated->payer_customer_id,
                        'owner_msisdn' => $viewer,
                        'schedule_type' => 'INVOICE',
                        'payment_mode' => $updated->payment_mode,
                        'reminder_mode' => $updated->reminder_mode,
                        'scheduled_for' => $updated->scheduled_payment_at,
                        'next_run_at' => $scheduledAt,
                        'timezone' => $updated->timezone ?: 'Africa/Brazzaville',
                        'status' => 'ACTIVE',
                        'max_attempts' => 3,
                    ]
                );

                return response()->json([
                    'arguments' => array_merge(
                        [
                            [
                                'key' => ['value' => 'invoice_payment_result'],
                                'value' => ['value' => 'SUCCESS'],
                            ],
                        ],
                        $this->invoiceArguments($updated, $viewer)
                    ),
                ], 200);
            } catch (\Throwable $exception) {
                Log::error('configureCustomerInvoicePaymentViaApp failed', [
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);

                return $this->invoiceOperationFailure(
                    'invoice_payment_result',
                    'Unable to save invoice payment settings.'
                );
            }
        }

       public function payCustomerInvoiceViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $invoiceId = $this->invoiceIntegerArgument($request, 'invoice_id');

                if (!$invoiceId) {
                    return $this->invoiceOperationFailure(
                        'invoice_payment_result',
                        'invoice_id is required.'
                    );
                }

                $invoice = CustomerInvoice::query()
                    ->visibleTo($viewer)
                    ->whereKey($invoiceId)
                    ->first();

                if (!$invoice) {
                    return $this->invoiceOperationFailure(
                        'invoice_payment_result',
                        'Invoice not found or not authorized.'
                    );
                }

                if (!$invoice->isPayableBy($viewer)) {
                    return $this->invoiceOperationFailure(
                        'invoice_payment_result',
                        'Only the payer can settle this invoice.'
                    );
                }

                $provider = strtoupper((string) (
                    $this->getArgumentValue($request->arguments ?? [], 'momo_provider') ?: 'MTN'
                ));

                if (!in_array($provider, ['MTN', 'AIRTEL'], true)) {
                    return $this->invoiceOperationFailure(
                        'invoice_payment_result',
                        'Unsupported Mobile Money provider.'
                    );
                }

                $idempotencyKey = trim((string) (
                    $this->getArgumentValue($request->arguments ?? [], 'idempotency_key') ?: ''
                ));

                if ($idempotencyKey === '' || !preg_match('/^[A-Za-z0-9:_-]{8,120}$/', $idempotencyKey)) {
                    return $this->invoiceOperationFailure(
                        'invoice_payment_result',
                        'A valid idempotency_key is required.'
                    );
                }

                $attempt = app(CustomerBillingService::class)->createPaymentAttempt(
                    source: $invoice,
                    schedule: null,
                    idempotencyKey: $idempotencyKey,
                    provider: $provider,
                );

                if ($attempt->momo_provider === 'AIRTEL' && $attempt->status === 'CREATED') {
                    InitiateAirtelCollection::dispatch($attempt->id)
                        ->onQueue('payments');
                }


                // This creates the local attempt only. Do not mark it successful here.
                // Airtel/MTN initiation and status polling belong in the provider service/job.
                return response()->json([
                    'arguments' => [
                        [
                            'key' => ['value' => 'invoice_payment_result'],
                            'value' => ['value' => 'SUCCESS'],
                        ],
                        [
                            'key' => ['value' => 'payment_attempt_id'],
                            'value' => ['value' => (string) $attempt->id],
                        ],
                        [
                            'key' => ['value' => 'attempt_reference'],
                            'value' => ['value' => (string) $attempt->attempt_reference],
                        ],
                        [
                            'key' => ['value' => 'status'],
                            'value' => ['value' => (string) $attempt->status],
                        ],
                        [
                            'key' => ['value' => 'momo_provider'],
                            'value' => ['value' => (string) $attempt->momo_provider],
                        ],
                        [
                            'key' => ['value' => 'amount'],
                            'value' => ['value' => (string) $attempt->amount],
                        ],
                    ],
                ], 200);
            } catch (\Throwable $exception) {
                Log::error('payCustomerInvoiceViaApp failed', [
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);

                return $this->invoiceOperationFailure(
                    'invoice_payment_result',
                    'Unable to initiate invoice payment.'
                );
            }
        }

        public function sendCustomerInvoiceReminderViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $invoiceId = $this->invoiceIntegerArgument($request, 'invoice_id');

                if (!$invoiceId) {
                    return $this->invoiceOperationFailure(
                        'reminder_result',
                        'invoice_id is required.'
                    );
                }

                $invoice = CustomerInvoice::query()
                    ->whereKey($invoiceId)
                    ->visibleTo($viewer)
                    ->first();

                if (!$invoice) {
                    return $this->invoiceOperationFailure(
                        'reminder_result',
                        'Invoice not found or not authorized.'
                    );
                }

                if ($invoice->directionFor($viewer) !== 'RECEIVABLE') {
                    return $this->invoiceOperationFailure(
                        'reminder_result',
                        'Only the invoice issuer can send this reminder.'
                    );
                }

                $payerMsisdn = $invoice->payer_msisdn;
                $dueAt = $invoice->due_date;

                $reminder = CustomerPaymentReminder::firstOrCreate(
                    [
                        'invoice_id' => $invoice->id,
                        'bill_id' => null,
                        'channel' => 'IN_APP',
                        'due_at' => $dueAt,
                    ],
                    [
                        'customer_id' => $invoice->payer_customer_id,
                        'recipient_msisdn' => $payerMsisdn,
                        'status' => 'PENDING',
                    ]
                );

                // Connect this to your existing SMS/in-app notification service.
                // Do not create a second reminder row for the same invoice, channel,
                // and due time.
                if ($reminder->status !== 'SENT') {
                    $reminder->update([
                        'status' => 'SENT',
                        'sent_at' => now()->utc(),
                    ]);
                }

                return response()->json([
                    'arguments' => [
                        ['key' => ['value' => 'reminder_result'], 'value' => ['value' => 'SUCCESS']],
                        ['key' => ['value' => 'invoice_id'], 'value' => ['value' => (string) $invoice->id]],
                        ['key' => ['value' => 'status'], 'value' => ['value' => $reminder->status]],
                    ],
                ], 200);
            } catch (\Throwable $exception) {
                Log::error('sendCustomerInvoiceReminderViaApp failed', [
                    'message' => $exception->getMessage(),
                ]);

                return $this->invoiceOperationFailure(
                    'reminder_result',
                    'Unable to send invoice reminder.'
                );
            }
        }


        public function createCustomerBillViaApp(Request $request)
        {
            try {
                $ownerMsisdn = $this->invoiceViewerMsisdn($request);
                $argument = fn (string $key) => $this->getArgumentValue($request->arguments ?? [], $key);

                $bill = app(CustomerBillingService::class)->createBill([
                    'customer_id' => Customer::where('msisdn', $ownerMsisdn)->value('id'),
                    'owner_msisdn' => $ownerMsisdn,
                    'biller_name' => $argument('biller_name'),
                    'bill_category' => $argument('bill_category') ?: 'other',
                    'account_reference' => $argument('account_reference'),
                    'amount' => $argument('amount'),
                    'currency' => $argument('currency') ?: 'XAF',
                    'due_date' => $argument('due_date'),
                    'recurrence_frequency' => $argument('recurrence_frequency') ?: 'oneOff',
                    'recurrence_interval' => $argument('recurrence_interval') ?: 1,
                    'payment_mode' => $argument('payment_mode') ?: 'PROMPT',
                    'reminder_mode' => $argument('reminder_mode') ?: 'beforeAndOnDueDate',
                    'scheduled_payment_at' => $argument('scheduled_payment_at'),
                    'timezone' => $argument('timezone') ?: 'Africa/Brazzaville',
                    'momo_provider' => $argument('momo_provider'),
                    'notes' => $argument('notes'),
                ]);

                return $this->billResponse($bill, $ownerMsisdn, 'SUCCESS');
            } catch (\Throwable $exception) {
                Log::error('createCustomerBillViaApp failed', [
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);
                return $this->billOperationFailure('bill_result', 'Unable to create bill.');
            }
        }

        public function listCustomerBillsViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $bills = CustomerBill::query()
                    ->where('owner_msisdn', $viewer)
                    ->where('is_active', true)
                    ->latest('id')
                    ->get();

                return response()->json([
                    'argumentsList' => $bills->map(fn (CustomerBill $bill) => [
                        'arguments' => $this->billArguments($bill),
                    ])->values()->all(),
                ], 200);
            } catch (\Throwable $exception) {
                Log::error('listCustomerBillsViaApp failed', ['message' => $exception->getMessage()]);
                return response()->json(['argumentsList' => []], 200);
            }
        }

        public function getCustomerBillByIdViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $billId = $this->invoiceIntegerArgument($request, 'bill_id');
                $bill = CustomerBill::query()
                    ->where('owner_msisdn', $viewer)
                    ->whereKey($billId)
                    ->first();

                if (!$bill) {
                    return $this->billOperationFailure('bill_result', 'Bill not found or not authorized.');
                }

                return $this->billResponse($bill, $viewer, 'SUCCESS');
            } catch (\Throwable $exception) {
                Log::error('getCustomerBillByIdViaApp failed', ['message' => $exception->getMessage()]);
                return $this->billOperationFailure('bill_result', 'Unable to retrieve bill.');
            }
        }

        public function configureCustomerBillPaymentViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $billId = $this->invoiceIntegerArgument($request, 'bill_id');
                $bill = CustomerBill::where('owner_msisdn', $viewer)->whereKey($billId)->first();

                if (!$bill) {
                    return $this->billOperationFailure('bill_payment_result', 'Bill not found or not authorized.');
                }

                $argument = fn (string $key) => $this->getArgumentValue($request->arguments ?? [], $key);
                $updated = app(CustomerBillingService::class)->configureBillPayment(
                    bill: $bill,
                    data: [
                        'payment_mode' => $argument('payment_mode') ?: 'PROMPT',
                        'reminder_mode' => $argument('reminder_mode') ?: 'beforeAndOnDueDate',
                        'scheduled_payment_at' => $argument('scheduled_payment_at'),
                        'timezone' => $argument('timezone') ?: 'Africa/Brazzaville',
                        'momo_provider' => $argument('momo_provider'),
                    ],
                    ownerMsisdn: $viewer,
                );

                $nextRunAt = $updated->scheduled_payment_at ?: $updated->next_due_date ?: $updated->due_date;
                CustomerPaymentSchedule::updateOrCreate(
                    ['bill_id' => $updated->id],
                    [
                        'customer_id' => $updated->customer_id,
                        'owner_msisdn' => $viewer,
                        'schedule_type' => 'BILL',
                        'payment_mode' => $updated->payment_mode,
                        'reminder_mode' => $updated->reminder_mode,
                        'scheduled_for' => $updated->scheduled_payment_at,
                        'next_run_at' => $nextRunAt,
                        'timezone' => $updated->timezone ?: 'Africa/Brazzaville',
                        'status' => 'ACTIVE',
                        'max_attempts' => 3,
                    ]
                );

                return $this->billResponse($updated, $viewer, 'SUCCESS', 'bill_payment_result');
            } catch (\Throwable $exception) {
                Log::error('configureCustomerBillPaymentViaApp failed', ['message' => $exception->getMessage()]);
                return $this->billOperationFailure('bill_payment_result', 'Unable to save bill payment settings.');
            }
        }

        public function payCustomerBillViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $billId = $this->invoiceIntegerArgument($request, 'bill_id');
                $bill = CustomerBill::where('owner_msisdn', $viewer)->whereKey($billId)->first();
                $provider = strtoupper((string) ($this->getArgumentValue($request->arguments ?? [], 'momo_provider') ?: 'MTN'));
                $idempotencyKey = trim((string) ($this->getArgumentValue($request->arguments ?? [], 'idempotency_key') ?: ''));

                if (!$bill || $idempotencyKey === '' || !preg_match('/^[A-Za-z0-9:_-]{8,120}$/', $idempotencyKey)) {
                    return $this->billOperationFailure('bill_payment_result', 'Bill, provider, or idempotency_key is invalid.');
                }

                $attempt = app(CustomerBillingService::class)->createPaymentAttempt(
                    source: $bill,
                    schedule: null,
                    idempotencyKey: $idempotencyKey,
                    provider: $provider,
                );

                if ($attempt->momo_provider === 'AIRTEL' && $attempt->status === 'CREATED') {
                    InitiateAirtelCollection::dispatch($attempt->id)
                        ->onQueue('payments');
                }


                return response()->json([
                    'arguments' => [
                        ['key' => ['value' => 'bill_payment_result'], 'value' => ['value' => 'SUCCESS']],
                        ['key' => ['value' => 'payment_attempt_id'], 'value' => ['value' => (string) $attempt->id]],
                        ['key' => ['value' => 'attempt_reference'], 'value' => ['value' => (string) $attempt->attempt_reference]],
                        ['key' => ['value' => 'status'], 'value' => ['value' => (string) $attempt->status]],
                        ['key' => ['value' => 'momo_provider'], 'value' => ['value' => (string) $attempt->momo_provider]],
                    ],
                ], 200);
            } catch (\Throwable $exception) {
                Log::error('payCustomerBillViaApp failed', ['message' => $exception->getMessage()]);
                return $this->billOperationFailure('bill_payment_result', 'Unable to initiate bill payment.');
            }
        }

        public function cancelCustomerBillViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $billId = $this->invoiceIntegerArgument($request, 'bill_id');
                $bill = CustomerBill::where('owner_msisdn', $viewer)->whereKey($billId)->first();
                if (!$bill) return $this->billOperationFailure('bill_result', 'Bill not found or not authorized.');
                $bill->update(['is_active' => false, 'status' => 'CANCELED']);
                return $this->billResponse($bill->fresh(), $viewer, 'SUCCESS');
            } catch (\Throwable $exception) {
                Log::error('cancelCustomerBillViaApp failed', ['message' => $exception->getMessage()]);
                return $this->billOperationFailure('bill_result', 'Unable to cancel bill.');
            }
        }

        public function cancelCustomerInvoiceViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);
                $invoiceId = $this->invoiceIntegerArgument($request, 'invoice_id');
                $invoice = CustomerInvoice::query()->visibleTo($viewer)->whereKey($invoiceId)->first();
                if (!$invoice || !$invoice->isReceivableBy($viewer)) {
                    return $this->invoiceOperationFailure('invoice_result', 'Invoice not found or not authorized.');
                }
                $invoice->update(['status' => 'CANCELED', 'canceled_at' => now()]);
                return response()->json([
                    'arguments' => array_merge(
                        [['key' => ['value' => 'invoice_result'], 'value' => ['value' => 'SUCCESS']]],
                        $this->invoiceArguments($invoice->fresh(), $viewer)
                    ),
                ], 200);
            } catch (\Throwable $exception) {
                Log::error('cancelCustomerInvoiceViaApp failed', ['message' => $exception->getMessage()]);
                return $this->invoiceOperationFailure('invoice_result', 'Unable to cancel invoice.');
            }
        }


        public function listCustomerReceivableInvoicesViaApp(Request $request)
        {
            try {
                $viewer = $this->invoiceViewerMsisdn($request);

                $invoices = CustomerInvoice::query()
                    ->receivableBy($viewer)
                    ->whereNotIn('status', ['CANCELED', 'CANCELLED'])
                    ->latest('id')
                    ->get();

                return $this->invoiceListResponse($invoices, $viewer);
            } catch (\Throwable $exception) {
                Log::error('listCustomerReceivableInvoicesViaApp failed', [
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);

                return response()->json([
                    'argumentsList' => [],
                ], 200);
            }
        }

    
}
