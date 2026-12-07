<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Contacts;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;

/**
 * Country normalization (§11.4): the stored value as an ISO 3166-1 alpha-2 code, else the
 * `azoho.country` mapping of the lower-cased text, else `country.fallback_strategy`
 * (`domain` → key `domain:{site_key}`, `lang` → key `lang:{lang}`, `fail`). Nothing is guessed.
 */
final class Countries
{
    /** Officially assigned ISO 3166-1 alpha-2 codes. */
    private const ISO2 = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ '
        . 'CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR '
        . 'GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP '
        . 'KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT '
        . 'MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW '
        . 'SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG '
        . 'UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';

    public const STRATEGIES = ['fail', 'domain', 'lang'];

    public function __construct(private readonly Mappings $mappings, private readonly string $strategy = 'fail')
    {
    }

    public static function isIso2(string $value): bool
    {
        return preg_match('~^[A-Z]{2}$~', $value) === 1 && str_contains(' ' . self::ISO2 . ' ', ' ' . $value . ' ');
    }

    /**
     * @param string|null $iso the source's ISO code, when it stored one
     * @param string|null $text the country as the buyer entered it
     * @return string|null ISO2; null only when the order holds no country at all and the strategy is `fail`
     * @throws MappingException COUNTRY when a stored country cannot be mapped
     */
    public function resolve(?string $iso, ?string $text, Connection $connection, ?string $domain = null, ?string $lang = null): ?string
    {
        foreach ([$iso, $text] as $candidate) {
            $code = strtoupper(trim((string) $candidate));

            if (self::isIso2($code)) {
                return $code;
            }
        }

        $text = mb_strtolower(trim((string) $text));

        if ($text !== '' && ($mapped = $this->mapped($text, $connection)) !== null) {
            return $mapped;
        }

        $fallback = match ($this->strategy) {
            'domain' => $domain !== null && $domain !== '' ? $this->mapped('domain:' . $domain, $connection) : null,
            'lang' => $lang !== null && $lang !== '' ? $this->mapped('lang:' . $lang, $connection) : null,
            default => null,
        };

        if ($fallback !== null) {
            return $fallback;
        }

        if ($text === '' && $this->strategy === 'fail') {
            return null;
        }

        throw new MappingException(MappingException::COUNTRY, 'No azoho.country mapping turns the order country into an ISO code.', array_filter([
            'country' => $text !== '' ? mb_substr($text, 0, 60) : null,
            'strategy' => $this->strategy,
        ], static fn ($v) => $v !== null));
    }

    private function mapped(string $key, Connection $connection): ?string
    {
        $value = $this->mappings->exact(MappingDomains::COUNTRY, $key, $connection->id(), $connection->environment());

        return is_string($value) && self::isIso2(strtoupper($value)) ? strtoupper($value) : null;
    }
}
