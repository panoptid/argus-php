<?php

declare(strict_types=1);

namespace Panoptid\Argus\Phone;

/**
 * Turns whatever a user typed into a strict E.164 phone number.
 *
 * Implement this interface to plug in a full phone library, for example
 * giggsey/libphonenumber-for-php (see the README).
 */
interface PhoneNormalizerInterface
{
    /**
     * @param string $raw Phone number as entered or stored.
     * @param string|null $defaultCountryIso ISO 3166-1 alpha-2 country used to interpret a number
     *                                       written in national format; null when unknown.
     *
     * @return string|null "+" followed by 7 to 15 digits, the first one not zero; null when
     *                     the input cannot be turned into a valid number.
     */
    public function normalize(
        #[\SensitiveParameter]
        string $raw,
        ?string $defaultCountryIso = null
    ): ?string;
}
