<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use App\Mail\CustomerRegistrationMail;

// Encrypted because the payload carries a plain one-time PIN while it waits in the queue.
class RegistrationJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private $user;
    private $pin;
    /**
     * Create a new job instance.
     */
    public function __construct($user, string $pin)
    {
        $this->user = $user;
        $this->pin = $pin;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Mail::to($this->user->email)->send(new CustomerRegistrationMail($this->user, $this->pin));
    }
}
