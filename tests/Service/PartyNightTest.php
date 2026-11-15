<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Guest;
use App\Entity\Party;
use App\Entity\Suggestion;
use App\Entity\SuggestionStatus;
use App\Repository\PartyRepository;
use App\Repository\SuggestionRepository;
use App\Service\PlaybackSync;
use App\Service\VotingService;
use App\Service\WishPlaylist;
use App\Tests\Support\Fixtures;
use App\Tests\Support\SchemaTrait;
use App\Tests\Support\SpotifyPlayerSimulator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Ein ganzer Abend am Stück, Sekunde für Sekunde – die Probe, die kein Einzelfall ersetzt.
 *
 * Die Einzeltests in PlaybackSyncTest prüfen je eine Entscheidung. Falsch gelaufen ist auf dem
 * Server aber der Zusammenhang: Ein Wechsel, bei dem niemand im Übernahmefenster war, ein
 * Autoplay-Titel, der danach drei Minuten lief, eine verspätete Antwort von Spotify, die einen
 * Wunsch mitten im Lied abhakte. Hier läuft deshalb ein echter Player mit (der Simulator), und
 * am Ende steht der Mitschnitt: Was war wirklich zu hören, in welcher Reihenfolge, wie lange?
 *
 * Geprüft wird jedes Mal dasselbe: Es lief nur, was sich jemand gewünscht hat, in der
 * Reihenfolge der Rangliste, und jeder Titel lief ganz durch.
 */
final class PartyNightTest extends KernelTestCase
{
    use SchemaTrait;

    /** Der Hintergrunddienst tickt jede Sekunde (app:party:sync --watch --interval=1). */
    private const TICK_SECONDS = 1;

    private EntityManagerInterface $em;
    private SpotifyPlayerSimulator $player;
    private MockClock $clock;
    private PlaybackSync $sync;
    private VotingService $voting;
    private SuggestionRepository $suggestions;
    private Party $party;

    /** @var Guest[] */
    private array $guests = [];

    /** @var Suggestion[] W1 … W5, bestbewertet zuerst */
    private array $wishes = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->resetSchema($this->em);

        $this->suggestions = $container->get(SuggestionRepository::class);
        $this->voting = $container->get(VotingService::class);
        $this->clock = new MockClock('2026-11-14 22:00:00');
        $this->player = new SpotifyPlayerSimulator($this->clock);

        $this->sync = new PlaybackSync(
            $this->player,
            $this->suggestions,
            $container->get(PartyRepository::class),
            $this->em,
            $this->clock,
            new LockFactory(new InMemoryStore()),
            new NullLogger(),
            new WishPlaylist($this->player, $this->em, new NullLogger()),
        );

        $now = $this->clock->now();
        $host = Fixtures::host($this->em, $now);
        $this->party = Fixtures::party($this->em, $host, $now, votesPerGuest: 10);

        foreach (range(1, 5) as $n) {
            $this->guests[$n] = Fixtures::guest($this->em, $this->party, $now, str_repeat((string) $n, 48), 'Gast '.$n);
        }

        // Fünf Wünsche mit eindeutiger Rangfolge: 5, 4, 3, 2, 1 Stimmen.
        $durations = [1 => 24_000, 2 => 20_000, 3 => 28_000, 4 => 20_000, 5 => 24_000];
        foreach ($durations as $n => $durationMs) {
            $track = Fixtures::track((string) $n, 'Wunsch '.$n, 'Band '.$n, $durationMs);
            $this->player->know($track);
            $this->wishes[$n] = $this->voting->suggest($this->guests[$n], $track);
        }

