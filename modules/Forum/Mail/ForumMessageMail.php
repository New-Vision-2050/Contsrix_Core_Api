<?php

declare(strict_types=1);

namespace Modules\Forum\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ForumMessageMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array<int, array{sender: string, at: string, text: string, files: array<int, string>}> $quotes
     */
    public function __construct(
        public string $subjectLine,
        public string $writtenBody,
        public string $senderName,
        public ?string $senderEmail,
        public string $groupName,
        public array $quotes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine,
            replyTo: $this->senderEmail !== null && $this->senderEmail !== ''
                ? [new Address($this->senderEmail, $this->senderName)]
                : [],
        );
    }

    public function content(): Content
    {
        $blocks = '';
        foreach ($this->quotes as $quote) {
            $files = '';
            foreach ($quote['files'] as $file) {
                $files .= '<div style="margin-top:4px;font-size:13px;"><a href="' . e($file) . '">' . e($file) . '</a></div>';
            }
            $blocks .= '<div style="margin:0 0 12px;padding:12px;border:1px solid #eee;border-radius:8px;background:#fafafa;">'
                . '<div style="font-size:13px;font-weight:700;">' . e($quote['sender']) . '</div>'
                . '<div style="font-size:12px;color:#777;">' . e($quote['at']) . '</div>'
                . '<div style="margin-top:8px;white-space:pre-wrap;">' . e($quote['text']) . '</div>'
                . $files
                . '</div>';
        }

        $html = '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;color:#222;line-height:1.6;">'
            . '<p style="white-space:pre-wrap;">' . e($this->writtenBody) . '</p>'
            . '<p style="font-size:13px;color:#666;">من مجموعة «' . e($this->groupName) . '» — أرسلها ' . e($this->senderName) . '</p>'
            . $blocks
            . '</div>';

        return new Content(htmlString: $html);
    }
}
