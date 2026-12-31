<?php

namespace App\Notifications;

use App\Billing\Receipt;
use App\Models\CreditTopup;
use App\Models\Payment;
use Illuminate\Notifications\Messages\MailMessage;

class PaymentReceived extends Message
{
    private array $lines;

    private string $path;

    public function __construct(private string $workspace, Payment|CreditTopup $row)
    {
        $day = fn ($date) => $date->format('j M Y');
        $this->path = Receipt::path($row);
        $this->lines = [
            'We received your payment of '.$row->currency.' '.number_format((float) $row->amount, 2).'. Thank you.',
            $row instanceof CreditTopup ? number_format($row->credits).' extra AI credits were added.' : "Your {$row->plan->name} plan is paid from {$day($row->cycle_start)} to {$day($row->cycle_end)}.",
            'Receipt number: '.Receipt::number($row),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("{$this->workspace}: payment received")->lines($this->lines)->action('Open the receipt', url($this->path));
    }
}
