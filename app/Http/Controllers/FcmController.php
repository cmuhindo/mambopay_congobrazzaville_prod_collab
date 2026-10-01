<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Agent;
use Illuminate\Support\Facades\Log;

class FcmController extends Controller
{

    /**
     * Protected helper: Send FCM push to agent device
     *
     * @param Agent $agent
     * @param array $pushData
     * @param string|null $title
     * @param string|null $body
     * @return bool
     */
    protected function send_fcm_request(Agent $agent, array $pushData, ?string $title = null, ?string $body = null): bool
    {
        if (!$agent->fcm_token) {
            Log::info("No FCM token for agent: {$agent->agent_code}");
            return false;
        }

        $fcm = app(\App\Services\FcmService::class);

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

    /**
     * Test function – calls the protected helper with sample data
     */

    /*
    
    public function fcm_push_test($agentCode)
    {
        $agent = Agent::where('agent_code', $agentCode)
            ->where('status', 'active')
            ->first();

        if (!$agent) {
            return response()->json(['error' => 'Agent not found or inactive'], 404);
        }

        // Sample test data
        $pushData = [
            'type'          => 'redemption',
            'agent_code'    => $agent->agent_code,
            'voucher_code'  => '1234567',
            'redeem_amount' => '10',
            'new_code'      => '765243',
            'new_amount'    => '50',
            'message'       => 'Redeemed successfully',
            'timestamp'     => now()->toIso8601String(),
        ];

        $success = $this->send_fcm_request(
            $agent,
            $pushData,
            'Test FCM Push',
            $pushData['message']
        );

        
        return response()->json([
            'message' => $success ? 'Test FCM push sent successfully' : 'Failed to send test push',
            'agent_code' => $agent->agent_code,
        ]);
        

    }
    */

    public function fcm_push_test(Request $request, $agentCode)
    {
        $agent = Agent::where('agent_code', $agentCode)
            ->where('status', 'active')
            ->first();

        if (!$agent) {
            return response()->json(['error' => 'Agent not found or inactive'], 404);
        }

        // Collect push data from query parameters
        $pushData = [
            'type'          => $request->query('type', 'redemption'),
            'agent_code'    => $agent->agent_code,
            'voucher_code'  => $request->query('voucher_code', '1234567'),
            'redeem_amount' => $request->query('redeem_amount', '10'),
            'new_code'      => $request->query('new_code', '765243'),
            'new_amount'    => $request->query('new_amount', '50'),
            'message'       => $request->query('message', 'Redeemed successfully'),
            'timestamp'     => $request->query('timestamp', now()->toIso8601String()),
        ];

        $success = $this->send_fcm_request(
            $agent,
            $pushData,
            'Test FCM Push',
            $pushData['message']
        );

        return response()->json([
            'message'    => $success ? 'Test FCM push sent successfully' : 'Failed to send test push',
            'agent_code' => $agent->agent_code,
            'push_data'  => $pushData, // optional: useful for debugging
        ]);
    }
    
/*
    public function fcm_push_test(Request $request, $agentCode)
    {
        $agent = Agent::where('agent_code', $agentCode)
            ->where('status', 'active')
            ->first();

        if (!$agent) {
            return response()->json(['error' => 'Agent not found or inactive'], 404);
        }

        // Grab all parameters from query
        $pushData = $request->only([
            'type',
            'voucher_code',
            'redeem_amount',
            'new_code',
            'new_amount',
            'message',
            'timestamp',
        ]);

         $success = $this->send_fcm_request(
            $agent,
            $pushData,
            'Test FCM Push',
            $pushData['message']
        );

        
        return response()->json([
            'message' => $success ? 'Test FCM push sent successfully' : 'Failed to send test push',
            'agent_code' => $agent->agent_code,
        ]);
    }
    */


    public function saveFCMToken(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'agent_code' => 'required|string|exists:agents,agent_code',
            'fcm_token'  => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors'  => $validator->errors()
            ], 422);
        }

        $validated = $validator->validated();

        $agent = Agent::where('agent_code', $validated['agent_code'])->first();

        $agent->update([
            'fcm_token' => $validated['fcm_token'],
            'fcm_token_updated_at' => now(),
        ]);

        \Log::info("FCM token saved for agent: {$agent->agent_code}");

        return response()->json(['message' => 'Token saved successfully']);
    }


    /*

        public function fcm_push_test($agentCode)
        {
            $agent = Agent::where('agent_code', $agentCode)
                ->where('status', 'active')
                ->first();

            if (!$agent) {
                return response()->json(['error' => 'Agent not found or inactive'], 404);
            }

            if (!$agent->fcm_token) {
                Log::info("No FCM token for agent: {$agent->agent_code}");
                return response()->json(['message' => 'No FCM token found for this agent'], 200);
            }

            // Prepare test data
            $pushData = [
                'type'          => 'redemption',
                'agent_code'    => $agent->agent_code,
                'voucher_code'  => '1234567',
                'redeem_amount' => '10',
                'new_code'      => '765243',
                'new_amount'    => '50',
                'message'       => 'Redeemed Successfully',
                'timestamp'     => now()->toIso8601String(),
            ];

            // Send push
            $fcm = app(\App\Services\FcmService::class);

            try {
                $fcm->sendToToken(
                    $agent->fcm_token,
                    $pushData,
                    'Test FCM Push',
                    $pushData['message']
                );

                Log::info('Test FCM push sent successfully', [
                    'agent_code' => $agent->agent_code,
                    'token'      => $agent->fcm_token,
                ]);

                return response()->json([
                    'message' => 'Test FCM push sent successfully',
                    'agent_code' => $agent->agent_code,
                ]);
            } catch (\Exception $e) {
                Log::error('Test FCM push failed', [
                    'agent_code' => $agent->agent_code,
                    'error'      => $e->getMessage(),
                ]);

                return response()->json([
                    'error' => 'Failed to send FCM push',
                    'details' => $e->getMessage(),
                ], 500);
            }
        }

        */

}

