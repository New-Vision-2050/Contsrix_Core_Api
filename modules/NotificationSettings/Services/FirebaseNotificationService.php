<?php

declare(strict_types=1);

namespace Modules\NotificationSettings\Services;

use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;

class FirebaseNotificationService
{
    public static function send(string $fcmToken, string $title, string $body, array $data = []): bool
    {
        if (!$fcmToken) {
            return false;
        }
            $dir = config('services.firebase.credentials');
            $firebase = (new Factory)
                ->withServiceAccount($dir);
            $messaging = $firebase->createMessaging();

            $payload = [
                'token' => $fcmToken,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'android' => [
                    'priority' => 'high',
                    'notification' => [
                        'channel_id' => 'constrix_push',
                        'sound' => 'default',
                    ],
                ],
                'apns' => [
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                        ],
                    ],
                ],
            ];

            $data = self::stringify($data);
            if ($data !== []) {
                $payload['data'] = $data;
            }

        try {
            $message = CloudMessage::fromArray($payload);
            $messaging->send($message);
            return true;
        } catch (\Throwable $e) {
            \Log::error('FCM Error: ' . $e->getMessage());
            return false;
        }
    }


    public static function sendSilent(string $fcmToken, array $data = []): bool
    {
        if (!$fcmToken) {
            return false;
        }

        $dir = config('services.firebase.credentials');
        $firebase = (new Factory)
            ->withServiceAccount($dir);
        $messaging = $firebase->createMessaging();

        $message = CloudMessage::fromArray([
            'token' => $fcmToken,
            'data' => $data,
            'android' => [
                'priority' => 'high',
            ],
            'apns' => [
                'payload' => [
                    'aps' => [
                        'content-available' => 1,
                        'sound' => '',
                    ],
                ],
            ],
        ]);

        try {
            $messaging->send($message);
            return true;
        } catch (\Throwable $e) {
            \Log::error('FCM Silent Error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * FCM data values must be strings. A null or array makes the whole send fail.
     *
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    private static function stringify(array $data): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $out[(string) $key] = is_scalar($value) ? (string) $value : (string) json_encode($value);
        }

        return $out;
    }
}
