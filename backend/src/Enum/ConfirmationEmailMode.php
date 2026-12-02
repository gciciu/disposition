<?php

namespace App\Enum;

/**
 * Where to send customer outcome emails (left_on_site / neighbor) and announcements.
 */
enum ConfirmationEmailMode: string
{
    case Test = 'test';
    case Client = 'client';

    public static function tryFromMixed(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }
        if (!\is_string($value)) {
            return null;
        }

        return self::tryFrom(trim($value));
    }

    public static function default(): self
    {
        return self::Test;
    }
}
