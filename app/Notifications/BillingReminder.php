<?php

namespace App\Notifications;

use App\Billing\BillingReminders;
use App\Models\Business;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** Email to a business owner about its subscription running out (see BillingReminders). */
class BillingReminder extends Notification
{
    public function __construct(
        public Business $business,
        public string $stage,   // BillingReminders::ENDING | LAPSED | FINAL | SUSPENDED
        public string $reason,  // BillingReminders::REASON_*
        public ?Carbon $lapsesAt,
        public ?Carbon $suspendsAt,
    ) {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $name = $this->business->name;
        $what = $this->reason === BillingReminders::REASON_TRIAL ? 'free trial' : 'subscription';
        $lapses = $this->lapsesAt?->toFormattedDateString();
        $suspends = $this->suspendsAt?->toFormattedDateString();
        $mail = (new MailMessage)->greeting('Hello ' . ($notifiable->name ?: ''));

        switch ($this->stage) {
            case BillingReminders::ENDING:
                return $mail->subject("Your $what for $name ends on $lapses")
                    ->line("The $what for $name ends on $lapses.")
                    ->line('Choose a plan to keep your menus, orders and reservations running without interruption.')
                    ->action('Choose a plan', $this->billingUrl());

            case BillingReminders::SUSPENDED:
                return $mail->subject("$name has been suspended")
                    ->line("$name has been suspended because its $what is not paid.")
                    ->line('Your customers can not see it, and your team can only view its data. Nothing has been deleted.')
                    ->line('Pay for a plan and it comes back right away.')
                    ->action('Pay now', $this->billingUrl());

            default: // LAPSED, FINAL
                $subject = $this->stage === BillingReminders::FINAL
                    ? "Last reminder: $name will be suspended on $suspends"
                    : "Action needed: $name will be suspended on $suspends";
                return $mail->subject($subject)
                    ->line(match ($this->reason) {
                        BillingReminders::REASON_PAYMENT => "The last payment for $name did not go through.",
                        BillingReminders::REASON_TRIAL => "The free trial for $name ended on $lapses.",
                        default => "The subscription for $name ended on $lapses.",
                    })
                    ->line("Everything keeps working until $suspends. After that the business is suspended until it is paid.")
                    ->action($this->reason === BillingReminders::REASON_PAYMENT ? 'Update payment' : 'Choose a plan', $this->billingUrl());
        }
    }

    private function billingUrl(): string
    {
        return (string) config('saas.billing_return_url');
    }
}
