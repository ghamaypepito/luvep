<?php

namespace App\Mail;

use App\Models\MessageLog;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Throwable;

class PortalCredentialsMessage extends TemplatedMessage implements ShouldBeEncrypted
{
    public function failed(Throwable $exception): void
    {
        MessageLog::whereKey($this->logId)->where('status', MessageLog::STATUS_QUEUED)->update([
            'status' => MessageLog::STATUS_FAILED,
            'error_message' => 'The credentials email could not be delivered.',
            'failed_at' => now(),
        ]);
    }
}
