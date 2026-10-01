<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\CustomerVoucher;
use App\Models\VoucherRefund;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use GuzzleHttp\Client;
use Ramsey\Uuid\Uuid;
use App\Jobs\MakeMobileMoneyRefund;
use App\Jobs\MobileMoneyRefundDepositStatus;

class CheckVoucherExpiry extends Command
{
    protected $signature = 'vouchers:check-expiry';
    protected $description = 'Midnight expiry enforcement with morning reminders';

    public function handle()
    {
        $now = Carbon::now()->setTimezone(config('app.timezone')); // Africa/Brazzaville
        $today = $now->copy()->startOfDay();
        
        // 1. Send reminders between 9:00 AM - 9:15 AM
        if ($now->between($today->copy()->setHour(9)->setMinute(0), $today->copy()->setHour(9)->setMinute(15))) {
            $this->sendDailyReminders($today);
        }

        // 2. Mark vouchers expired at midnight
        $this->markExpiredVouchers($now);

        $this->info('Voucher check completed');        
    }

    private function sendDailyReminders(Carbon $today)
    {
        $vouchers = CustomerVoucher::whereDate('voucher_expiry_date', $today)
            ->where('status', 'active')
            ->whereNull('last_reminder_sent_at')
            ->get();

        foreach ($vouchers as $voucher) {
            $expiryTime = Carbon::parse($voucher->voucher_expiry_date)
                ->endOfDay()
                ->setTimezone(config('app.timezone'));

            $this->sendReminderSMS($voucher, $expiryTime);
            //$voucher->update(['last_reminder_sent_at' => now()]); //already implemented in the SMS reminder function
        }
    }

    private function markExpiredVouchers(Carbon $now)
    {
        $expiredVouchers = CustomerVoucher::whereDate('voucher_expiry_date', '<', $now->toDateString())
            ->where('status', 'active')
            ->where('current_state', 'active')
            ->get(); // Captures vouchers where voucher_expiry_date < today's date without timestamp conversion issues.

        if ($expiredVouchers->isEmpty()) {
            Log::info("No expired vouchers found for {$now->toDateString()}.");
            return;
        }

        $expiredVouchers->each(function ($voucher) {

            Log::info("Voucher {$voucher->id} expired at midnight");

            $recipient = preg_replace('/\D/', '', $voucher->sender_msisdn);
            $voucherAmount = substr($voucher->amount, 0, -3);
            /*
            $message = "Bonjour, votre coupon {$voucher->coupon_name} de {$voucherAmount} FCFA acheté pour le bénéficiaire {$voucher->receiver_msisdn} "
                     . "a expiré à minuit et les fonds ont été reversés sur votre compte mobile money.";
                     */

            $message = "Bonjour ! votre geste d’amour {$voucher->coupon_name} d’un montant de {$voucherAmount} FCFA destiné au {$voucher->receiver_msisdn} a expiré. Les fonds  remboursés sur votre MoMo. MamboPay vous remercie pour votre générosité.";

            $voucher->update([
                'current_state' => 'expired',
                'voucher_expiry_refund_sms' => $message
            ]);
         

            try {
                $client = new Client([
                    'base_uri' => env('SMS_API_URL', 'https://sms.mtncongo.net'),
                    'timeout' => 10,
                    'verify' => false 
                ]);

                $client->post('/api/sms/', [
                    'headers' => [
                        'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                        'Content-Type' => 'application/json',
                    ],
                    'json' => [
                        'msg' => $message,
                        'sender' => 'MamboPay',
                        'receivers' => $recipient
                    ]
                ]);

                Log::info("Sent expiration notification to $recipient");
            } catch (\Exception $e) {
                Log::error("SMS failed for $recipient: {$e->getMessage()}");
            }

            // Generate Unique Transaction ID
            $ext_id_txn_tracker = Uuid::uuid4()->toString();

            // Record the refund transaction
            VoucherRefund::create([
                'voucher_name'   => $voucher->voucher_name,
                'voucher_id'     => $voucher->voucher_id,
                'voucher_code'   => $voucher->voucher_code,
                'amount'         => $voucher->amount,
                'merchant_name'  => $voucher->merchant_name,
                'merchant_id'    => $voucher->merchant_id,
                'sender_msisdn'   => $voucher->sender_msisdn, 
                'txn_id'         => Uuid::uuid4()->toString(),
                'ext_id'         => $ext_id_txn_tracker,
                'status'         => 'completed',
            ]);

            // Log the details before dispatching
            Log::info('Dispatching Mobile Money Refund Job', [
                'sender_msisdn' => $voucher->sender_msisdn,
                'amount' => $voucher->amount,
                'transaction_id' => $ext_id_txn_tracker
            ]);

            Log::info("Preparing to dispatch refund jobs for voucher {$voucher->id}");

            // Dispatch refund job
            MakeMobileMoneyRefund::dispatch($voucher->sender_msisdn, (int) $voucher->amount, $ext_id_txn_tracker);
            Log::info("Refund job dispatched for voucher {$voucher->id} amount {$voucher->amount} and ext_id {$voucher->ext_id_txn_tracker}");

            // Dispatch status monitoring job
            MobileMoneyRefundDepositStatus::dispatch($ext_id_txn_tracker);
            Log::info("Deposit status job dispatched for transaction {$ext_id_txn_tracker}");
        });
    }

        private function sendReminderSMS($voucher, Carbon $expiry){

                // Check if the reminder has already been sent
                if ($voucher->last_reminder_sent_at !== null) {
                    Log::info("Skipping reminder for voucher {$voucher->id}, already sent.");
                    return;
                }

                $recipient = preg_replace('/\D/', '', $voucher->receiver_msisdn);
                /*
                $message = "Bonjour, votre coupon {$voucher->coupon_name} de {$voucher->amount} FCFA "
                         . "expire aujourd'hui à minuit. Code: {$voucher->voucher_code}";
                         */

                /*
                $message = "Bonjour, votre coupon  {$voucher->coupon_name} pour la somme de {$voucher->amount} FCFA expire aujourd'hui à minuit. Code: {$voucher->coupon_code}.  Vous pouvez encore en profiter";
                */
                
                $message = "Bonjour, votre MamboPay {$voucher->coupon_name} (Code: {$voucher->coupon_code}.) pour la somme de {$voucher->amount} FCFA a expiré  hier à minuit.  Mambopay vous remercie  de votre confiance.";

                try {
                    $client = new Client([
                        'base_uri' => env('SMS_API_URL', 'https://sms.mtncongo.net'),
                        'timeout' => 10,
                        'verify' => false 
                    ]);

                    $client->post('/api/sms/', [
                        'headers' => [
                            'Authorization' => 'Token a48cefc8d43d72b78343687829a12a8bf2b3957a',
                            'Content-Type' => 'application/json',
                        ],
                        'json' => [
                            'msg' => $message,
                            'sender' => 'MamboPay',
                            'receivers' => $recipient
                        ]
                    ]);

                    // Update last_reminder_sent_at after sending SMS
                    $voucher->update(['last_reminder_sent_at' => now(),'voucher_expiry_reminder_sms'=>$message]);

                    Log::info("Sent reminder to $recipient and updated last_reminder_sent_at.");

                } catch (\Exception $e) {
                    Log::error("SMS failed for $recipient: {$e->getMessage()}");
                }
            }

}
