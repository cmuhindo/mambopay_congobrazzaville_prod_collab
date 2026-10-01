<?php

namespace App\Services;

use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;
use Illuminate\Support\Facades\Log;

class FcmService
{
    protected $messaging;

    public function __construct()
    {
        $factory = (new Factory)
            ->withServiceAccount(base_path('mambopay-fcm-congobrazaville-firebase-adminsdk-file.json'));

        $this->messaging = $factory->createMessaging();
    }

public function sendToToken(string $token, array $data, ?string $title = null, ?string $body = null)
{
    try {

        $message = CloudMessage::new()
            ->withToken($token)
            ->withData($data);

        if ($title || $body) {
            $message = $message->withNotification(
                Notification::create($title, $body)
            );
        }

        $messageId = $this->messaging->send($message);

        Log::info('FCM push sent successfully', [
            'token' => $token,
            'message_id' => $messageId,
        ]);

        return $messageId;

    } catch (\Exception $e) {

        Log::error('FCM push failed', [
            'error' => $e->getMessage(),
            'token' => $token
        ]);

        return false;
    }
}

}