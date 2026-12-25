<?php

namespace App\Services;

use App\Models\CustomerRequest;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Validation\ValidationException;

final class PortalSampleLabels
{
    public const PATTERN = '/\AL1-([1-9][0-9]{0,17})-([1-9][0-9]{0,8})-[0-9A-F]{20}\z/';

    public function __construct(private readonly Encrypter $encrypter) {}

    /** A reprint keeps the same code. A new approval invalidates every earlier label. */
    public function edition(CustomerRequest $ticket): string
    {
        $approval = $ticket->extra_data['intake_approval'] ?? [];

        return hash('sha256', implode('|', [
            $ticket->lab_id, $ticket->customer_id, $ticket->warehouse_id, $ticket->id,
            $approval['revision'] ?? '', $approval['approved_at'] ?? '', count($ticket->extra_data['approval_history'] ?? []),
        ]));
    }

    /** The printed position starts at one, even for a request without a batch. */
    public function code(CustomerRequest $ticket, int $index): string
    {
        $prefix = 'L1-'.$ticket->id.'-'.($index + 1);
        $signature = hash_hmac('sha256', 'portal-sample|'.$prefix.'|'.$this->edition($ticket), $this->encrypter->getKey());

        return $prefix.'-'.strtoupper(substr($signature, 0, 20));
    }

    /** @return array{ticket:int,index:int} */
    public function identify(string $code): array
    {
        if (! preg_match(self::PATTERN, $code, $parts)) {
            throw ValidationException::withMessages(['code' => 'Código inválido. Leia a etiqueta do pedido ou introduza o código impresso.']);
        }

        return ['ticket' => (int) $parts[1], 'index' => (int) $parts[2] - 1];
    }

    public function verify(CustomerRequest $ticket, int $index, string $code): void
    {
        if (! isset($ticket->extra_data['intake_approval']['revision']) || ! hash_equals($this->code($ticket, $index), $code)) {
            throw ValidationException::withMessages(['code' => 'Esta etiqueta não corresponde à aprovação actual. Confirme o pedido e imprima uma nova etiqueta.']);
        }
    }

    /**
     * @param  list<int>  $indexes
     * @param  list<string>  $codes
     */
    public function verifyDelivery(CustomerRequest $ticket, array $indexes, array $codes): void
    {
        if (count($codes) !== count($indexes)) {
            throw ValidationException::withMessages(['codes' => 'Confirme uma etiqueta por amostra.']);
        }
        foreach ($indexes as $position => $index) {
            $this->verify($ticket, $index, $codes[$position]);
        }
    }
}
