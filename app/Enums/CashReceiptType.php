<?php

namespace App\Enums;

enum CashReceiptType: string
{
    case CONSOMMATION_BAR = 'BAR';
    case CONSOMMATION_RESTAURANT = 'RESTAURANT';
    case CONSOMMATION_BAR_RESTAURANT = 'RESTAURANT / BAR';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
