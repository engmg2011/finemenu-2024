<?php

namespace App\Events;

use App\Constants\ConfigurationConstants;
use App\Constants\PermissionsConstants;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Device;
use App\Models\Order;
use App\Models\User;
use App\Notifications\NewOrderNotification;
use App\Notifications\OneSignalNotification;
use App\Repository\Eloquent\OrderRepository;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Notification;
use Ramsey\Collection\Collection;

// Broadcasting by Pusher
class NewOrder implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $order, $branchId;

    /**
     * Create a new event instance.
     */
    public function __construct($orderId)
    {
        $this->order = Order::with(OrderRepository::Relations)->find($orderId);

        $this->branchId = $this->order->orderable_id;
        $this->sendPushNotificationToAdmins();
    }

    public function sendPushNotificationToAdmins()
    {
        // Get all branch managers Ids
        // send to latest device of everyone of them

        $permissionName = PermissionsConstants::Branch . '.' . $this->branchId;
        try {
            // Holders of the whole branch, or of orders.read on it (QR sub-users have explicit permissions)
            $permissionIds = \Spatie\Permission\Models\Permission::whereIn('name', [
                $permissionName, $permissionName . '.orders.read',
            ])->pluck('id');
            $adminIds = User::whereHas('permissions', fn($q) => $q->whereIn('id', $permissionIds))->pluck('id');
            $devices = new Collection(Device::class);
            foreach ($adminIds as $id) {
                $device = Device::whereNotNull('onesignal_token')
                    ->where('user_id', $id)->orderBy('last_active', 'desc')->first();
                if ($device)
                    $devices->add($device);
            }

            $firstItemName = $this->order->orderlines[0]?->data['item']['locales'][0]['name'] ?? "";
            if (count($this->order->orderlines) > 1)
                $firstItemName .= " and more ";
            $branchName = $this->order->orderable->locales[0]->name ?? "";

            // DB & Mail Notifications
            $users = User::whereIn('id', $adminIds)->get();
            $DBNotification = app()->makeWith(NewOrderNotification::class, ['orderId' => $this->order->id]);
            Notification::send($users, $DBNotification);


            //sendOrdersAppOSNotifications

            // Change config
            $business_id = Branch::find($this->branchId)->business_id;
            $business = Business::find($business_id);
            config([
                'onesignal.app_id' => $business->getConfig(ConfigurationConstants::ORDERS_ONESIGNAL_APP_ID),
                'onesignal.rest_api_key' => $business->getConfig(ConfigurationConstants::ORDERS_ONESIGNAL_REST_API_KEY),
                'onesignal.user_auth_key' => $business->getConfig(ConfigurationConstants::ORDERS_ONESIGNAL_USER_AUTH_KEY),
            ]);


            // OneSignal
            if (count($devices)) {
                foreach ($devices as $device) {
                    $device->notify(new OneSignalNotification('BarqSolutions', "Requested $firstItemName from $branchName "));
                }
            }

        } catch (\Exception $exception) {
            \Log::error($exception->getMessage());
        }
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return Channel
     */
    public function broadcastOn(): array
    {
        $businessId = Branch::find($this->branchId)->business_id;
        return [
            new PrivateChannel('business-' . $businessId . '-branch-' . $this->branchId . '-orders'),
        ];
    }

    public function broadcastAs()
    {
        return 'new-order';
    }
}