        $extra = [1 => [2, 3, 4, 5], 2 => [1, 3, 4], 3 => [1, 2], 4 => [1], 5 => []];
        foreach ($extra as $wish => $voters) {
            foreach ($voters as $voter) {
                $this->voting->vote($this->guests[$voter], $this->wishes[$wish]);
            }
        }
        $this->em->flush();
    }

    /** Der Normalfall: Dienst im Sekundentakt, Spotify antwortet ohne Verzug. */
    public function testTheWholeListPlaysInOrderAndNothingElseIsHeard(): void
    {
        $this->night(seconds: 180);

        $this->assertTheListWasPlayed();
    }

    /**
     * Der Fall vom Server: Zwischen zwei Cron-Läufen liegt eine Lücke, in der kein Durchgang
     * stattfindet. Trifft sie das Ende eines Titels, ist das Übernahmefenster verpasst.
     *
     * Vorher entschied dort Spotify, und ein fremder Titel lief drei Minuten. Jetzt liegt der
     * nächste Wunsch längst beim Player – es läuft der richtige Titel, nur ohne die Stimmen der
     * letzten Minuten.
     */
    public function testAGapBetweenCronRunsDoesNotLetSpotifyChooseTheNextTrack(): void
    {
        // Die Lücke liegt genau über dem Ende des ersten Titels – dort, wo sie wehtut.
        $end = (int) ($this->wishes[1]->getDurationMs() / 1_000);

        $this->night(seconds: 180, blindFrom: $end - 4, blindTo: $end + 3);

        $this->assertTheListWasPlayed();
    }

    /**
     * Spotify antwortet drei Sekunden alt: Der Player ist schon weiter, als die Büchse sieht.
     *
     * Damit ist das Übernahmefenster rechnerisch verpasst (die Büchse sieht „noch 3 Sekunden“,
     * wenn der Titel schon zu Ende ist) – und eine veraltete Antwort zeigt mitten im Lied den
     * vorherigen Titel. Beides darf die Liste nicht durcheinanderbringen.
     */
    public function testALaggingPlaybackEndpointNeitherCutsNorSkipsAWish(): void
    {
        $this->player->lagSeconds = 3;

        $this->night(seconds: 180);

        $this->assertTheListWasPlayed();
    }

    /** Und beides zugleich: verspätete Antworten und eine Lücke im Dienst. */
    public function testALaggingEndpointAndAGapTogetherStillPlayTheList(): void
    {
        $this->player->lagSeconds = 3;

        $this->night(seconds: 180, blindFrom: 40, blindTo: 50);

        $this->assertTheListWasPlayed();
    }

    /**
     * Und jetzt von allen Seiten: Die Lücke im Dienst wandert über den ersten Wechsel hinweg,
     * und Spotify antwortet dabei bis zu vier Sekunden alt.
     *
     * Jede dieser Lagen hat es an einem Abend wirklich gegeben – welche, weiss niemand. Genau
     * darum müssen sie alle gehen.
     */
    #[DataProvider('gapsAndLags')]
    public function testTheListPlaysWhereverTheGapFallsAndHoweverLateSpotifyAnswers(int $blindFrom, int $lagSeconds): void
    {
        $this->player->lagSeconds = $lagSeconds;

        $this->night(seconds: 180, blindFrom: $blindFrom, blindTo: $blindFrom + 8);

        $this->assertTheListWasPlayed();
    }

    /** @return \Generator<string, array{int, int}> */
    public static function gapsAndLags(): \Generator
    {
        foreach ([0, 2, 4] as $lagSeconds) {
            foreach (range(16, 28, 4) as $blindFrom) {
                yield sprintf('Lücke ab %ds, Antwort %ds alt', $blindFrom, $lagSeconds) => [$blindFrom, $lagSeconds];
            }
        }
    }

    /**
     * Derselbe Abend auf dem Gerät vom 15.11.2026, das sich seinen Zusammenhang aus einzelnen
     * Titeln nicht ersetzen lässt: Jedes „play“ mit uris wird quittiert und verworfen, und
     * gehen ihm die Titel aus, beginnt er den letzten wieder. So lief dort ein Wunsch dreimal
     * hintereinander und die Liste stand still.
     *
     * Über die eigene Playlist läuft derselbe Abend durch – ohne Rückfall, ohne Fehlstart. Das
     * ist der Grund für WishPlaylist.
     */
    public function testTheListPlaysOnAPlayerThatRejectsEverySingleTrackCommand(): void
    {
        $this->player->keepsItsOwnContext = true;

        $this->night(seconds: 180);

        // Der letzte Wunsch läuft bei diesem Player weiter von vorn, sobald nichts mehr offen
        // ist: Dann hat die Büchse nichts, womit sie ihn ersetzen könnte. Eine
        // Fallback-Playlist greift dort – die nimmt dieser Player an (siehe den Test darunter).
        $this->assertTheListWasPlayed(lastKeepsRunning: true);
        self::assertFalse($this->party->usesQueueFallback(), 'Kein Rückfall nötig.');
        self::assertSame(0, $this->party->getFailedStarts(), 'Und kein einziger Fehlstart.');
    }

    /**
     * Die Rangliste entscheidet im Moment des Wechsels: Eine Stimme, die während des laufenden
     * Titels eintrifft, zählt noch für den nächsten.
     */
    public function testAVoteDuringTheRunningTrackStillDecidesTheNextOne(): void
    {
        // Wunsch 1 läuft an.
        $this->night(seconds: 5);
        self::assertSame(SuggestionStatus::Playing, $this->wishes[1]->getStatus());

        // Der letzte der Liste zieht an allen vorbei, während Wunsch 1 noch läuft.
        foreach ([1, 2, 3, 4] as $voter) {
            $this->voting->vote($this->guests[$voter], $this->wishes[5]);
        }
        $this->em->flush();

        $this->night(seconds: 40);

        $runs = $this->player->heardRuns();
        self::assertSame($this->wishes[1]->getSpotifyUri(), $runs[0]['uri']);
        self::assertSame($this->wishes[5]->getSpotifyUri(), $runs[1]['uri'], 'Der Wechsel nimmt die neuen Stimmen mit.');
    }

    /**
     * Läuft die Liste leer, übernimmt die Fallback-Playlist – bevor Spotify sich selbst etwas
     * aussucht.
     */
    public function testTheFallbackPlaylistTakesOverWhenTheListRunsEmpty(): void
    {
        $this->party->setFallbackPlaylistUri('spotify:playlist:'.str_repeat('p', 22));
        $this->em->flush();

        $this->night(seconds: 180);

        $uris = array_column($this->player->heardRuns(), 'uri');
        self::assertNotContains(SpotifyPlayerSimulator::AUTOPLAY_URI, $uris, 'Spotify kam nie zum Zug.');
        self::assertSame(SpotifyPlayerSimulator::FALLBACK_URI, end($uris));
    }

    /**
     * Der Mitschnitt: alle fünf Wünsche, in der Reihenfolge der Rangliste, jeder ganz.
     *
     * „Ganz“ heisst: bis auf die letzten Sekunden, die das Übernahmefenster abschneidet
     * (TAKEOVER_MS plus der Takt des Dienstes). Fremde Titel dürfen überhaupt nicht vorkommen –
     * ausser nach dem letzten Wunsch, wo die Liste leer ist und ohne Fallback-Playlist
     * niemandem mehr etwas zusteht.
     */
    private function assertTheListWasPlayed(bool $lastKeepsRunning = false): void
    {
        $runs = $this->player->heardRuns();
        $wishRuns = [];
        foreach ($runs as $i => $run) {
            if (SpotifyPlayerSimulator::AUTOPLAY_URI === $run['uri']) {
                self::assertSame(
                    \count($runs) - 1,
                    $i,
                    sprintf('Spotify hat sich mitten im Abend etwas ausgesucht: %s', $this->mixtape($runs)),
                );

                continue;
            }
            $wishRuns[] = $run;
        }

        self::assertSame(
            array_values(array_map(static fn (Suggestion $w): string => $w->getSpotifyUri(), $this->wishes)),
            array_column($wishRuns, 'uri'),
            sprintf('Reihenfolge: %s', $this->mixtape($runs)),
        );

        foreach ($wishRuns as $i => $run) {
            $full = (int) ($this->wishes[$i + 1]->getDurationMs() / 1_000);
            $cut = (int) (PlaybackSync::TAKEOVER_MS / 1_000) + self::TICK_SECONDS + 1;
            self::assertGreaterThanOrEqual(
                $full - $cut,
                $run['seconds'],
                sprintf('Zu kurz gelaufen: %s', $this->mixtape($runs)),
            );
        }

        foreach ($this->wishes as $n => $wish) {
            $last = $n === array_key_last($this->wishes);
            self::assertSame(
                $lastKeepsRunning && $last ? SuggestionStatus::Playing : SuggestionStatus::Played,
                $wish->getStatus(),
                sprintf('Wunsch %d', $n),
            );
        }
    }

    /**
     * Lässt den Abend laufen: jede Sekunde ein Durchgang des Dienstes, dann eine Sekunde Musik.
     *
     * Zwischen $blindFrom und $blindTo (Sekunden seit dem Start) findet kein Durchgang statt –
     * so sieht die Lücke zwischen zwei Cron-Läufen aus.
     */
    private function night(int $seconds, int $blindFrom = -1, int $blindTo = -1): void
    {
        for ($second = 0; $second < $seconds; $second += self::TICK_SECONDS) {
            $blind = $second >= $blindFrom && $second < $blindTo;
            if (!$blind) {
                $this->sync->syncIfDue($this->party);
            }

            for ($i = 0; $i < self::TICK_SECONDS; ++$i) {
                $this->player->tick();
            }
            $this->clock->sleep(self::TICK_SECONDS);
        }
    }

    /** @param array<int, array{uri: string, seconds: int}> $runs */
    private function mixtape(array $runs): string
    {
        $titles = [];
        foreach ($runs as $run) {
            $titles[] = sprintf('%s (%ds)', $this->titleOf($run['uri']), $run['seconds']);
        }

        return implode(' → ', $titles);
    }

    private function titleOf(string $uri): string
    {
        foreach ($this->wishes as $wish) {
            if ($wish->getSpotifyUri() === $uri) {
                return $wish->getTitle();
            }
        }

        return SpotifyPlayerSimulator::AUTOPLAY_URI === $uri ? 'AUTOPLAY' : 'Fallback';
    }
}
