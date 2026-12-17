<?php

namespace App\Providers;

use App\Events\NotificationEvent;
use App\Models\Notification;
use App\Models\UserDevice;
use App\Services\FirebaseService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\ApnsConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification as FirebaseNotification;

class NotificationServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        $this->app->singleton('notificationService', function ($app) {
            return new class($app) {
                public function __construct(protected $app)
                {
                }

                public function notifyUsers($users, $title, $message, $tableName = null, $tableId = null, $page = null, $isPopup = false, array $extraData = [], bool $highPriority = false)
                {
                    foreach ($users as $user) {
                        $notification = Notification::create([
                            'user_id' => $user->id,
                            'title' => $title,
                            'message' => $message,
                            'table_name' => $tableName,
                            'table_id' => $tableId,
                            'page' => $page,
                            'is_popup' => $isPopup,
                        ]);

                        try {
                            event(new NotificationEvent($notification));
                        } catch (\Throwable $e) {
                            Log::error('NotificationEvent broadcast failed', ['notification_id' => $notification->id, 'error' => $e->getMessage()]);
                        }

                        // Get FCM token
                        $userDevice = UserDevice::where('user_id', $user->id)->first();
                        if (!$userDevice || !$userDevice->fcm_token) {
                            continue;
                        }

                        // array_filter's default callback treats the string
                        // "0" as falsy, so is_popup (always "0" or "1") must
                        // be added after filtering, not inside it -- otherwise
                        // a false popup flag would be silently dropped.
                        $data = array_filter([
                            'notification_id' => (string) $notification->id,
                            'table_name' => $tableName,
                            'table_id' => $tableId !== null ? (string) $tableId : null,
                            'page' => $page,
                        ]);
                        $data['is_popup'] = $isPopup ? '1' : '0';
                        foreach ($extraData as $key => $value) {
                            if ($value !== null) {
                                $data[(string) $key] = (string) $value;
                            }
                        }

                        try {
                            $cloudMessage = CloudMessage::withTarget('token', $userDevice->fcm_token)
                                ->withNotification(FirebaseNotification::create($title, (string) $message))
                                ->withData($data);

                            if ($highPriority) {
                                $cloudMessage = $cloudMessage
                                    ->withAndroidConfig(AndroidConfig::fromArray(['priority' => 'high']))
                                    ->withApnsConfig(ApnsConfig::fromArray([
                                        'headers' => ['apns-priority' => '10'],
                                    ]));
                            }

                            // Resolve Firebase only when this user has an FCM
                            // token. Staging environments may not have a
                            // Firebase service-account file; that must not
                            // prevent account registration or database
                            // notifications from succeeding.
                            $this->app->make(FirebaseService::class)
                                ->getMessaging()
                                ->send($cloudMessage);
                        } catch (\Throwable $th) {
                            Log::warning("FCM send failed for user {$user->id}: " . $th->getMessage());
                        }
                    }
                }
            };
        });
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }
}
