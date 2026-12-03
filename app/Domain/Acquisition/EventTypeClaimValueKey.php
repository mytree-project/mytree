<?php

declare(strict_types=1);

namespace App\Domain\Acquisition;

enum EventTypeClaimValueKey: string
{
    case Birth = 'birth';
    case Baptism = 'baptism';
    case Marriage = 'marriage';
    case Death = 'death';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(
            static fn (self $key): string => $key->value,
            self::cases(),
        );
    }
}
