<?php

namespace App\Access;

/**
 * A display name for a guest account, Docker style: "<adjective> <character>" (2026-12-10).
 *
 * A guest has no name of their own (no email, no password, nothing personal), so the home screen
 * used to greet them with a bare "Hello". The name is what a visitor reads, shows a friend and
 * recognises on the stand screen, so it carries the project's humour rather than a number.
 *
 * Drawn from the same well as the website's footer lines (`monad_knowledge/web/static/js/eggs.js`):
 * the Hitchhiker's Guide, the Nostromo, Black Flag and straight edge, Hedy Lamarr and Harald
 * Bluetooth, and the radio physics the lab measures. "Kyanu Reeves" is the researcher's own entry.
 *
 * Not unique and not meant to be: an identity is the account id and the participant code. With
 * |ADJECTIVES| x |CHARACTERS| combinations two visitors on one day rarely share a name, and if they
 * do it is a joke, not a defect. Plain ASCII plus hyphens, so the name prints on any stand screen.
 */
final class GuestNameGenerator
{
    /** @var list<string> */
    public const ADJECTIVES = [
        'Mostly Harmless',
        'Unpanicked',
        'Stationary',
        'Scattered',
        'Reflective',
        'Coaxial',
        'Two-Antenna',
        'Straight-Edge',
        'Out-of-Step',
        'Frequency-Hopping',
        'Punctual',
        'Wireless',
        'Towel-Carrying',
        'Improbable',
        'Multipath',
        'Line-of-Sight',
        'Doppler-Shifted',
        'Beaconing',
        'Microwaved',
        'Five-Gigahertz',
        'Caffeinated',
        'Hyperspace',
        'Low-Latency',
        'Well-Grounded',
        'Encrypted',
        'Fully Charged',
        'Slightly Reflective',
        'Funny',
    ];

    /** @var list<string> */
    public const CHARACTERS = [
        'Arthur Dent',
        'Ford Prefect',
        'Zaphod',
        'Trillian',
        'Marvin',
        'Slartibartfast',
        'Deep Thought',
        'Babel Fish',
        'Vogon Poet',
        'Bowl of Petunias',
        'Sperm Whale',
        'Ripley',
        'Jonesy',
        'Mother',
        'Nostromo',
        'Hedy Lamarr',
        'Harald Bluetooth',
        'Kyanu Reeves',
        'Wizard',
        'Hitchhiker',
        'Raspberry',
        'Antenna',
        'Packet',
        'Subcarrier',
        'Mosh Pit',
        'Spare microSD',
        'Petunia',
        'Lunch Microwave',
    ];

    public static function generate(): string
    {
        return self::ADJECTIVES[random_int(0, count(self::ADJECTIVES) - 1)]
            . ' '
            . self::CHARACTERS[random_int(0, count(self::CHARACTERS) - 1)];
    }
}
