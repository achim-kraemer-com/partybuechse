<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Party;
use App\Entity\Suggestion;
use App\Entity\SuggestionStatus;
use App\Repository\PartyRepository;
use App\Repository\SuggestionRepository;
use App\Service\PlaybackSync;
use App\Service\VotingService;
use App\Service\WishPlaylist;
use App\Spotify\PlaybackState;
use App\Spotify\SpotifyApiException;
use App\Spotify\TrackInfo;
use App\Tests\Support\FakeSpotifyApi;
use App\Tests\Support\Fixtures;
use App\Tests\Support\SchemaTrait;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Der DJ-Modus: Die Partybüchse startet jeden Titel selbst und reiht nichts bei Spotify ein.
 */
final class PlaybackSyncTest extends KernelTestCase
{
    use SchemaTrait;

    private EntityManagerInterface $em;
    private FakeSpotifyApi $spotify;
    private MockClock $clock;
    private PlaybackSync $sync;
    private SuggestionRepository $suggestions;
    private PartyRepository $parties;
    private VotingService $voting;
    private Party $party;
    private Suggestion $top;
    private Suggestion $second;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->resetSchema($this->em);

        $this->suggestions = $container->get(SuggestionRepository::class);
        $this->parties = $container->get(PartyRepository::class);
        $this->voting = $container->get(VotingService::class);
        $this->spotify = new FakeSpotifyApi();
        $this->clock = new MockClock('2026-11-10 21:00:00');

        $this->sync = new PlaybackSync(
            $this->spotify,
            $this->suggestions,
            $this->parties,
            $this->em,
            $this->clock,
            new LockFactory(new InMemoryStore()),
            new NullLogger(),
            new WishPlaylist($this->spotify, $this->em, new NullLogger()),
        );

        $now = $this->clock->now();
        $host = Fixtures::host($this->em, $now);
        $this->party = Fixtures::party($this->em, $host, $now);
        $anna = Fixtures::guest($this->em, $this->party, $now, str_repeat('a', 48), 'Anna');
        $ben = Fixtures::guest($this->em, $this->party, $now, str_repeat('b', 48), 'Ben');

