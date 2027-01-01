<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/** Contact details that the user really wrote. The model may not invent or complete one. */
final class Contact
{
    /** Where a number without a country code may be from, after the company's own country. */
    private const PHONE_REGIONS = ['SA', 'EG'];

    public static function email(?string $email, string $said): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) && str_contains(mb_strtolower($said), $email) ? $email : null;
    }

    /** Tables keep "+966501234567" and "966". The screens send "+966 501234567". */
    public static function spaced(?string $phone, ?string $code): ?string
    {
        return blank($phone) || blank($code) ? $phone : preg_replace('/^\+'.preg_quote($code, '/').'(?=\d)/', "+{$code} ", $phone);
    }

    /** As the screens send it: "+966 501234567". */
    public static function phone(?string $phone, string $said): ?string
    {
        $phone = preg_replace('/[^\d+]/', '', Words::plain($phone));
        $digitsSaid = preg_replace('/\D/', '', Words::plain($said).implode(' ', Spoken::numbers($said)));
        $regions = array_unique(array_filter([tenant()?->country?->iso2, ...self::PHONE_REGIONS]));

        foreach ($phone === '' ? [] : $regions as $region) {
            try {
                $number = PhoneNumberUtil::getInstance()->parse(preg_replace('/^00/', '+', $phone), $region);
            } catch (NumberParseException) {
                continue;
            }
            $national = (string) $number->getNationalNumber();
            if (PhoneNumberUtil::getInstance()->isValidNumber($number) && str_contains($digitsSaid, $national)) {
                return "+{$number->getCountryCode()} {$national}";
            }
        }

        return null;
    }
}
