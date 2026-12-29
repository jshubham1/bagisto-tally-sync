<?php

namespace OpenTally\BagistoTallySync\Support;

class GstValidator
{
    /**
     * Official GSTIN Mod-36 checksum character alphabet.
     *
     * @var string
     */
    private const CHECKSUM_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /**
     * Canonical mapping of Indian GST state and union territory codes to names.
     *
     * @var array<string, string>
     */
    public const STATE_CODES = [
        '01' => 'Jammu and Kashmir',
        '02' => 'Himachal Pradesh',
        '03' => 'Punjab',
        '04' => 'Chandigarh',
        '05' => 'Uttarakhand',
        '06' => 'Haryana',
        '07' => 'Delhi',
        '08' => 'Rajasthan',
        '09' => 'Uttar Pradesh',
        '10' => 'Bihar',
        '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh',
        '13' => 'Nagaland',
        '14' => 'Manipur',
        '15' => 'Mizoram',
        '16' => 'Tripura',
        '17' => 'Meghalaya',
        '18' => 'Assam',
        '19' => 'West Bengal',
        '20' => 'Jharkhand',
        '21' => 'Odisha',
        '22' => 'Chhattisgarh',
        '23' => 'Madhya Pradesh',
        '24' => 'Gujarat',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu',
        '27' => 'Maharashtra',
        '28' => 'Andhra Pradesh',
        '29' => 'Karnataka',
        '30' => 'Goa',
        '31' => 'Lakshadweep',
        '32' => 'Kerala',
        '33' => 'Tamil Nadu',
        '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands',
        '36' => 'Telangana',
        '37' => 'Andhra Pradesh',
        '38' => 'Ladakh',
        '97' => 'Other Territory',
        '99' => 'Centre Jurisdiction',
    ];

    /**
     * Validate a 15-character Indian GSTIN including state code and Mod-36 checksum.
     */
    public static function isValidGstin(?string $gstin): bool
    {
        if ($gstin === null) {
            return false;
        }

        $normalized = strtoupper(trim($gstin));

        if (! preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $normalized)) {
            return false;
        }

        $stateCode = substr($normalized, 0, 2);

        if (! array_key_exists($stateCode, self::STATE_CODES)) {
            return false;
        }

        $expectedCheck = self::computeChecksum(substr($normalized, 0, 14));

        return $expectedCheck !== null
            && $normalized[14] === $expectedCheck;
    }

    /**
     * Compute the 15th-character Mod-36 checksum for a 14-character GSTIN prefix.
     */
    public static function computeChecksum(string $prefix14): ?string
    {
        $normalized = strtoupper(trim($prefix14));

        if (strlen($normalized) !== 14) {
            return null;
        }

        $sum = 0;

        for ($index = 0; $index < 14; $index++) {
            $codePoint = strpos(self::CHECKSUM_ALPHABET, $normalized[$index]);

            if ($codePoint === false) {
                return null;
            }

            $factor = ($index % 2 === 0) ? 1 : 2;

            $product = $codePoint * $factor;

            $sum += intdiv($product, 36) + ($product % 36);
        }

        $checkCodePoint = (36 - ($sum % 36)) % 36;

        return self::CHECKSUM_ALPHABET[$checkCodePoint];
    }

    /**
     * Resolve a two-digit Indian GST state code from a GSTIN or state name.
     */
    public static function resolveStateCode(?string $gstin, ?string $stateName = null): ?string
    {
        if ($gstin !== null) {
            $cleanGstin = strtoupper(trim($gstin));

            if (preg_match('/^([0-9]{2})[A-Z0-9]{13}$/', $cleanGstin, $matches)) {
                $code = $matches[1];

                if (array_key_exists($code, self::STATE_CODES)) {
                    return $code;
                }
            }
        }

        if ($stateName === null) {
            return null;
        }

        $trimmedState = trim($stateName);

        if ($trimmedState === '') {
            return null;
        }

        if (preg_match('/^([0-9]{2})\b/', $trimmedState, $matches)) {
            $code = $matches[1];

            if (array_key_exists($code, self::STATE_CODES)) {
                return $code;
            }
        }

        $needle = self::normalizeStateName($trimmedState);

        foreach (self::STATE_CODES as $code => $canonicalName) {
            if (self::normalizeStateName($canonicalName) === $needle) {
                return (string) $code;
            }
        }

        $aliases = [
            'orissa' => '21',
            'uttaranchal' => '05',
            'pondicherry' => '34',
            'nct of delhi' => '07',
            'new delhi' => '07',
            'jammu kashmir' => '01',
            'daman and diu' => '26',
            'dadra and nagar haveli' => '26',
            'andaman nicobar' => '35',
        ];

        return $aliases[$needle] ?? null;
    }

    /**
     * Determine whether supply between company and party is inter-state under Indian GST.
     */
    public static function isInterState(
        ?string $companyGstin,
        ?string $companyState,
        ?string $partyGstin,
        ?string $placeOfSupply,
    ): ?bool {
        $originCode = self::resolveStateCode($companyGstin, $companyState);

        $destinationCode = self::resolveStateCode($partyGstin, $placeOfSupply);

        if (
            $originCode === null
            || $destinationCode === null
        ) {
            return null;
        }

        return $originCode !== $destinationCode;
    }

    /**
     * Normalize a state label for case- and punctuation-insensitive lookup.
     */
    protected static function normalizeStateName(string $name): string
    {
        $lower = strtolower(str_replace('&', 'and', $name));

        $cleaned = (string) preg_replace('/[^a-z0-9]+/', ' ', $lower);

        return trim($cleaned);
    }
}
