<?php

namespace App\Jobs;

use App\Mail\OrderReceipt;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Mail;

class SendMail implements ShouldQueue
{
    public function __construct(public int $orderId, public object $followUp) {}

    public function handle(): void
    {
        Mail::to('orders@example.com')->send(new OrderReceipt($this->orderId));
        event($this->followUp);
    }
}
