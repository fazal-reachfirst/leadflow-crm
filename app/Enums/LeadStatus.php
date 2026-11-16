<?php

namespace App\Enums;

/**
 * The default sales pipeline (CLAUDE.md): New → Contacted → Qualified →
 * Quotation Sent → Negotiation → Won / Lost. Stored as a string, so making
 * stages configurable per workspace later needs no enum column change.
 */
enum LeadStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Qualified = 'qualified';
    case QuotationSent = 'quotation_sent';
    case Negotiation = 'negotiation';
    case Won = 'won';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Contacted => 'Contacted',
            self::Qualified => 'Qualified',
            self::QuotationSent => 'Quotation Sent',
            self::Negotiation => 'Negotiation',
            self::Won => 'Won',
            self::Lost => 'Lost',
        };
    }

    /**
     * A Flux badge colour.
     */
    public function color(): string
    {
        return match ($this) {
            self::New => 'sky',
            self::Contacted => 'blue',
            self::Qualified => 'indigo',
            self::QuotationSent => 'violet',
            self::Negotiation => 'amber',
            self::Won => 'green',
            self::Lost => 'zinc',
        };
    }

    public function isOpen(): bool
    {
        return $this !== self::Won && $this !== self::Lost;
    }

    /**
     * @return array<string, string> value => label
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $s) => [$s->value => $s->label()])->all();
    }
}
