<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * VATSSA: the outcome of a transfer-in request, to the address the request came from.
 * The text comes from the Email templates page (terminal_transfer_*).
 */
class VatssaTerminalOutcomeMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, string>  $textLines
     */
    public function __construct(public string $mailSubject, public ?string $firstName, public array $textLines) {}

    public function build(): self
    {
        return $this->subject($this->mailSubject)->markdown('vatssa.mail.terminal-outcome', [
            'firstName' => $this->firstName,
            'textLines' => $this->textLines,
        ]);
    }
}
