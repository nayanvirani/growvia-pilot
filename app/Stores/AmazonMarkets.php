<?php

namespace App\Stores;

/** The countries where Amazon sells, with the addresses and numbers Amazon uses for each. */
class AmazonMarkets
{
    /** Country => [name, marketplace number, region, Seller Central, shop, currency, usual language] */
    private const LIST = [
        'IN' => ['India', 'A21TJRUUN4KGV', 'eu', 'sellercentral.amazon.in', 'amazon.in', 'INR', 'en_IN'],
        'US' => ['United States', 'ATVPDKIKX0DER', 'na', 'sellercentral.amazon.com', 'amazon.com', 'USD', 'en_US'],
        'UK' => ['United Kingdom', 'A1F83G8C2ARO7P', 'eu', 'sellercentral-europe.amazon.com', 'amazon.co.uk', 'GBP', 'en_GB'],
        'AE' => ['United Arab Emirates', 'A2VIGQ35RCS4UG', 'eu', 'sellercentral.amazon.ae', 'amazon.ae', 'AED', 'en_AE'],
        'AU' => ['Australia', 'A39IBJ37TRP1C6', 'fe', 'sellercentral.amazon.com.au', 'amazon.com.au', 'AUD', 'en_AU'],
        'BE' => ['Belgium', 'AMEN7PMS3EDWL', 'eu', 'sellercentral.amazon.com.be', 'amazon.com.be', 'EUR', 'fr_BE'],
        'BR' => ['Brazil', 'A2Q3Y263D00KWC', 'na', 'sellercentral.amazon.com.br', 'amazon.com.br', 'BRL', 'pt_BR'],
        'CA' => ['Canada', 'A2EUQ1WTGCTBG2', 'na', 'sellercentral.amazon.ca', 'amazon.ca', 'CAD', 'en_CA'],
        'EG' => ['Egypt', 'ARBP9OOSHTCHU', 'eu', 'sellercentral.amazon.eg', 'amazon.eg', 'EGP', 'ar_AE'],
        'FR' => ['France', 'A13V1IB3VIYZZH', 'eu', 'sellercentral-europe.amazon.com', 'amazon.fr', 'EUR', 'fr_FR'],
        'DE' => ['Germany', 'A1PA6795UKMFR9', 'eu', 'sellercentral-europe.amazon.com', 'amazon.de', 'EUR', 'de_DE'],
        'IE' => ['Ireland', 'A28R8C7NBKEWEA', 'eu', 'sellercentral.amazon.ie', 'amazon.ie', 'EUR', 'en_IE'],
        'IT' => ['Italy', 'APJ6JRA9NG5V4', 'eu', 'sellercentral-europe.amazon.com', 'amazon.it', 'EUR', 'it_IT'],
        'JP' => ['Japan', 'A1VC38T7YXB528', 'fe', 'sellercentral.amazon.co.jp', 'amazon.co.jp', 'JPY', 'ja_JP'],
        'MX' => ['Mexico', 'A1AM78C64UM0Y8', 'na', 'sellercentral.amazon.com.mx', 'amazon.com.mx', 'MXN', 'es_MX'],
        'NL' => ['Netherlands', 'A1805IZSGTT6HS', 'eu', 'sellercentral.amazon.nl', 'amazon.nl', 'EUR', 'nl_NL'],
        'PL' => ['Poland', 'A1C3SOZRARQ6R3', 'eu', 'sellercentral.amazon.pl', 'amazon.pl', 'PLN', 'pl_PL'],
        'SA' => ['Saudi Arabia', 'A17E79C6D8DWNP', 'eu', 'sellercentral.amazon.sa', 'amazon.sa', 'SAR', 'ar_AE'],
        'SG' => ['Singapore', 'A19VAU5U5O7RUS', 'fe', 'sellercentral.amazon.sg', 'amazon.sg', 'SGD', 'en_SG'],
        'ZA' => ['South Africa', 'AE08WJ6YKNBMC', 'eu', 'sellercentral.amazon.co.za', 'amazon.co.za', 'ZAR', 'en_ZA'],
        'ES' => ['Spain', 'A1RKKUPIHCS9HS', 'eu', 'sellercentral-europe.amazon.com', 'amazon.es', 'EUR', 'es_ES'],
        'SE' => ['Sweden', 'A2NODRKZP88ZB9', 'eu', 'sellercentral.amazon.se', 'amazon.se', 'SEK', 'sv_SE'],
        'TR' => ['Turkey', 'A33AVAJ2PDY3EV', 'eu', 'sellercentral.amazon.com.tr', 'amazon.com.tr', 'TRY', 'tr_TR'],
    ];

    /** @return array{code: string, name: string, id: string, region: string, panel: string, shop: string, currency: string, language: string} */
    public static function get(?string $country): array
    {
        $code = isset(self::LIST[$country]) ? $country : 'IN'; // Shops connected before other countries were offered.

        return ['code' => $code] + array_combine(['name', 'id', 'region', 'panel', 'shop', 'currency', 'language'], self::LIST[$code]);
    }

    /** @return array<string, string> Country => name */
    public static function names(): array
    {
        return array_map(fn ($m) => $m[0], self::LIST);
    }
}
