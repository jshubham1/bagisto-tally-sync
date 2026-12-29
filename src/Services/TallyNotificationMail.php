<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TallyNotificationMail extends Mailable
{
    /**
     * Create a new notification mailable instance.
     */
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $bodyText,
        public readonly ?string $attachmentBytes = null,
        public readonly ?string $attachmentName = null,
        public readonly string $attachmentMime = 'application/pdf',
    ) {}

    /**
     * Build the message envelope containing the email subject line.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine,
        );
    }

    /**
     * Build the message HTML content from the plain-text notification body.
     */
    public function content(): Content
    {
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.55;color:#111827;">'
            .nl2br(e($this->bodyText))
            .'</div>';

        return new Content(
            htmlString: $html,
        );
    }

    /**
     * Attach optional generated binary PDF or report data to the outgoing email.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        if (
            $this->attachmentBytes === null
            || $this->attachmentName === null
            || $this->attachmentName === ''
        ) {
            return [];
        }

        $bytes = $this->attachmentBytes;

        return [
            Attachment::fromData(static fn (): string => $bytes, $this->attachmentName)
                ->withMime($this->attachmentMime),
        ];
    }
}
