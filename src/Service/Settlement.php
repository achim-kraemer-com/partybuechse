<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Was der Abgleich mit dem Player vorgefunden hat, bevor die Büchse etwas startet.
 *
 * Vier Fälle, die ein PlaybackSync-Durchgang unterscheiden muss:
 *  - der Normalfall: nichts oder ein abgehakter Wunsch ($actions),
 *  - der gerade gestartete Wunsch ist noch nicht im Player angekommen, oder der Player zeigt
 *    nach einem einzigen Blick etwas anderes ($hold: einen Durchgang abwarten),
 *  - der Startbefehl ist gar nicht angekommen ($problem: melden, nichts Neues starten),
 *  - unser Titel ist durch und Spotify hat selbst entschieden, was weiterläuft
 *    ($spotifyChose: den Player sofort zurückholen, statt einen fremden Titel auszusitzen).
 */
final class Settlement
{
    /** @param string[] $actions */
    public function __construct(
        public readonly array $actions = [],
        public readonly bool $hold = false,
        public readonly ?string $problem = null,
        public readonly bool $spotifyChose = false,
    ) {
    }
}
