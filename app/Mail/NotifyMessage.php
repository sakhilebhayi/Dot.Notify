<?php

namespace App\Mail;

use App\Models\NotifyLog;
use App\Models\NotifySuppression;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\Facades\URL;

/**
 * EA-3: every notification Dot.Notify emails for a company (before EA-3 a bare Mail::raw).
 *
 * HTML in the shared Dot.Notify mail theme plus a plain-text part. The body is the company's rendered template,
 * shown as text: every line is escaped and only absolute https links are made clickable, so nothing a payload carries
 * can become markup or a disguised link. Each message says whom it is from (the company, and the Dot app that raised
 * it). Anything but a security notice carries a one-click unsubscribe (RFC 8058) for that kind of notice from that
 * company, which works for people with no Dot.Notify account.
 */
class NotifyMessage extends Mailable
{
    public string $unsubscribeUrl = '';

    /**
     * @param  string  $text  the rendered body
     * @param  string|null  $company  the company's name
     * @param  string|null  $platform  the Dot app that raised it ("Dot.Sheet"), when known
     */
    public function __construct(
        public NotifyLog $log,
        public string $text,
        public ?string $company = null,
        public ?string $platform = null,
    ) {
        // Names reach the mail theme's Markdown pass: keep them to plain text.
        $this->company = $company !== null ? self::plain($company) : null;
        $this->platform = $platform !== null ? self::plain($platform) : null;

        if (($log->notification_type ?: 'transactional') !== 'security') {
            $this->unsubscribeUrl = URL::signedRoute('notify.unsubscribe', [
                't' => $log->team_id,
                'e' => (string) $log->event,
                'h' => NotifySuppression::hash($log->recipient),
            ]);
        }
    }

    public function envelope(): Envelope
    {
        $name = $this->platform ? $this->platform.' via Dot.Notify' : (string) config('mail.from.name', 'Dot.Notify');

        return new Envelope(
            from: new Address((string) config('mail.from.address'), $name),
            subject: $this->log->subject ?: 'Notification',
        );
    }

    public function headers(): Headers
    {
        if ($this->unsubscribeUrl === '') {
            return new Headers;
        }

        return new Headers(text: [
            'List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'notify-mail.message',
            text: 'notify-mail.text',
            with: ['html' => self::toHtml($this->text)],
        );
    }

    /**
     * Text to HTML paragraphs: escaped, https links clickable, nothing else. Emitted as one HTML block with no blank
     * lines, so the mail theme's Markdown pass leaves it untouched (no [label](url) or emphasis is ever interpreted).
     */
    public static function toHtml(string $text): string
    {
        $paragraphs = preg_split('/\R{2,}/', trim($text)) ?: [];

        $html = array_map(function (string $paragraph): string {
            $lines = array_map(function (string $line): string {
                $escaped = e($line);

                return (string) preg_replace_callback('~https://[^\s<>"\']+~', function (array $m): string {
                    $url = rtrim($m[0], '.,;:)');
                    $rest = substr($m[0], strlen($url));

                    return '<a href="'.$url.'" style="color:#1d4ed8;text-decoration:underline;">'.$url.'</a>'.$rest;
                }, $escaped);
            }, preg_split('/\R/', $paragraph) ?: []);

            return '<p style="margin:0 0 16px;line-height:1.55;">'.implode('<br>', $lines).'</p>';
        }, $paragraphs);

        return '<div class="nf-mail-body">'.implode('', $html).'</div>';
    }

    private static function plain(string $name): string
    {
        return trim((string) preg_replace('/[\[\]()<>*_`#|\\\r\n]+/', ' ', $name));
    }
}
