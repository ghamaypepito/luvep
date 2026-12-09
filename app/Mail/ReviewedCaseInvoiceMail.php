<?php

namespace App\Mail;

use App\Models\MessageLog;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailables\Attachment;
use Throwable;

class ReviewedCaseInvoiceMail extends TemplatedMessage implements ShouldBeEncrypted
{
    public function attachments(): array
    {
        // The mail worker may run as a different OS user from the web process.
        // Attach the reviewed bytes from the encrypted queue payload.
        return array_map(fn ($file) => Attachment::fromData(
            fn () => base64_decode($file['pdf_bytes'], true),
            $file['name']
        )->withMime('application/pdf'), $this->attachmentFiles);
    }

    public function failed(Throwable $exception): void
    {
        MessageLog::whereKey($this->logId)->where('status', MessageLog::STATUS_QUEUED)->update([
            'status' => MessageLog::STATUS_FAILED,
            'error_message' => 'The reviewed invoice email could not be delivered by the mail worker.',
            'failed_at' => now(),
        ]);
    }
}