        $this->top = $this->voting->suggest($anna, Fixtures::track('1', 'Top Wish'));
        $this->voting->vote($ben, $this->top);
        $this->second = $this->voting->suggest($ben, Fixtures::track('2', 'Second Wish'));
    }

    public function testNoActiveDeviceIsReportedAndNothingIsStarted(): void
    {
        $this->spotify->noActiveDevice = true;

        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_NO_DEVICE, $result->status);
        self::assertSame(Party::SYNC_NO_DEVICE, $this->party->getSyncStatus());
        self::assertNull($this->party->getNowPlaying());
        self::assertNotContains('play', $this->spotify->callNames());
        self::assertSame(SuggestionStatus::Open, $this->top->getStatus());
    }

    /**
     * Ein Spotify-Konto hat einen Player, also steuert ihn genau eine Party: die zuletzt
     * gestartete. Liefen zwei, buchten beide den laufenden Titel als ihren eigenen und beide
     * schickten ihre Wünsche an denselben Player.
     */
    public function testOnlyTheNewestActivePartyOfAHostSteersSpotify(): void
    {
        $newer = Fixtures::party(
            $this->em,
            $this->party->getHost(),
            $this->clock->now()->modify('+1 minute'),
            code: 'TEST2',
            name: 'Die neue Party',
        );
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 185_000, isPlaying: true);

        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_STANDBY, $result->status);
        self::assertStringContainsString('Die neue Party', (string) $result->message);
        self::assertNull($this->party->getNowPlaying());
        self::assertSame(SuggestionStatus::Open, $this->top->getStatus());
        self::assertSame([], $this->spotify->calls, 'Eine Nebenparty darf Spotify nicht einmal lesen.');

        // Die zuletzt gestartete steuert.
        self::assertSame(Party::SYNC_OK, $this->sync->sync($newer)->status);
    }

    public function testNothingHappensWhileTheCurrentTrackHasPlentyOfTimeLeft(): void
    {
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 10_000, isPlaying: true);

        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_OK, $result->status);
        self::assertSame([], $result->actions);
        self::assertSame('Host Song', $this->party->getNowPlaying()['track']['title']);
        self::assertSame(SuggestionStatus::Open, $this->top->getStatus());
        self::assertNotContains('play', $this->spotify->callNames());
    }

    /**
     * Der Kern des DJ-Modus: Kurz vor dem Ende startet die Büchse den Top-Wunsch selbst. Nichts
     * wandert in Spotifys Warteschlange, also kann sich auch nichts dazwischenschieben.
     */
    public function testTopWishIsStartedShortlyBeforeTheTrackEnds(): void
    {
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 198_000, isPlaying: true);

        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_OK, $result->status);
        $this->assertPlaylistStarted($this->top, $this->second);
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus());
        self::assertEquals($this->clock->now(), $this->top->getStartedAt());
        self::assertSame(SuggestionStatus::Open, $this->second->getStatus(), 'Der Nachfolger bleibt in der Liste.');
        self::assertStringContainsString('Top Wish', (string) $result->message);
    }

    /**
     * Das Netz unter dem Übernahmefenster: Jeder Start gibt dem Player die nächsten Wünsche
     * gleich mit. Spotify spielt sie in dieser Reihenfolge – wird das Fenster am Ende des
     * ersten verpasst, läuft deshalb kein fremder Titel an, sondern der nächste der Liste.
     */
    public function testEveryStartHandsThePlayerTheFollowingWishesAsWell(): void
    {
        $third = $this->voting->suggest(
            Fixtures::guest($this->em, $this->party, $this->clock->now(), str_repeat('e', 48), 'Emil'),
            Fixtures::track('3', 'Third Wish'),
        );
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());

        $this->sync->sync($this->party);

        $play = array_values(array_filter($this->spotify->calls, static fn (array $c): bool => 'play' === $c[0]));
        self::assertCount(1, $play);
        $this->assertPlaylistStarted($this->top, $this->second, $third);
        self::assertCount(PlaybackSync::PRELOAD, $this->spotify->playlistTracks);
    }

    /**
     * Verpasst die Büchse das Fenster, läuft der mitgegebene Nachfolger von selbst an. Dann
     * gehört er ab sofort als der laufende gebucht – und nicht neu gestartet.
     */
    public function testThePreloadedWishThatStartsOnItsOwnBecomesTheRunningOne(): void
    {
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);
        $startCalls = \count($this->spotify->calls);

        // Der Top-Wunsch läuft an.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 1_000, isPlaying: true);
        $this->sync->sync($this->party);

        // Niemand war da, als er endete: Spotify spielt den Nachfolger aus unserem Start.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->second->toTrackInfo(), progressMs: 2_000, isPlaying: true);
        $result = $this->sync->sync($this->party);

        self::assertSame(SuggestionStatus::Played, $this->top->getStatus());
        self::assertSame(SuggestionStatus::Playing, $this->second->getStatus(), 'Ohne Abwarten: der kommt von unserer Liste.');
        self::assertNotNull($this->second->getConfirmedAt());
        self::assertStringContainsString('Läuft: Second Wish', (string) $result->message);
        self::assertSame($startCalls + 2, \count($this->spotify->calls), 'Nur gelesen, nichts neu gestartet.');
    }

    /** Die Rangliste entscheidet im Moment des Wechsels, nicht Minuten vorher. */
    public function testTheRankingDecidesAtTheMomentOfTheSwitch(): void
    {
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 10_000, isPlaying: true);
        $this->sync->sync($this->party);
        self::assertNotContains('play', $this->spotify->callNames(), 'Noch ist nichts entschieden.');

        // Kurz vor dem Wechsel zieht ein anderer Wunsch vorbei.
        $clara = Fixtures::guest($this->em, $this->party, $this->clock->now(), str_repeat('c', 48), 'Clara');
        $this->voting->vote($clara, $this->second);
        $this->voting->vote(
            Fixtures::guest($this->em, $this->party, $this->clock->now(), str_repeat('d', 48), 'Dennis'),
            $this->second,
        );

        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 199_000, isPlaying: true);
        $this->sync->sync($this->party);

        $this->assertPlaylistStarted($this->second, $this->top);
        self::assertSame(SuggestionStatus::Playing, $this->second->getStatus());
        self::assertSame(SuggestionStatus::Open, $this->top->getStatus(), 'Der überholte Wunsch bleibt in der Liste – als Nachfolger.');
    }

    public function testIdlePlayerStartsTheTopWishImmediately(): void
    {
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());

        $this->sync->sync($this->party);

        $this->assertPlaylistStarted($this->top, $this->second);
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus());
    }

    public function testPausedPlayerIsLeftAlone(): void
    {
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 60_000, isPlaying: false);

        $this->sync->sync($this->party);

        self::assertNotContains('play', $this->spotify->callNames());
        self::assertSame(SuggestionStatus::Open, $this->top->getStatus());
    }

    /**
     * Der Stand vom 14.11.2026, 16:02 Uhr: „Pennywise – LORDY, 0 von 150 Sekunden, spielt:
     * nein“. Der Player hatte den Titel aus unserem „play“ übernommen und war am Anfang stehen
     * geblieben – geladen, aber nicht angelaufen. Weil kein Wunsch mehr offen war, tat die
     * Büchse nichts, und die Party stand still.
     *
     * Ein „play“ ohne Titel heisst „weiterspielen“; dass dieses Gerät darauf anspringt, stand
     * im selben Log.
     */
    public function testAWishThatStandsLoadedAndPausedIsToldToPlayOn(): void
    {
        $this->top->markPlaying($this->clock->now());
        $this->em->flush();
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 0, isPlaying: false);

        $result = $this->sync->sync($this->party);

        self::assertContains(['play', [], null], $this->spotify->calls, '„play“ ohne Titel: weiterspielen.');
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus());
        self::assertSame(SuggestionStatus::Open, $this->second->getStatus(), 'Und nicht den nächsten anbrechen.');
        self::assertStringContainsString('Weitergespielt', (string) $result->message);
    }

    /** Springt der Player auch darauf nicht an, kehrt Ruhe ein – statt alle zehn Sekunden zu rufen. */
    public function testAPlayerThatNeverPlaysOnIsLeftAlone(): void
    {
        $this->top->markPlaying($this->clock->now());
        $this->em->flush();
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 0, isPlaying: false);

        $result = null;
        for ($attempt = 0; $attempt <= PlaybackSync::MAX_START_ATTEMPTS; ++$attempt) {
            $this->clock->sleep(PlaybackSync::MAX_INTERVAL_SECONDS);
            $result = $this->sync->syncIfDue($this->party);
        }

        self::assertTrue($this->party->isSpotifyQuiet($this->clock->now()));
        self::assertStringContainsString('spielt nicht weiter', (string) $result?->message);
        self::assertSame(
            PlaybackSync::MAX_START_ATTEMPTS,
            \count(array_filter($this->spotify->calls, static fn (array $c): bool => 'play' === $c[0])),
            'Drei Anstösse, dann Ruhe.',
        );
    }

    /** Mitten im Titel angehalten ist die Sache des Hosts – da mischt sich die Büchse nicht ein. */
    public function testAWishThePlayerPausedInTheMiddleIsLeftPaused(): void
    {
        $this->top->markPlaying($this->clock->now());
        $this->em->flush();
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 60_000, isPlaying: false);

        $this->sync->sync($this->party);

        self::assertNotContains('play', $this->spotify->callNames());
    }

    /** Die Playlist wird einmal angelegt und danach nur noch neu beschrieben. */
    public function testTheWishPlaylistIsCreatedOnceAndRewrittenOnEveryStart(): void
    {
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);

        self::assertSame('playlist-1', $this->party->getHost()->getWishPlaylistId());
        $this->assertPlaylistStarted($this->top, $this->second);

        // Der nächste Wechsel: dieselbe Playlist, neuer Inhalt.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 199_000, isPlaying: true);
        $this->sync->sync($this->party);

        self::assertSame([$this->second->getSpotifyUri()], $this->spotify->playlistTracks);
        self::assertSame(
            1,
            \count(array_filter($this->spotify->callNames(), static fn (string $n): bool => 'createPlaylist' === $n)),
            'Nur eine Playlist pro Konto.',
        );
    }

    /**
     * Fehlt dem Token „playlist-modify-private“, gibt Spotify die Playlist nicht her. Dann
     * bleibt es beim alten Weg – und die Büchse läuft nicht bei jedem Durchgang dagegen.
     */
    public function testWithoutThePermissionTheOldWayIsUsedAndRemembered(): void
    {
        $this->spotify->failPlaylist = new SpotifyApiException('Insufficient client scope', 403);
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());

        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_OK, $result->status);
        self::assertContains(
            ['play', [$this->top->getSpotifyUri(), $this->second->getSpotifyUri()], null],
            $this->spotify->calls,
            'Der alte Weg: einzelne Titel.',
        );
        self::assertTrue($this->party->getHost()->isWishPlaylistRefused());

        // Und beim nächsten Mal wird es nicht noch einmal versucht.
        $before = \count(array_filter($this->spotify->callNames(), static fn (string $n): bool => 'createPlaylist' === $n));
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 199_000, isPlaying: true);
        $this->sync->sync($this->party);

        self::assertSame(
            $before,
            \count(array_filter($this->spotify->callNames(), static fn (string $n): bool => 'createPlaylist' === $n)),
        );
    }

    /**
     * Eine Drosselung ist keine Absage: Sonst liefe die Party den Rest des Abends über die
     * Krücke, obwohl die Playlist längst wieder ginge.
     */
    public function testAThrottledPlaylistIsTriedAgainNextTime(): void
    {
        $this->spotify->failPlaylist = new SpotifyApiException('Too many requests', 429, null, null, 1);
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());

        $this->sync->sync($this->party);

        self::assertFalse($this->party->getHost()->isWishPlaylistRefused(), 'Nicht aufgegeben.');
        self::assertContains(
            ['play', [$this->top->getSpotifyUri(), $this->second->getSpotifyUri()], null],
            $this->spotify->calls,
            'Diesmal eben einzeln.',
        );
    }

    /** Hat der Host die Playlist gelöscht, legt die Büchse eine neue an. */
    public function testADeletedPlaylistIsCreatedAgain(): void
    {
        $this->party->getHost()->setWishPlaylistId('weg');
        $this->em->flush();
        $this->spotify->failPlaylist = new SpotifyApiException('Not found', 404);
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());

        $this->sync->sync($this->party);

        self::assertNull($this->party->getHost()->getWishPlaylistId(), 'Vergessen.');
        self::assertFalse($this->party->getHost()->isWishPlaylistRefused(), 'Aber nicht aufgegeben.');
    }

    /** Der laufende Wunsch bleibt laufen; erst wenn er zweimal nicht mehr läuft, ist er durch. */
    public function testTheRunningWishIsSettledWhenThePlayerHasMovedOn(): void
    {
        $this->top->markPlaying($this->clock->now());
        $this->em->flush();

        // Läuft noch: nichts passiert.
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 5_000, isPlaying: true);
        $this->sync->sync($this->party);
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus());
        self::assertSame('Anna', $this->party->getNowPlaying()['wishedBy']);
        self::assertNotContains('play', $this->spotify->callNames());

        // Jetzt läuft etwas Fremdes – ein einziger Blick darauf entscheidet noch nichts.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 1_000, isPlaying: true);
        $this->sync->sync($this->party);
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus(), 'Erst der zweite Blick zählt.');
        self::assertNotContains('play', $this->spotify->callNames());

        // Beim zweiten Mal ist er durch.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $result = $this->sync->sync($this->party);

        self::assertSame(SuggestionStatus::Played, $this->top->getStatus());
        self::assertStringContainsString('Gelaufen', (string) $result->message);
    }

    /**
     * Der Fehler, der die Lieder wechseln liess, obwohl keiner wechselte: GET /me/player
     * antwortet nicht immer aus derselben Quelle und meldet gern noch den vorherigen Titel.
     * Ein einziger solcher Blick hakte den laufenden Wunsch ab und startete mitten im Lied den
     * nächsten – und mit dem ging es genauso weiter.
     */
    public function testASingleStaleAnswerFromSpotifyDoesNotEndTheRunningWish(): void
    {
        $this->top->markPlaying($this->clock->now());
        $this->top->confirm($this->clock->now());
        $this->em->flush();

        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 30_000, isPlaying: true);
        $this->sync->sync($this->party);

        // Ein Blick in die Vergangenheit: Spotify meldet noch den Titel von vorher.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 150_000, isPlaying: true);
        $this->sync->sync($this->party);

        // Und schon ist unser Titel wieder da, wo er war.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 34_000, isPlaying: true);
        $this->sync->sync($this->party);

        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus(), 'Der laufende Wunsch läuft.');
        self::assertSame(SuggestionStatus::Open, $this->second->getStatus(), 'Und nichts wurde angebrochen.');
        self::assertNotContains('play', $this->spotify->callNames());
    }

    /**
     * Hat Spotify nach unserem Titel doch selbst entschieden – Autoplay, ein vom Host
     * eingereihter Titel, ein Sprung im Player –, dann sass die Büchse das aus: play() griff
     * erst wieder drei Sekunden vor dem Ende dieses Titels ein. Drei Minuten lang lief damit,
     * was sich niemand gewünscht hatte, und beim nächsten verpassten Fenster wieder.
     */
    public function testWhenSpotifyPicksTheNextTrackThePlayerIsTakenBackAtOnce(): void
    {
        $this->top->markPlaying($this->clock->now());
        $this->top->confirm($this->clock->now());
        $this->em->flush();

        // Mitten im Titel: Hier gibt es nichts zu entscheiden.
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 30_000, isPlaying: true);
        $this->sync->sync($this->party);
        self::assertNotContains('play', $this->spotify->callNames());

        // Und dann war beim Ende niemand da – kein Durchgang im Übernahmefenster, etwa weil
        // zwischen zwei Cron-Läufen eine Lücke lag. Spotify hat sich selbst etwas ausgesucht,
        // ganz am Anfang, also noch fast drei Minuten lang.
        foreach ([1, 2] as $look) {
            $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
            $this->spotify->state = $this->playing(Fixtures::track('x', 'Autoplay'), progressMs: 2_000 * $look, isPlaying: true);
            $result = $this->sync->sync($this->party);
        }

        self::assertSame(SuggestionStatus::Played, $this->top->getStatus());
        self::assertSame(SuggestionStatus::Playing, $this->second->getStatus());
        $this->assertPlaylistStarted($this->second);
        self::assertStringContainsString('Zurückgeholt', (string) $result->message);
    }

    /**
     * Der Fall, den du gehört hast: derselbe Wunsch zweimal. Geht dem Player der Zusammenhang
     * aus, hört er nicht auf, sondern beginnt den letzten Titel wieder – am 14.11.2026 lief so
     * einer dreimal hintereinander, sechs Minuten am Stück. Niemand hat ihn zweimal gewünscht.
     */
    public function testAWishThatStartsOverFromTheTopIsNotPlayedTwice(): void
    {
        $this->top->markPlaying($this->clock->now());
        $this->top->confirm($this->clock->now());
        $this->em->flush();

        // Er läuft aus, und die Büchse hakt ihn ab.
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 199_000, isPlaying: true);
        $this->sync->sync($this->party);
        self::assertSame(SuggestionStatus::Playing, $this->second->getStatus(), 'Der nächste ist gestartet.');

        // Der Player beginnt trotzdem den alten wieder, statt den neuen zu spielen.
        foreach ([1, 2] as $look) {
            $this->clock->sleep(PlaybackSync::STARTUP_SECONDS);
            $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 1_000 * $look, isPlaying: true);
            $result = $this->sync->sync($this->party);
        }

        self::assertStringContainsString('Noch einmal von vorn', (string) $result->message);
        self::assertStringContainsString('Zurückgeholt', (string) $result->message);
    }

    /**
     * Die Gegenprobe: Was der Host selbst angestellt hat, läuft aus. Die Büchse holt den Player
     * nur zurück, wenn Spotify nach IHREM Titel weitergemacht hat.
     */
    public function testTheHostsOwnTrackPlaysOutEvenWithWishesWaiting(): void
    {
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 20_000, isPlaying: true);
        $this->sync->sync($this->party);

        $this->clock->sleep(PlaybackSync::MAX_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 30_000, isPlaying: true);
        $this->sync->sync($this->party);

        self::assertNotContains('play', $this->spotify->callNames());
        self::assertSame(SuggestionStatus::Open, $this->top->getStatus());
    }

    /** Zwei Wünsche hintereinander: Am Ende des einen startet die Büchse den nächsten. */
    public function testOneWishFollowsTheOther(): void
    {
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 199_000, isPlaying: true);
        $this->top->markPlaying($this->clock->now());
        $this->em->flush();

        $result = $this->sync->sync($this->party);

        $this->assertPlaylistStarted($this->second);
        self::assertSame(SuggestionStatus::Played, $this->top->getStatus(), 'Der Vorgänger ist abgehakt.');
        self::assertSame(SuggestionStatus::Playing, $this->second->getStatus());
        self::assertStringContainsString('Second Wish', (string) $result->message);
    }

    public function testWishStartedManuallyByTheHostBecomesTheRunningTrack(): void
    {
        $this->spotify->state = $this->playing($this->second->toTrackInfo(), progressMs: 5_000, isPlaying: true);

        $this->sync->sync($this->party);

        self::assertSame(SuggestionStatus::Playing, $this->second->getStatus());
        self::assertSame(SuggestionStatus::Open, $this->top->getStatus());
        self::assertSame('Ben', $this->party->getNowPlaying()['wishedBy']);
        self::assertNotContains('play', $this->spotify->callNames(), 'Läuft schon, nicht neu starten.');
    }

    /** Lehnt Spotify den Start ab, gehört der Wunsch zurück in die Rangliste. */
    public function testARefusedStartPutsTheWishBackIntoTheRanking(): void
    {
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->spotify->failPlayback = true;

        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_ERROR, $result->status);
        self::assertSame(SuggestionStatus::Open, $this->top->getStatus());
        self::assertNull($this->top->getStartedAt());
    }

    public function testFallbackPlaylistStartsWhenIdleAndNothingIsWished(): void
    {
        $this->top->markPlayed($this->clock->now());
        $this->second->markPlayed($this->clock->now());
        $this->party->setFallbackPlaylistUri('spotify:playlist:'.str_repeat('p', 22));
        $this->em->flush();

        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());

        $result = $this->sync->sync($this->party);

        self::assertContains(['play', [], 'spotify:playlist:'.str_repeat('p', 22)], $this->spotify->calls);
        self::assertStringContainsString('Fallback', (string) $result->message);
    }

    /**
     * Am Ende des letzten Wunsches übernimmt die Fallback-Playlist – sonst sucht sich Spotify
     * mit Autoplay selbst aus, was danach läuft.
     */
    public function testFallbackPlaylistTakesOverAtTheEndOfTheLastWish(): void
    {
        $this->second->markPlayed($this->clock->now());
        $this->top->markPlaying($this->clock->now());
        $this->party->setFallbackPlaylistUri('spotify:playlist:'.str_repeat('p', 22));
        $this->em->flush();

        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 199_000, isPlaying: true);
        $result = $this->sync->sync($this->party);

        self::assertContains(['play', [], 'spotify:playlist:'.str_repeat('p', 22)], $this->spotify->calls);
        self::assertSame(SuggestionStatus::Played, $this->top->getStatus());
        self::assertStringContainsString('Fallback', (string) $result->message);
    }

    /** Die eigene Musik des Hosts fasst die Büchse dabei nicht an. */
    public function testWithoutWishesTheHostsOwnTrackIsNotInterrupted(): void
    {
        $this->top->markPlayed($this->clock->now());
        $this->second->markPlayed($this->clock->now());
        $this->party->setFallbackPlaylistUri('spotify:playlist:'.str_repeat('p', 22));
        $this->em->flush();

        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 199_000, isPlaying: true);
        $this->sync->sync($this->party);

        self::assertNotContains('play', $this->spotify->callNames());
    }

    /** „Weiter“ in der Host-Ansicht startet selbst den nächsten Wunsch, statt Spotify zu fragen. */
    public function testSkipStartsTheNextWishInsteadOfLettingSpotifyChoose(): void
    {
        $this->top->markPlaying($this->clock->now());
        $this->em->flush();
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 20_000, isPlaying: true);

        $result = $this->sync->skipCurrent($this->party);

        self::assertSame(Party::SYNC_OK, $result->status);
        self::assertSame(SuggestionStatus::Played, $this->top->getStatus());
        self::assertSame(SuggestionStatus::Playing, $this->second->getStatus());
        $this->assertPlaylistStarted($this->second);
        self::assertNotContains('next', $this->spotify->callNames());
    }

    /** Ohne offenen Wunsch gehört der Player dem Host: dann wirklich nur weiterspringen. */
    public function testSkipWithoutAnyWishLeftJustSkipsInSpotify(): void
    {
        $this->top->markPlayed($this->clock->now());
        $this->second->markPlayed($this->clock->now());
        $this->em->flush();
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 20_000, isPlaying: true);

        $result = $this->sync->skipCurrent($this->party);

        self::assertSame(Party::SYNC_OK, $result->status);
        self::assertContains(['next'], $this->spotify->calls);
    }

    /**
     * Der Fehler vom 11.11.2026: In vier Sekunden war die Wunschliste leer und zu hören war
     * nichts. Spotify quittiert den Start sofort, meldet über GET /me/player aber noch den
     * vorherigen Titel – der nächste Durchgang hielt den Wunsch deshalb für durchgelaufen,
     * hakte ihn ab und startete den nächsten, und so weiter bis zum Ende der Liste.
     */
    public function testAStartedWishIsLeftAloneUntilThePlayerShowsIt(): void
    {
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus());

        // Spotify meldet weiter nichts: Anlauffenster, also abwarten.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_OK, $result->status);
        self::assertSame([], $result->actions, 'Nichts abhaken, solange der Start noch unterwegs ist.');
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus());
        self::assertSame(SuggestionStatus::Open, $this->second->getStatus(), 'Der nächste Wunsch bleibt liegen.');
        self::assertSame(1, \count(array_filter($this->spotify->callNames(), static fn (string $n): bool => 'play' === $n)));

        // Jetzt läuft er wirklich, und danach ist er auch wirklich durch.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 2_000, isPlaying: true);
        $this->sync->sync($this->party);
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus());
        self::assertNotNull($this->top->getConfirmedAt());

        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 1_000, isPlaying: true);
        $this->sync->sync($this->party);
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $result = $this->sync->sync($this->party);

        self::assertSame(SuggestionStatus::Played, $this->top->getStatus());
        self::assertStringContainsString('Gelaufen', (string) $result->message);
    }

    /**
     * Spotify nimmt den Start an und überspringt unseren Titel – meistens, weil er im Land des
     * Kontos nicht verfügbar ist. Dann läuft schon der mitgegebene Nachfolger, und das ist
     * keine Störung: Vorher zählte dieser Fall als „Start nicht angekommen“, und nach drei
     * davon legte sich die Büchse fünf Minuten schlafen, während die Musik lief.
     */
    public function testATrackSpotifySkipsIsSettledInsteadOfCountingAsAFailedStart(): void
    {
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus());

        // Der Player meldet nicht den gestarteten Titel, sondern den Nachfolger daraus.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->second->toTrackInfo(), progressMs: 1_000, isPlaying: true);
        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_OK, $result->status);
        self::assertSame(SuggestionStatus::Played, $this->top->getStatus(), 'Seine Chance hatte er.');
        self::assertSame(SuggestionStatus::Playing, $this->second->getStatus());
        self::assertSame(0, $this->party->getFailedStarts());
        self::assertFalse($this->party->isSpotifyQuiet($this->clock->now()));
        self::assertStringContainsString('übersprungen', (string) $result->message);
    }

    /**
     * Spotify quittiert den Start, spielt aber nichts (schlafendes Gerät). Dann gehört der Wunsch
     * zurück in die Rangliste – und nicht die ganze Liste durchgereicht.
     */
    public function testAStartThatNeverArrivesDoesNotDrainTheList(): void
    {
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);
        self::assertSame(SuggestionStatus::Playing, $this->top->getStatus());

        $this->clock->sleep(PlaybackSync::STARTUP_SECONDS);
        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_ERROR, $result->status);
        self::assertStringContainsString('nicht gestartet', (string) $result->message);
        self::assertSame(SuggestionStatus::Open, $this->top->getStatus(), 'Zurück in die Rangliste.');
        self::assertNull($this->top->getStartedAt());
        self::assertSame(SuggestionStatus::Open, $this->second->getStatus(), 'Der nächste Wunsch wird nicht verheizt.');
        self::assertSame(1, \count(array_filter($this->spotify->callNames(), static fn (string $n): bool => 'play' === $n)));
    }

    /**
     * Host-Seite, Display, jedes Gast-Handy und der Hintergrunddienst pollen unabhängig: Mehrere
     * Anfragen passieren die Intervall-Prüfung gleichzeitig und stehen dann hintereinander am
     * Lock. Die zweite Prüfung im Lock verhindert, dass sie alle einen Durchgang laufen.
     */
    public function testAPollThatWasOvertakenAtTheLockDoesNotRunASecondTime(): void
    {
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 10_000, isPlaying: true);

        // Ein anderer Poll war schneller: In der Datenbank steht der frische Zeitstempel, dieses
        // Party-Objekt im Speicher kennt ihn noch nicht.
        $this->em->getConnection()->executeStatement(
            'UPDATE party SET last_sync_at = ? WHERE id = ?',
            [$this->clock->now()->format('Y-m-d H:i:s'), $this->party->getId()],
        );

        self::assertNull($this->sync->syncIfDue($this->party));
        self::assertSame([], $this->spotify->calls, 'Kein zweiter Durchgang, also auch kein Spotify-Aufruf.');
    }

    /**
     * Die Nacht zum 12.11.2026: 18 402 × „Too many requests“ im Log, eine Zeile pro Sekunde.
     * Ein Wunsch, den der Player nicht annahm, wurde alle zehn Sekunden neu gestartet, bis
     * Spotify das Kontingent der App sperrte. Nach drei Versuchen ist deshalb Ruhe.
     */
    public function testAfterThreeRefusedStartsThePartyLeavesSpotifyAlone(): void
    {
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());

        for ($attempt = 1; $attempt <= PlaybackSync::MAX_START_ATTEMPTS; ++$attempt) {
            $this->sync->sync($this->party);                       // startet
            $this->clock->sleep(PlaybackSync::STARTUP_SECONDS);
            $result = $this->sync->sync($this->party);             // kommt nicht an
            self::assertSame(Party::SYNC_ERROR, $result->status);
        }

        self::assertTrue($this->party->isSpotifyQuiet($this->clock->now()), 'Jetzt ist Ruhe.');
        self::assertStringContainsString('wartet', (string) $this->party->getSyncMessage());

        $before = \count($this->spotify->calls);
        $this->clock->sleep(PlaybackSync::IDLE_INTERVAL_SECONDS);
        self::assertNull($this->sync->syncIfDue($this->party), 'Kein Durchgang während der Pause.');
        self::assertSame($before, \count($this->spotify->calls), 'Und kein einziger Aufruf bei Spotify.');

        // Nach der Pause darf sie es wieder versuchen.
        $this->clock->sleep(PlaybackSync::TROUBLE_PAUSE_SECONDS);
        self::assertNotNull($this->sync->syncIfDue($this->party));
    }

    /**
     * Der Fall vom 14.11.2026: Auf dem Gerät des Hosts liess sich ein Zusammenhang aus
     * einzelnen Titeln nicht durch einen neuen ersetzen. „play“ mit uris wurde mit 204
     * quittiert und verworfen – neun von neun Mal, während es aus einer Playlist heraus jedes
     * Mal wirkte. Auch eine ausdrückliche Geräteübergabe half nicht. Angekommen ist das
     * Einreihen, das seine Daten in der Query trägt.
     *
     * Nach einem verworfenen Start geht die Büchse deshalb den anderen Weg: einreihen und
     * hineinspringen. Genau ein Titel, und sofort hinein – liegen bleibt nichts.
     */
    public function testAfterARejectedStartTheWishIsQueuedAndSkippedInto(): void
    {
        $this->withoutPlaylist();
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);
        self::assertNotContains('queue', $this->spotify->callNames(), 'Der erste Versuch geht über play.');

        // Der Start kommt nicht an.
        $this->clock->sleep(PlaybackSync::STARTUP_SECONDS);
        $this->sync->sync($this->party);
        self::assertSame(1, $this->party->getFailedStarts());

        self::assertTrue($this->party->usesQueueFallback(), 'Und das bleibt vermerkt.');

        // Der nächste Versuch nimmt den anderen Weg.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->sync->sync($this->party);

        $names = $this->spotify->callNames();
        $queueAt = array_search('queue', $names, true);
        self::assertNotFalse($queueAt, 'Der Wunsch wird eingereiht.');
        self::assertSame(['queue', $this->top->getSpotifyUri()], $this->spotify->calls[$queueAt]);
        self::assertSame('next', $names[$queueAt + 1], 'Und sofort hineingesprungen.');
        self::assertSame(
            1,
            \count(array_filter($names, static fn (string $n): bool => 'play' === $n)),
            'Und kein zweites play, das wieder verworfen würde.',
        );
    }

    /**
     * Das falsche Lied vom 15.11.2026: Die Warteschlange des Kontos ist eine Reihe. Lag dort
     * noch etwas, lief das nach dem Sprung – nicht der eingereihte Wunsch. Also nachsehen, an
     * welcher Stelle er gelandet ist, und so weit springen.
     */
    public function testTheJumpGoesPastWhatWasAlreadyWaitingInTheQueue(): void
    {
        $this->withoutPlaylist();
        // Ein fremder Titel liegt schon in der Warteschlange, dahinter landet unser Wunsch.
        $this->spotify->queue = [Fixtures::track('x', 'Fremd')];
        $this->spotify->tracks[$this->top->getSpotifyUri()] = $this->top->toTrackInfo();

        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);
        $this->clock->sleep(PlaybackSync::STARTUP_SECONDS);
        $this->sync->sync($this->party);
        self::assertTrue($this->party->usesQueueFallback());

        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->sync->sync($this->party);

        $names = $this->spotify->callNames();
        $queueAt = array_search('queue', $names, true);
        self::assertNotFalse($queueAt);
        self::assertSame(
            2,
            \count(array_filter(\array_slice($names, $queueAt), static fn (string $n): bool => 'next' === $n)),
            'Zweimal springen: über den fremden Titel hinweg auf den Wunsch.',
        );
    }

    /**
     * Und darauf muss die Büchse nicht acht Sekunden warten: Spielt der Player den Wunsch
     * wieder von vorn, den sie eben abgehakt hat, ist der Startbefehl verworfen. Gleich nach
     * einer Übernahme zeigt er den alten Titel noch kurz – aber an dessen Ende, nicht von vorn.
     */
    public function testARejectedStartIsNoticedWithoutWaitingOutTheStartupWindow(): void
    {
        $this->top->markPlaying($this->clock->now());
        $this->top->confirm($this->clock->now());
        $this->em->flush();

        // Übernahme am Ende des laufenden Wunsches.
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 199_000, isPlaying: true);
        $this->sync->sync($this->party);
        self::assertSame(SuggestionStatus::Playing, $this->second->getStatus());

        // Der Player beginnt stattdessen den alten Wunsch von vorn.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 1_000, isPlaying: true);
        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_ERROR, $result->status);
        self::assertSame(SuggestionStatus::Open, $this->second->getStatus(), 'Zurück in die Liste.');
        self::assertSame(1, $this->party->getFailedStarts(), 'Und der andere Weg ist dran.');
    }

    /**
     * Der Vermerk bleibt, auch wenn der Wunsch dann läuft.
     *
     * Vorher kostete jeder Wechsel drei Versuche und zwölf Sekunden: Nach einem geglückten
     * Start über die Warteschlange stand das Zählwerk wieder auf null, und der nächste Wechsel
     * probierte es erneut mit „play“ – das dieser Player nicht annimmt.
     */
    public function testAPlayerThatNeedsTheQueueKeepsGettingIt(): void
    {
        $this->withoutPlaylist();
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);
        $this->clock->sleep(PlaybackSync::STARTUP_SECONDS);
        $this->sync->sync($this->party);
        self::assertTrue($this->party->usesQueueFallback());

        // Der Wunsch läuft jetzt wirklich – die Störung ist vorbei, der Vermerk bleibt.
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->sync->sync($this->party);
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 1_000, isPlaying: true);
        $this->sync->sync($this->party);

        self::assertSame(0, $this->party->getFailedStarts(), 'Das Zählwerk ist zurückgesetzt.');
        self::assertTrue($this->party->usesQueueFallback(), 'Der Weg bleibt aber der andere.');

        // Und der nächste Wechsel geht wieder über die Warteschlange, nicht über play.
        $before = \count(array_filter($this->spotify->callNames(), static fn (string $n): bool => 'play' === $n));
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 199_000, isPlaying: true);
        $this->sync->sync($this->party);

        self::assertContains('queue', $this->spotify->callNames());
        self::assertSame(
            $before,
            \count(array_filter($this->spotify->callNames(), static fn (string $n): bool => 'play' === $n)),
            'Kein weiteres play, das wieder verworfen würde.',
        );
    }

    /** Läuft der Wunsch doch an, ist das Zählwerk wieder bei null. */
    public function testAWishThatPlaysClearsTheTrouble(): void
    {
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);
        $this->clock->sleep(PlaybackSync::STARTUP_SECONDS);
        $this->sync->sync($this->party);
        self::assertSame(1, $this->party->getFailedStarts());

        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        $this->spotify->state = $this->playing($this->top->toTrackInfo(), progressMs: 1_000, isPlaying: true);
        $this->sync->sync($this->party);

        self::assertSame(0, $this->party->getFailedStarts());
        self::assertFalse($this->party->isSpotifyQuiet($this->clock->now()));
    }

    /** Drosselt Spotify, hält sich die Büchse genau so lange zurück, wie Spotify verlangt. */
    public function testARateLimitSilencesThePartyForAsLongAsSpotifyAsks(): void
    {
        $this->spotify->failWith = new SpotifyApiException('Too many requests', 429, 'QUOTA_EXCEEDED', null, 120);

        $result = $this->sync->sync($this->party);

        self::assertSame(Party::SYNC_ERROR, $result->status);
        self::assertEquals(
            $this->clock->now()->modify('+120 seconds'),
            $this->party->getSpotifyQuietUntil(),
        );

        $this->spotify->failWith = null;
        $this->clock->sleep(119);
        self::assertNull($this->sync->syncIfDue($this->party), 'Noch Ruhe.');

        $this->clock->sleep(2);
        self::assertNotNull($this->sync->syncIfDue($this->party), 'Danach wieder im Takt.');
    }

    /**
     * Das aufgebrauchte Kontingent kommt ohne Retry-After und dauert Stunden. Eine Minute
     * Pause waeren 1 440 sinnlose Aufrufe am Tag.
     */
    public function testAnExhaustedQuotaBuysALongerSilenceThanAShortThrottle(): void
    {
        $this->spotify->failWith = new SpotifyApiException('Too many requests', 429, 'QUOTA_EXCEEDED');

        $this->sync->sync($this->party);

        self::assertEquals(
            $this->clock->now()->modify(sprintf('+%d seconds', PlaybackSync::QUOTA_PAUSE_SECONDS)),
            $this->party->getSpotifyQuietUntil(),
        );
        self::assertStringContainsString('Kontingent', (string) $this->party->getSyncMessage());
    }

    /** Ohne offenen Wunsch und ohne laufenden Titel reicht ein Blick alle halbe Minute. */
    public function testAnIdlePartyAsksSpotifyFarLessOften(): void
    {
        foreach ($this->suggestions->findRanking($this->party) as $wish) {
            $wish->markPlayed($this->clock->now());
        }
        $this->em->flush();
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());

        self::assertNotNull($this->sync->syncIfDue($this->party));

        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        self::assertNull($this->sync->syncIfDue($this->party), 'Zwei Sekunden reichen hier nicht.');

        $this->clock->sleep(PlaybackSync::IDLE_INTERVAL_SECONDS);
        self::assertNotNull($this->sync->syncIfDue($this->party));
    }

    /**
     * Der Abstand richtet sich nach der Restspielzeit: Mitten im Titel gibt es nichts zu
     * entscheiden, kurz vor dem Ende schon. Vorher fragte die Büchse stur alle zwei Sekunden –
     * rund 43 000 Aufrufe am Tag, für die meisten davon war die Antwort „läuft noch“.
     */
    public function testTheIntervalFollowsTheTimeLeftInTheTrack(): void
    {
        // Noch gut drei Minuten: Es gilt der Deckel.
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 10_000, isPlaying: true);
        self::assertNotNull($this->sync->syncIfDue($this->party));
        self::assertNull($this->sync->syncIfDue($this->party));

        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        self::assertNull($this->sync->syncIfDue($this->party), 'Mitten im Titel ist nach zwei Sekunden nichts zu tun.');

        $this->clock->sleep(PlaybackSync::MAX_INTERVAL_SECONDS);
        self::assertNotNull($this->sync->syncIfDue($this->party));

        // Sechs Sekunden vor Schluss: wieder im Zwei-Sekunden-Takt, damit die Übernahme sitzt.
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 194_000, isPlaying: true);
        $this->sync->sync($this->party);
        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        self::assertNotNull($this->sync->syncIfDue($this->party));
    }

    /**
     * Ein ausgespielter Titel sieht wie eine Pause aus („spielt nicht“), ist aber Stille: Dann
     * zählt jede Sekunde, sonst steht die Party bis zu zehn davon still.
     */
    public function testATrackThatHasJustFinishedKeepsTheFastRate(): void
    {
        $this->spotify->failPlayback = true; // sonst startet der erste Durchgang den Wunsch
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 200_000, isPlaying: false);
        $this->sync->sync($this->party);

        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        self::assertNotNull($this->sync->syncIfDue($this->party));
    }

    /** Pausiert fasst die Büchse nichts an – dann genügt ein Blick alle zehn Sekunden. */
    public function testAPausedPlayerIsCheckedAtTheSlowRate(): void
    {
        $this->spotify->state = $this->playing(Fixtures::track('h', 'Host Song'), progressMs: 60_000, isPlaying: false);
        self::assertNotNull($this->sync->syncIfDue($this->party));

        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        self::assertNull($this->sync->syncIfDue($this->party));

        $this->clock->sleep(PlaybackSync::MAX_INTERVAL_SECONDS);
        self::assertNotNull($this->sync->syncIfDue($this->party));
    }

    /** Ein offener Wunsch bei stillem Player soll sofort anlaufen, nicht in zehn Sekunden. */
    public function testAnOpenWishOnASilentPlayerKeepsTheFastRate(): void
    {
        $this->spotify->failPlayback = true; // sonst startet der erste Durchgang den Wunsch
        $this->spotify->state = new PlaybackState('dev', 'Küche', false, 0, null, $this->clock->now());
        $this->sync->sync($this->party);

        $this->clock->sleep(PlaybackSync::MIN_INTERVAL_SECONDS);
        self::assertNotNull($this->sync->syncIfDue($this->party));
    }

    /**
     * Der Weg über die eigene Playlist: Sie enthält genau diese Wünsche, und gespielt wird sie
     * von vorn.
     */
    private function assertPlaylistStarted(Suggestion ...$wishes): void
    {
        self::assertContains(
            ['play', [], 'spotify:playlist:playlist-1'],
            $this->spotify->calls,
            'Gestartet wird die Playlist, nicht eine Reihe einzelner Titel.',
        );
        self::assertSame(
            array_map(static fn (Suggestion $wish): string => $wish->getSpotifyUri(), $wishes),
            $this->spotify->playlistTracks,
            'Und darin steht die Rangliste.',
        );
    }

    /**
     * Für die Tests des alten Weges: Spotify gibt keine Playlist her.
     *
     * So ist es bei jedem Token, das vor dieser Erweiterung erteilt wurde – ihm fehlt
     * „playlist-modify-private“.
     */
    private function withoutPlaylist(): void
    {
        $this->party->getHost()->refuseWishPlaylist();
        $this->em->flush();
    }

    private function playing(TrackInfo $track, int $progressMs, bool $isPlaying): PlaybackState
    {
        return new PlaybackState('dev', 'Wohnzimmer', $isPlaying, $progressMs, $track, $this->clock->now());
    }
}
