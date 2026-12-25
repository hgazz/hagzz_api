<?php

namespace App\Support;

use App\Models\Address;
use App\Models\Country;
use App\Models\Training;

/** What differs from one country to the next: the currency and how to pay. */
class Market
{
    public const ONLINE = 'online';
    public const AT_ACADEMY = 'at_academy';

    /** Used when the countries table has no currency for the country. */
    private const CURRENCIES = [1 => 'EGP', 4 => 'QAR'];

    /** SkipCash charges in Qatari riyals and is sent no currency. */
    private const ONLINE_CURRENCIES = ['QAR'];

    public static function currencyOf(?int $countryId): ?string
    {
        if (! $countryId) {
            return null;
        }
        $key = "market.currency.$countryId";
        if (! app()->bound($key)) {
            $saved = Country::find($countryId)?->getAttribute('currency_code');
            app()->instance($key, strtoupper((string) $saved) ?: (self::CURRENCIES[$countryId] ?? ''));
        }

        return app($key) ?: null;
    }

    /** The training is paid for where it takes place. */
    public static function trainingCurrency(Training $training): ?string
    {
        $address = $training->relationLoaded('address') ? $training->address : null;
        $countryId = $address?->getAttribute('country_id')
            ?? Address::whereKey($training->address_id)->value('country_id');

        return self::currencyOf($countryId ? (int) $countryId : null);
    }

    public static function paymentMethod(?string $currency): string
    {
        return in_array($currency, self::ONLINE_CURRENCIES, true) ? self::ONLINE : self::AT_ACADEMY;
    }
}
