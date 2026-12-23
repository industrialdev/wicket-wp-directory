<?php

declare(strict_types=1);

namespace Wicket\Directory\Query;

/**
 * Turns a typed Canadian province or US state name into the MDP's codes.
 *
 * The MDP stores an address's `state_name` as a code for Canada and the
 * United States (`ON`, `MI`) and as plain text for every other country
 * (`Cherkasy`), so "Ontario" matches nothing by itself (api-queries.md,
 * "Location").
 */
final class StateNames
{
    /**
     * Shortest text matched as the start of a name. Shorter text is a code, or too vague.
     */
    public const MIN_LENGTH = 3;

    /**
     * Code => names, English then French where it differs, normalized as normalize() does.
     */
    private const NAMES = [
        // Canada.
        'AB' => ['alberta'],
        'BC' => ['british columbia', 'colombie britannique'],
        'MB' => ['manitoba'],
        'NB' => ['new brunswick', 'nouveau brunswick'],
        'NL' => ['newfoundland and labrador', 'terre neuve et labrador', 'labrador'],
        'NS' => ['nova scotia', 'nouvelle ecosse'],
        'NT' => ['northwest territories', 'territoires du nord ouest'],
        'NU' => ['nunavut'],
        'ON' => ['ontario'],
        'PE' => ['prince edward island', 'ile du prince edouard', 'pei'],
        'QC' => ['quebec'],
        'SK' => ['saskatchewan'],
        'YT' => ['yukon'],
        // United States.
        'AL' => ['alabama'],
        'AK' => ['alaska'],
        'AZ' => ['arizona'],
        'AR' => ['arkansas'],
        'CA' => ['california', 'californie'],
        'CO' => ['colorado'],
        'CT' => ['connecticut'],
        'DE' => ['delaware'],
        'DC' => ['district of columbia', 'district de columbia', 'washington dc'],
        'FL' => ['florida', 'floride'],
        'GA' => ['georgia', 'georgie'],
        'HI' => ['hawaii', 'hawai'],
        'ID' => ['idaho'],
        'IL' => ['illinois'],
        'IN' => ['indiana'],
        'IA' => ['iowa'],
        'KS' => ['kansas'],
        'KY' => ['kentucky'],
        'LA' => ['louisiana', 'louisiane'],
        'ME' => ['maine'],
        'MD' => ['maryland'],
        'MA' => ['massachusetts'],
        'MI' => ['michigan'],
        'MN' => ['minnesota'],
        'MS' => ['mississippi'],
        'MO' => ['missouri'],
        'MT' => ['montana'],
        'NE' => ['nebraska'],
        'NV' => ['nevada'],
        'NH' => ['new hampshire'],
        'NJ' => ['new jersey'],
        'NM' => ['new mexico', 'nouveau mexique'],
        'NY' => ['new york'],
        'NC' => ['north carolina', 'caroline du nord'],
        'ND' => ['north dakota', 'dakota du nord'],
        'OH' => ['ohio'],
        'OK' => ['oklahoma'],
        'OR' => ['oregon'],
        'PA' => ['pennsylvania', 'pennsylvanie'],
        'PR' => ['puerto rico', 'porto rico'],
        'RI' => ['rhode island'],
        'SC' => ['south carolina', 'caroline du sud'],
        'SD' => ['south dakota', 'dakota du sud'],
        'TN' => ['tennessee'],
        'TX' => ['texas'],
        'UT' => ['utah'],
        'VT' => ['vermont'],
        'VA' => ['virginia', 'virginie'],
        'WA' => ['washington'],
        'WV' => ['west virginia', 'virginie occidentale'],
        'WI' => ['wisconsin'],
        'WY' => ['wyoming'],
    ];

    /**
     * The codes of the provinces and states whose name starts with the text.
     *
     * Ignores case, accents, hyphens and full stops. A full name gives only
     * its own code: "Virginie" isn't also "Virginie-Occidentale".
     *
     * @param string $text Location search.
     *
     * @return list<string> Empty when nothing matches.
     */
    public static function codes(string $text): array
    {
        $text = self::normalize($text);

        if (strlen($text) < self::MIN_LENGTH) {
            return [];
        }

        $codes = [];

        foreach (self::NAMES as $code => $names) {
            if (in_array($text, $names, true)) {
                return [$code];
            }

            foreach ($names as $name) {
                if (str_starts_with($name, $text)) {
                    $codes[] = $code;
                    break;
                }
            }
        }

        return $codes;
    }

    /**
     * Lowercase ASCII words separated by single spaces.
     *
     * @param string $text Any text.
     *
     * @return string
     */
    private static function normalize(string $text): string
    {
        $text = strtolower(remove_accents(str_replace('.', '', $text)));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $text));
    }
}
