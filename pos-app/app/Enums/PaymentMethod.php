<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case QrisManual = 'qris_manual';
    case Debit = 'debit';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Tunai',
            self::QrisManual => 'QRIS',
            self::Debit => 'Debit',
        };
    }
}
