<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ExpenseStatus: string implements HasLabel
{
    case OPEN = 'open';
    case PROCESSING = 'processing';
    case VERIFY_DELIVERY = 'verify_delivery';
    case FAILED = 'failed';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::OPEN => 'Offen',
            self::PROCESSING => 'PDF wird erstellt',
            self::VERIFY_DELIVERY => 'Versand prüfen',
            self::FAILED => 'PDF-Fehler',
            self::APPROVED => 'Geprüft',
            self::REJECTED => 'Verworfen',
        };
    }
}
