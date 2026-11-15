<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Party;
use App\Entity\Suggestion;
use App\Repository\PartyRepository;
use App\Repository\SuggestionRepository;
use App\Spotify\PlaybackState;
use App\Spotify\SpotifyApiException;
use App\Spotify\SpotifyApiInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Die Partybüchse ist der DJ: sie startet jeden Wunsch selbst.
 *
 * Bis 11/2026 legte sie den Top-Wunsch kurz vor dem Ende des laufenden Titels in Spotifys
 * Warteschlange. Das kann nicht zuverlässig funktionieren, denn diese Warteschlange gehört dem
 * Spotify-Konto und nicht der Party: Die Web-API kann nur hineinlegen, nie herausnehmen oder
 * umsortieren. Alles andere, was dort liegt – vom Host selbst eingereihte Titel, Autoplay,
 * Reste einer früheren Party –, läuft zwischen den Wünschen an, und wer gerade oben in der
 * Rangliste steht, entschied sich schon drei Minuten vorher.
 *
 * Seitdem startet die Büchse jeden Wunsch selbst, kurz vor dem Ende des laufenden Titels. Das
 * verlegte den Fehler nur: Wer einen Titel in einem Fenster von drei Sekunden starten muss,
 * muss dieses Fenster auch treffen. Zwischen zwei Cron-Läufen, nach einer Drosselung, bei
 * einem langsamen Aufruf traf sie es nicht – und dann entschied Spotify, was weiterläuft.
 * Genau das waren die „falschen Lieder“.
 *
 * Drei Regeln halten den Wechsel jetzt zusammen:
 *
 *  1. Nie allein starten. Ein „play“ nimmt immer den Top-Wunsch UND die nächsten auf der Liste
 *     mit (PRELOAD). Spotify spielt sie in dieser Reihenfolge, ohne Lücke. Wird das
 *     Übernahmefenster verpasst, läuft deshalb nicht Spotifys Autoplay an, sondern der Wunsch,
 *     der danach auf der Liste stand – ein Titel, den sich jemand gewünscht hat.
 *  2. Den Player zurückholen. Hat Spotify nach unserem Titel doch selbst entschieden, wartet
 *     die Büchse nicht drei Minuten ab, sondern startet den Top-Wunsch sofort.
 *  3. Einen Titel erst beim zweiten Blick für durchgelaufen halten. GET /me/player antwortet
 *     nicht immer aus derselben Quelle und meldet gern noch den vorherigen Titel; ein einziger
 *     solcher Blick hakte den laufenden Wunsch ab und startete mitten im Lied den nächsten.
 *
 * Ein Durchgang:
 *  1. Playback-Status lesen.
 *  2. Abschließen (settle): Lief unser gestarteter Titel und läuft er – zweimal gesehen –
 *     nicht mehr, gilt er als gelaufen. Ist er noch nicht angelaufen, bekommt er
 *     STARTUP_SECONDS Zeit und geht danach zurück in die Rangliste, statt die Liste
 *     leerzuräumen. Läuft ein Wunsch, den die Büchse nicht selbst gestartet hat (der
 *     mitgegebene Nachfolger, oder einer, den der Host von Hand gestartet hat), gilt er ab
 *     jetzt als der laufende.
 *  3. Starten (play): Player untätig, laufender Titel fast zu Ende, oder Spotify hat selbst
 *     entschieden → Top-Wunsch samt Nachfolger starten. Die Rangliste entscheidet im Moment
 *     des Wechsels.
 *  4. Keine Wünsche offen und Player untätig: Fallback-Playlist starten (falls konfiguriert).
 *
 * Der Preis sind die letzten Sekunden eines Titels: Die Büchse startet den nächsten Wunsch
 * TAKEOVER_MS vor dem Ende, weil die Rangliste sonst nicht mehr entscheiden könnte.
 *
 * Die Musik des Hosts bleibt der natürliche Rückfall: Solange nichts gewünscht ist, fasst die
 * Büchse den Player nicht an (eine pausierte Wiedergabe ohnehin nie).
 */
class PlaybackSync
{
    /**
     * So lange vor dem Ende des laufenden Titels wird der nächste Wunsch gestartet.
     *
     * Ein verpasstes Fenster kostet seit PRELOAD keinen falschen Titel mehr, sondern nur die
     * jüngsten Stimmen: Dann läuft der Wunsch an, der beim letzten Start der nächste war.
     */
    public const TAKEOVER_MS = 3_000;

    /**
     * So viele Wünsche bekommt der Player bei jedem Start mit: der oberste und zwei als Netz.
     *
     * Ein „play“ mit mehreren Titeln spielt sie in dieser Reihenfolge, ohne Lücke und ohne dass
     * Spotify dazwischen etwas Eigenes erfindet. Jeder Titel über den ersten hinaus ist ein
     * Wechsel, den die Büchse ganz verschlafen darf: Zwei tragen über eine Lücke zwischen zwei
     * Cron-Läufen, drei auch dann noch, wenn Spotify dabei Sekunden alte Antworten gibt – mit
     * zwei blieb in dieser Lage eine Sekunde Autoplay zu hören (beides in PartyNightTest
     * nachgestellt, über jede Lage der Lücke).
     *
     * Die ganze Liste mitzugeben wäre wieder die alte Warteschlange: Je tiefer das Netz, desto
     * länger entscheidet eine Rangliste von vorher, solange die Büchse nicht hinsieht. Bei
     * jeder Übernahme wird es neu gelegt – hier zählen also höchstens zwei Titel lang alte
     * Stimmen, und auch nur, wenn gar kein Durchgang zustande kam.
     */
    public const PRELOAD = 3;

    /** Polling clients and the worker trigger a sync at most this often. */
    public const MIN_INTERVAL_SECONDS = 2;

    /**
     * So lange darf ein gestarteter Wunsch brauchen, bis er im Player auftaucht.
     *
     * Spotify quittiert PUT /me/player/play sofort, GET /me/player meldet danach aber noch eine
     * Weile den vorherigen Titel (oder gar keinen). Ohne dieses Fenster hielt der nächste
     * Durchgang den gerade gestarteten Wunsch für durchgelaufen, hakte ihn ab und startete den
     * nächsten – in wenigen Sekunden war die Liste leer und zu hören war nichts. Muss deutlich
     * über dem Abstand zweier Durchgänge liegen.
     */
    public const STARTUP_SECONDS = 8;

    /**
     * So oft darf ein Wunsch hintereinander nicht am Player ankommen, bevor Ruhe einkehrt.
     *
     * Ohne diese Grenze startete die Büchse denselben Wunsch alle zehn Sekunden neu, Nacht für
     * Nacht – bis Spotify das Kontingent der App sperrte (429, QUOTA_EXCEEDED). Dreimal darf
     * es eine Störung sein, danach ist es ein Zustand, den der Host beheben muss.
     */
    public const MAX_START_ATTEMPTS = 3;

    /** So lange bleibt der Player danach unangetastet. */
    public const TROUBLE_PAUSE_SECONDS = 300;

    /**
     * So lange Ruhe, wenn Spotifys Kontingent für die App aufgebraucht ist.
     *
     * Eine solche Sperre dauert Stunden und kommt ohne Retry-After. Der Standardwert von einer
     * Minute wäre hier 1 440 sinnlose Aufrufe am Tag.
     */
    public const QUOTA_PAUSE_SECONDS = 900;

    /**
     * Abstand zweier Durchgänge, wenn es nichts zu tun gibt.
     *
     * Ohne offenen Wunsch und ohne laufenden Titel muss die Büchse Spotify nicht alle zwei
     * Sekunden fragen; eine Party, die über Nacht offen bleibt, kostete so Zehntausende
     * Aufrufe.
     */
    public const IDLE_INTERVAL_SECONDS = 30;

    /**
     * Grösster Abstand, solange ein Titel läuft.
     *
     * Wann er endet, steht im Schnappschuss – dafür muss niemand alle zwei Sekunden nachfragen.
     * Dieser Deckel ist zugleich die Zeit, die ein Vorspulen oder ein Titelsprung in Spotify
     * unbemerkt bleiben kann: lang genug, um die Last zu fünfteln, kurz genug, dass die Büchse
     * den Player schnell wieder an sich nimmt.
     */
    public const MAX_INTERVAL_SECONDS = 10;

    /** Sicherheitsabstand, damit der Durchgang vor dem Übernahmefenster liegt und nicht darin. */
    private const SAFETY_MS = 1_000;

    /**
     * Bis hierher gilt ein pausierter Titel als „noch nicht angelaufen“ und nicht als Pause.
     *
     * Darüber hat jemand mitten im Titel angehalten, und das ist die Sache des Hosts.
     */
    private const STALLED_MS = 2_000;

    /**
     * So weit springt die Büchse höchstens durch die Warteschlange des Kontos.
     *
     * Jeder Sprung ist ein Aufruf bei Spotify. Liegt dort mehr, als diese Grenze zulässt, läuft
     * eben erst etwas Fremdes – der nächste Durchgang holt den Player zurück.
     */
    private const MAX_QUEUE_SKIPS = 5;

    /**
     * So weit darf ein Titel gelaufen sein, damit er noch als „fängt gerade von vorn an“ gilt.
     *
     * Geht einem Player der Zusammenhang aus, hören manche nicht auf, sondern beginnen den
     * letzten Titel wieder. Am 14.11.2026 lief ein Wunsch so dreimal hintereinander.
     */
    private const RESTART_MS = 30_000;

    /** So lange nach dem Abhaken gilt ein Wunsch als gerade erst gelaufen. */
    private const JUST_PLAYED_SECONDS = 90;

    public function __construct(
        private readonly SpotifyApiInterface $spotify,
        private readonly SuggestionRepository $suggestions,
        private readonly PartyRepository $parties,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        private readonly WishPlaylist $playlist,
    ) {
    }

    /**
     * Runs a sync unless one ran recently or is running right now. Safe to call from every poll.
     */
    public function syncIfDue(Party $party): ?SyncResult
    {
        if (!$party->isActive()) {
            return null;
        }

        if ($this->ranJustNow($party) || $party->isSpotifyQuiet($this->clock->now())) {
            return null;
        }

        return $this->locked($party, function () use ($party): ?SyncResult {
            // Noch einmal prüfen, diesmal im Lock: Host-Seite, Display, jedes Gast-Handy und der
            // Hintergrunddienst pollen unabhängig voneinander, mehrere passieren die Prüfung oben
            // gleichzeitig und stehen dann hintereinander hier an. Ohne diese zweite Prüfung lief
            // jeder von ihnen einen eigenen Durchgang – Sekundenbruchteile hintereinander, mit
            // einem Spotify-Zustand von vor dem Start.
            $this->entityManager->refresh($party);

            if ($this->ranJustNow($party) || $party->isSpotifyQuiet($this->clock->now())) {
                return null;
            }

            return $this->run($party);
        });
    }

    /** Liegt der letzte Durchgang dieser Party noch keinen vollen Abstand zurück? */
    private function ranJustNow(Party $party): bool
    {
        $last = $party->getLastSyncAt();

        return null !== $last
            && ($this->clock->now()->getTimestamp() - $last->getTimestamp()) < $this->interval($party);
    }

    /**
     * Der Abstand bis zum nächsten Durchgang, abgeleitet aus dem, was die Büchse schon weiss.
     *
     * Läuft ein Titel, steht sein Ende im Schnappschuss; bis kurz vor das Übernahmefenster gibt
     * es nichts zu entscheiden. Also wird der Abstand aus der Restspielzeit berechnet und erst
     * zum Schluss wieder eng – gedeckelt auf MAX_INTERVAL_SECONDS, denn ein Vorspulen in
     * Spotify sieht die Büchse erst beim nächsten Durchgang.
     */
    private function interval(Party $party): int
    {
        $nowPlaying = $party->getNowPlaying();
        $track = $nowPlaying['track'] ?? null;

        if (\is_array($track) && true !== ($nowPlaying['isPlaying'] ?? false)) {
            // Pausiert: Die Büchse fasst den Player ohnehin nicht an, muss aber mitbekommen,
            // wenn der Host weiterspielt. Steht der Titel dagegen am Ende, hat Spotify ihn
            // gerade ausgespielt und schweigt seitdem – dann gehört der nächste Wunsch jetzt
            // gestartet und nicht in zehn Sekunden.
            $left = (int) ($track['durationMs'] ?? 0) - (int) ($nowPlaying['progressMs'] ?? 0);

            return $left <= self::TAKEOVER_MS ? self::MIN_INTERVAL_SECONDS : self::MAX_INTERVAL_SECONDS;
        }

        $remaining = $this->remainingMs($party);

        if (null === $remaining) {
            // Nichts läuft. Nur ein offener Wunsch rechtfertigt den engen Takt: Der soll
            // sofort anlaufen, nicht in einer halben Minute.
            return null === $this->suggestions->findTopOpen($party)
                ? self::IDLE_INTERVAL_SECONDS
                : self::MIN_INTERVAL_SECONDS;
        }

        $untilTakeover = (int) (($remaining - self::TAKEOVER_MS - self::SAFETY_MS) / 1_000);

        return max(self::MIN_INTERVAL_SECONDS, min(self::MAX_INTERVAL_SECONDS, $untilTakeover));
    }

    /**
     * Restspielzeit des zuletzt gesehenen Titels, hochgerechnet auf jetzt.
     *
     * Null, wenn nichts läuft oder pausiert ist – dann sagt die Restzeit nichts über den
     * nächsten Wechsel.
     */
    private function remainingMs(Party $party): ?int
    {
        $nowPlaying = $party->getNowPlaying();
        $track = $nowPlaying['track'] ?? null;

        if (!\is_array($track) || true !== ($nowPlaying['isPlaying'] ?? false)) {
            return null;
        }

        try {
            $fetchedAt = new \DateTimeImmutable((string) ($nowPlaying['fetchedAt'] ?? 'now'));
        } catch (\Exception) {
            return null;
        }

        $elapsed = max(0, ($this->clock->now()->getTimestamp() - $fetchedAt->getTimestamp()) * 1_000);
        $progress = (int) ($nowPlaying['progressMs'] ?? 0) + $elapsed;

        return max(0, (int) ($track['durationMs'] ?? 0) - $progress);
    }

    /** Ein Durchgang, auch wenn gerade erst einer war. */
    public function sync(Party $party): SyncResult
    {
        return $this->locked($party, fn (): SyncResult => $this->run($party))
            ?? new SyncResult($party->getSyncStatus(), 'Der Abgleich läuft gerade.');
    }

    private function run(Party $party): SyncResult
    {
        $host = $party->getHost();
        $now = $this->clock->now();

        if (!$party->isActive()) {
            return new SyncResult(Party::SYNC_ENDED, 'Die Party ist beendet.');
        }

        // Ein Spotify-Konto hat genau einen Player, also steuert ihn genau eine Party. Eine
        // neue Party beendet die laufende (HostController::create), hierher kommt also nur
        // noch, was vor dieser Regel entstanden ist: Hände weg vom Player.
        $current = $this->parties->findCurrentByHost($host);
        if (null !== $current && $current->getId() !== $party->getId()) {
            $party->setNowPlaying(null);
            $party->setSync(Party::SYNC_STANDBY, sprintf(
                'Die Musik läuft über die Party „%s“ (%s). Beende sie, wenn diese hier übernehmen soll.',
                $current->getName(),
                $current->getCode(),
            ), $now);
            $this->entityManager->flush();

            return new SyncResult(Party::SYNC_STANDBY, $party->getSyncMessage());
        }

        try {
            $state = $this->spotify->getPlaybackState($host);
        } catch (SpotifyApiException $e) {
            if (!$e->isNoActiveDevice()) {
                return $this->fail($party, $e, $now);
            }
            $state = null;
        }

        if (null === $state || null === $state->deviceId) {
            $party->setNowPlaying(null);
            $party->setSync(Party::SYNC_NO_DEVICE, 'Kein aktives Spotify-Gerät. Starte die Wiedergabe in Spotify, dann übernimmt die Partybüchse.', $now);
            $this->entityManager->flush();

            return new SyncResult(Party::SYNC_NO_DEVICE, $party->getSyncMessage());
        }

        $actions = [];

        try {
            $settlement = $this->settle($party, $state, $now);
            $actions = $settlement->actions;
            // Erst jetzt den Schnappschuss überschreiben: settle() braucht den vorherigen als
            // zweiten Zeugen dafür, dass ein Titel wirklich durch ist.
            $this->snapshot($party, $state);

            if (null !== $settlement->problem) {
                // Der Startbefehl ist nicht angekommen. Jetzt den nächsten Wunsch zu starten
                // hieße, ihn genauso zu verheizen; der Host muss das Gerät wecken.
                $party->setSync(Party::SYNC_ERROR, $settlement->problem, $this->clock->now());
                $this->entityManager->flush();
                $this->logger->info('Party sync', ['party' => $party->getCode(), 'actions' => $actions]);

                return new SyncResult(Party::SYNC_ERROR, $settlement->problem, $actions);
            }

            if (!$settlement->hold) {
                $actions = array_merge($actions, $this->play($party, $state, $now, $settlement->spotifyChose));
            }
        } catch (SpotifyApiException $e) {
            $this->entityManager->flush();

            return $this->fail($party, $e, $now, $actions);
        }

        $message = [] === $actions ? null : implode(' · ', $actions);
        // Die Endzeit, nicht die Startzeit: Ein Durchgang dauert zwei Spotify-Aufrufe, und
        // trug er sich mit seinem Beginn ein, war er beim Verlassen des Locks schon wieder
        // „fällig“. Am 15.11.2026 starteten so zwei überlappende Cron-Läufe zwei Wünsche
        // 33 Millisekunden hintereinander – der erste war damit verheizt.
        $party->setSync(Party::SYNC_OK, $message, $this->clock->now());
        $this->entityManager->flush();

        if ([] !== $actions) {
            $this->logger->info('Party sync', ['party' => $party->getCode(), 'actions' => $actions]);
        }

        return new SyncResult(Party::SYNC_OK, $message, $actions);
    }

    /**
     * „Weiter“ aus der Host-Ansicht: den laufenden Wunsch abhaken und sofort den nächsten starten.
     *
     * Ein blosses skipToNext würde Spotify entscheiden lassen, was als Nächstes kommt – und
     * damit wäre genau das zurück, was der DJ-Modus abschafft. Ohne offenen Wunsch bleibt es
     * beim Weiterspringen, dann gehört der Player wieder dem Host.
     */
    public function skipCurrent(Party $party): SyncResult
    {
        $now = $this->clock->now();

        if (!$party->isActive()) {
            return new SyncResult(Party::SYNC_ENDED, 'Die Party ist beendet.');
        }

        return $this->locked($party, function () use ($party, $now): SyncResult {
            // Der Host greift selbst ein: Zählwerk und Zwangspause beginnen von vorn.
            $party->clearPlaybackTrouble();

            try {
                $state = $this->spotify->getPlaybackState($party->getHost());
            } catch (SpotifyApiException $e) {
                if (!$e->isNoActiveDevice()) {
                    return $this->fail($party, $e, $now);
                }
                $state = null;
            }

            $ranking = $this->suggestions->findOpenRanking($party, self::PRELOAD);

            try {
                if ([] !== $ranking) {
                    $actions = $this->start($party, $ranking, $now, 'Gestartet', $state?->deviceId);
                } else {
                    $this->closeRunning($party, $now);
                    $this->spotify->skipToNext($party->getHost(), $state?->deviceId);
                    $actions = ['Übersprungen'];
                }
            } catch (SpotifyApiException $e) {
                return $this->fail($party, $e, $now);
            }

            $message = implode(' · ', $actions);
            $party->setSync(Party::SYNC_OK, $message, $now);
            $this->entityManager->flush();

            return new SyncResult(Party::SYNC_OK, $message, $actions);
        }) ?? new SyncResult($party->getSyncStatus(), 'Der Abgleich läuft gerade, bitte noch einmal.');
    }

    /**
     * Bringt die Wunschliste mit dem Player in Übereinstimmung.
     *
     * Ein gestarteter Wunsch ist erst dann durchgelaufen, wenn er auch einmal gelaufen IST.
     * Spotify kennt kein „fertig“, nur das, was jetzt läuft – und meldet das verzögert und
     * nicht immer aus derselben Quelle.
     */
    private function settle(Party $party, PlaybackState $state, \DateTimeImmutable $now): Settlement
    {
        $actions = [];
        $current = $state->track;
        $running = $this->suggestions->findPlaying($party);

        // Unser Titel läuft: angekommen. Dieser Vermerk unterscheidet später „ist durch“ von
        // „ist nie angelaufen“.
        if (null !== $running && null !== $current && $running->getSpotifyUri() === $current->uri) {
            $running->confirm($now);
            // Aber nur wirklich gespielt heisst, dass alles in Ordnung ist. Steht der Titel
            // bloss geladen und pausiert am Anfang, ist nichts zu hören – dann bleibt das
            // Zählwerk stehen, damit play() nicht endlos „weiterspielen“ ruft.
            if ($state->isPlaying) {
                $party->clearPlaybackTrouble();
            }
            $this->entityManager->flush();

            return new Settlement();
        }

        // Läuft am Player ein anderer Wunsch dieser Party? Dann ist der Wechsel echt: der
        // mitgegebene Nachfolger ist von selbst angelaufen, oder der Host hat in Spotify selbst
        // einen Wunsch gestartet. Ein verspäteter Blick von Spotify zeigt immer einen Titel von
        // vorher, nie einen von der Liste – diese Unterscheidung spart unten das Abwarten.
        $next = null === $current ? null : $this->suggestions->findPendingByUri($party, $current->uri);
        $fromOurList = null !== $next && $next->isOpen();

        $spotifyChose = false;

        if (null !== $running && null === $running->getConfirmedAt()) {
            // Gestartet, aber noch nie im Player gesehen.
            if ($fromOurList) {
                // Der Start ist angekommen, nur hat Spotify unseren Titel gleich übersprungen –
                // meistens, weil er im Land des Kontos nicht verfügbar ist. Es läuft schon der
                // Nachfolger, den wir mitgegeben haben. Abgehakt, nicht zurück in die Liste:
                // Sonst stünde er sofort wieder oben und würde bei jedem Wechsel übersprungen.
                $running->markPlayed($now);
                $actions[] = sprintf('Von Spotify übersprungen: %s', $this->label($running));
                $party->clearPlaybackTrouble();
                $running = null;
            } elseif ($this->isStarting($running, $now) && !$this->looksIgnored($party, $state, $now)) {
                return new Settlement(hold: true);
            } else {
                // Spotify hat den Start quittiert und trotzdem nichts gespielt: zurück in die
                // Rangliste. Ihn jetzt abzuhaken würde die Liste leerräumen, ohne dass ein
                // einziger Wunsch zu hören war.
                $running->reopen();
                $attempt = $party->countFailedStart();
                // Dieser Player nimmt kein „play“ mit Titeln an. Ab jetzt gehen Wünsche über
                // die Warteschlange, sonst kostet jeder Wechsel wieder drei Versuche.
                $party->useQueueFallback();
                $this->logger->warning('The started wish never reached the player', [
                    'party' => $party->getCode(),
                    'wish' => $running->getSpotifyUri(),
                    'device' => $state->deviceName,
                    'isPlaying' => $state->isPlaying,
                    'playerShows' => $state->track?->uri,
                    'attempt' => $attempt,
                ]);

                $problem = 'Spotify hat den Titel nicht gestartet. Spiele in Spotify kurz etwas an, dann übernimmt die Partybüchse.';
                if ($attempt >= self::MAX_START_ATTEMPTS) {
                    // Dreimal dasselbe ist keine Störung mehr. Weiter im Zehn-Sekunden-Takt zu
                    // starten hiesse, das Spotify-Kontingent der App zu verbrennen.
                    $party->quietenSpotify($now->modify(sprintf('+%d seconds', self::TROUBLE_PAUSE_SECONDS)));
                    $problem = sprintf(
                        'Spotify nimmt keinen Titel an (%d Versuche). Die Partybüchse wartet %d Minuten. Spiele in Spotify etwas an oder wähle ein anderes Gerät.',
                        $attempt,
                        (int) (self::TROUBLE_PAUSE_SECONDS / 60),
                    );
                }
                $this->entityManager->flush();

                return new Settlement(
                    [sprintf('Start nicht angekommen: %s', $this->label($running))],
                    problem: $problem,
                );
            }
        }

        // Unser Titel lief und läuft jetzt nicht mehr: durch.
        if (null !== $running) {
            // Aber erst, wenn es zweimal hintereinander so aussah. GET /me/player antwortet
            // nicht immer aus derselben Quelle; ein einziger Blick auf den vorherigen Titel
            // hakte den laufenden Wunsch ab, startete mitten im Lied den nächsten – und der
            // nächste Blick tat dasselbe mit dem.
            if (!$fromOurList && $running->getSpotifyUri() === $this->lastSeenUri($party)) {
                return new Settlement(hold: true);
            }

            $running->markPlayed($now);
            $actions[] = sprintf('Gelaufen: %s', $this->label($running));
            $running = null;

            // Unser Titel ist zu Ende und es läuft etwas, das niemand sich gewünscht hat:
            // Spotifys Autoplay, ein vom Host eingereihter Titel, ein Sprung im Player. Dann
            // holt play() den Player zurück, statt das auszusitzen.
            $spotifyChose = null !== $current && !$fromOurList;
        }

        // Derselbe Wunsch noch einmal, von vorn: Geht diesem Player der Zusammenhang aus, hört
        // er nicht auf, sondern beginnt den letzten Titel wieder. Gewünscht hat das niemand –
        // am 14.11.2026 lief so ein Wunsch dreimal hintereinander, sechs Minuten am Stück.
        if (null === $running && !$fromOurList && $this->startsFromTheTop($state)) {
            $again = $this->suggestions->findLastPlayedByUri($party, $current->uri);
            if (null !== $again && $this->justPlayed($again, $now)) {
                $actions[] = sprintf('Noch einmal von vorn: %s', $this->label($again));
                $spotifyChose = true;
            }
        }

        // Der Wunsch, der am Player läuft, ohne dass die Büchse ihn selbst gestartet hat.
        if ($fromOurList) {
            $next->markPlaying($now);
            $next->confirm($now);
            // Der Player spielt einen Wunsch: Was vorher schiefging, ist damit Geschichte.
            $party->clearPlaybackTrouble();
            $actions[] = sprintf('Läuft: %s', $this->label($next));
        }

        $this->entityManager->flush();

        return new Settlement($actions, spotifyChose: $spotifyChose);
    }

    /**
     * Hat der Player den Startbefehl verworfen? Dann nicht erst das Anlauffenster abwarten.
     *
     * Erkennbar daran, dass er den Wunsch wieder von vorn spielt, den die Büchse eben abgehakt
     * hat. Dieser Player ersetzt einen Zusammenhang aus einzelnen Titeln nicht – er beginnt
     * den letzten wieder. Gleich nach einer Übernahme zeigt er den alten Titel noch kurz, aber
     * an dessen Ende; von vorn ist etwas anderes.
     */
    private function looksIgnored(Party $party, PlaybackState $state, \DateTimeImmutable $now): bool
    {
        $current = $state->track;

        if (null === $current || !$this->startsFromTheTop($state)) {
            return false;
        }

        $again = $this->suggestions->findLastPlayedByUri($party, $current->uri);

        return null !== $again && $this->justPlayed($again, $now);
    }

    /**
     * Steht der Player am Anfang des Titels, den er zeigt?
     *
     * Nicht nur „unter RESTART_MS“: Bei einem Titel von 24 Sekunden liegt auch dessen Ende
     * darunter, und dann hielt die Büchse jede Übernahme für einen Neubeginn (gefangen von
     * PartyNightTest). Also zusätzlich: Es muss mehr als die Hälfte übrig sein.
     */
    private function startsFromTheTop(PlaybackState $state): bool
    {
        $current = $state->track;

        return null !== $current
            && $state->progressMs <= self::RESTART_MS
            && $state->progressMs * 2 < $current->durationMs;
    }

    /** Hat die Büchse diesen Wunsch gerade erst abgehakt? */
    private function justPlayed(Suggestion $wish, \DateTimeImmutable $now): bool
    {
        $playedAt = $wish->getPlayedAt();

        return null !== $playedAt
            && ($now->getTimestamp() - $playedAt->getTimestamp()) <= self::JUST_PLAYED_SECONDS;
    }

    /** Welchen Titel zeigte der Player beim vorigen Durchgang? */
    private function lastSeenUri(Party $party): ?string
    {
        $uri = $party->getNowPlaying()['track']['uri'] ?? null;

        return \is_string($uri) ? $uri : null;
    }

    /** Läuft für diesen Wunsch noch das Anlauffenster? */
    private function isStarting(Suggestion $wish, \DateTimeImmutable $now): bool
    {
        $startedAt = $wish->getStartedAt();

        return null !== $startedAt
            && ($now->getTimestamp() - $startedAt->getTimestamp()) < self::STARTUP_SECONDS;
    }

    /** Speichert, was gerade läuft – samt dem Gast, der es sich gewünscht hat. */
    private function snapshot(Party $party, PlaybackState $state): void
    {
        $nowPlaying = $state->toArray();
        $nowPlaying['wishedBy'] = null;

        $current = $state->track;
        if (null !== $current) {
            $running = $this->suggestions->findPlaying($party);
            $wish = null !== $running && $running->getSpotifyUri() === $current->uri
                ? $running
                : $this->suggestions->findLastPlayedByUri($party, $current->uri);
            $nowPlaying['wishedBy'] = $wish?->getSuggestedBy()?->getLabel();
        }

        $party->setNowPlaying($nowPlaying);
    }

    /**
     * Startet den nächsten Wunsch, wenn es Zeit dafür ist, oder die Fallback-Playlist.
     *
     * @return string[]
     */
    private function play(Party $party, PlaybackState $state, \DateTimeImmutable $now, bool $spotifyChose): array
    {
        $current = $state->track;
        $remaining = $state->remainingMs();

        // Geladen, aber nicht angelaufen. Manche Geräte machen aus einem „play“ mit Titeln nur
        // „Zusammenhang gesetzt“: Der Titel steht dann pausiert am Anfang, und zu hören ist
        // nichts. Am 14.11.2026 stand die Party so still – „Pennywise – LORDY, 0 von 150
        // Sekunden, spielt: nein“, und weil kein Wunsch mehr offen war, tat die Büchse nichts.
        //
        // Ein „play“ ohne Titel heisst „weiterspielen“. Dass dieses Gerät darauf anspringt,
        // stand im selben Log: Genau so lief der vorherige Titel wieder an, als die Büchse
        // eigentlich einen neuen starten wollte.
        if ($this->isStalled($party, $state)) {
            return $this->resume($party, $now);
        }

        // Pausiert: Der Host hat die Musik angehalten. Dann hält sich die Büchse zurück – auch
        // wenn Spotify dazwischen etwas Eigenes angefangen hat. Ein ausgespielter Titel sieht
        // ähnlich aus („spielt nicht“ mit dem Titel am Ende), ist aber Stille und gehört
        // weitergeführt.
        if (null !== $current && !$state->isPlaying && $state->progressMs > 0 && (null === $remaining || $remaining >= 1_500)) {
            return [];
        }

        $idle = null === $current || !$state->isPlaying;
        $ranking = $this->suggestions->findOpenRanking($party, self::PRELOAD);

        if ([] === $ranking) {
            $fallback = $party->getFallbackPlaylistUri();
            if (null === $fallback) {
                return [];
            }

            // Auch am Ende des letzten Wunsches: Sonst sucht Spotify sich selbst aus, was
            // danach läuft (Autoplay mit „ähnlichen“ Titeln). Angefasst wird dabei nur ein
            // Titel, den die Büchse selbst gestartet hat – die Musik des Hosts bleibt ihre.
            $running = $this->suggestions->findPlaying($party);
            $ourTrackIsEnding = null !== $running && null !== $remaining && $remaining <= self::TAKEOVER_MS;

            if ($idle || $ourTrackIsEnding || $spotifyChose) {
                $this->closeRunning($party, $now);
                $this->spotify->startPlayback($party->getHost(), [], $fallback, $state->deviceId);

                return ['Keine Wünsche offen, Fallback-Playlist gestartet'];
            }

            return [];
        }

        if ($idle) {
            return $this->start($party, $ranking, $now, 'Gestartet', $state->deviceId);
        }

        // Nach unserem Titel läuft etwas, das sich niemand gewünscht hat. Drei Minuten darauf
        // zu warten hiesse, die Party von Spotify moderieren zu lassen.
        if ($spotifyChose) {
            return $this->start($party, $ranking, $now, 'Zurückgeholt', $state->deviceId);
        }

        if (null !== $remaining && $remaining <= self::TAKEOVER_MS) {
            return $this->start($party, $ranking, $now, 'Übernommen', $state->deviceId);
        }

        return [];
    }

    /** Steht der Player am Anfang des Titels, den die Büchse gestartet hat? */
    private function isStalled(Party $party, PlaybackState $state): bool
    {
        $current = $state->track;

        if (null === $current || $state->isPlaying || $state->progressMs > self::STALLED_MS) {
            return false;
        }

        $running = $this->suggestions->findPlaying($party);

        return null !== $running && $running->getSpotifyUri() === $current->uri;
    }

    /**
     * Sagt dem Player, er soll weiterspielen – und hört damit auf, wenn er nicht anspringt.
     *
     * Das Zählwerk ist dasselbe wie beim Fehlstart: Alle zehn Sekunden ein „weiterspielen“ zu
     * schicken, bis Spotify das Kontingent sperrt, war schon einmal die Nacht vom 12.11.2026.
     *
     * @return string[]
     */
    private function resume(Party $party, \DateTimeImmutable $now): array
    {
        $running = $this->suggestions->findPlaying($party);
        $attempt = $party->countFailedStart();

        if ($attempt > self::MAX_START_ATTEMPTS) {
            $party->quietenSpotify($now->modify(sprintf('+%d seconds', self::TROUBLE_PAUSE_SECONDS)));

            return [sprintf(
                'Spotify spielt nicht weiter (%d Versuche). Die Partybüchse wartet %d Minuten. Drücke in Spotify einmal auf Start.',
                $attempt,
                (int) (self::TROUBLE_PAUSE_SECONDS / 60),
            )];
        }

        // Ohne Titel: Das ist „weiterspielen“, nicht „etwas Neues starten“.
        $this->spotify->startPlayback($party->getHost());
        $this->logger->info('The player was standing at the start of our wish, told it to play on', [
            'party' => $party->getCode(),
            'wish' => $running?->getSpotifyUri(),
            'attempt' => $attempt,
        ]);

        return [sprintf('Weitergespielt: %s', null === $running ? 'der laufende Titel' : $this->label($running))];
    }

    /**
     * Startet den obersten Wunsch – und gibt dem Player die nächsten gleich mit.
     *
     * Erst vermerken, dann starten: Geht der Schreibvorgang verloren, läuft der Titel, ohne
     * dass die Liste es weiss – und beim nächsten Durchgang würde er erneut von vorn beginnen.
     * Lehnt Spotify ab, geht der Wunsch zurück in die Rangliste.
     *
     * Die mitgegebenen Nachfolger bleiben offen: Sie laufen nur an, wenn die Büchse das
     * Übernahmefenster am Ende des ersten verpasst – und werden dann beim Abschliessen als die
     * laufenden erkannt. Trifft sie das Fenster, entscheidet die Rangliste neu, und die
     * Nachfolger stehen noch da, wo sie standen.
     *
     * @param Suggestion[] $ranking der oberste Wunsch zuerst, höchstens PRELOAD Einträge
     *
     * @return string[]
     */
    private function start(Party $party, array $ranking, \DateTimeImmutable $now, string $what, ?string $deviceId): array
    {
        $ranking = \array_slice(array_values($ranking), 0, self::PRELOAD);
        $wish = $ranking[0];
        $uris = array_values(array_unique(array_map(
            static fn (Suggestion $s): string => $s->getSpotifyUri(),
            $ranking,
        )));

        $this->closeRunning($party, $now);
        $wish->markPlaying($now);
        $this->entityManager->flush();

        // Der erste Weg: die eigene Playlist. Ein „play“ mit einem Playlist-Zusammenhang nimmt
        // auch der Player an, der eines mit einzelnen Titeln verwirft – und die Playlist ist
        // genau diese Rangliste, denn die Büchse schreibt sie bei jedem Start neu.
        $playlistUri = $this->playlist->fill($party->getHost(), $ranking);

        // Hat der Player den letzten Startbefehl verworfen, dann nicht noch einmal dasselbe.
        //
        // Am 14.11.2026 liess sich auf dem Gerät des Hosts kein Zusammenhang aus einzelnen
        // Titeln durch einen neuen ersetzen: „play“ mit uris wurde mit 204 quittiert und
        // verworfen, neun von neun Mal, während es aus einer Playlist heraus jedes Mal wirkte.
        // Eine ausdrückliche Geräteübergabe half nicht. Was ankam, war das Einreihen – und das
        // trägt seine Daten in der Query, nicht im Körper.
        //
        // Also: einreihen und hineinspringen. Die Büchse bleibt der DJ, denn sie reiht genau
        // einen Titel ein und springt sofort hinein; liegen bleibt nichts. Nur das Netz aus
        // PRELOAD fällt auf diesem Weg weg – dafür erkennt settle() den Titel, der von vorn
        // beginnt, und holt den Player zurück.
        $viaQueue = $party->usesQueueFallback();

        try {
            if (null !== $playlistUri) {
                $this->spotify->startPlayback($party->getHost(), [], $playlistUri, $deviceId, 0);
            } elseif ($viaQueue) {
                $this->jumpToQueuedWish($party, $wish);
            } else {
                $this->spotify->startPlayback($party->getHost(), $uris, null, $deviceId);
            }
        } catch (\Throwable $e) {
            // Zurück in die Rangliste. Läuft der Titel trotzdem (Zeitüberschreitung ohne
            // Antwort), merkt settle() das beim nächsten Durchgang am Player und bucht ihn
            // wieder als den laufenden – so oder so entscheidet die Wirklichkeit.
            $wish->reopen();
            $this->entityManager->flush();
            $this->logger->warning('Spotify refused to start the wish, it is back in the ranking', [
                'party' => $party->getCode(),
                'wish' => $wish->getSpotifyUri(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $this->logger->info('Wish started', [
            'party' => $party->getCode(),
            'what' => $what,
            'wish' => $wish->getSpotifyUri(),
            'way' => match (true) {
                null !== $playlistUri => 'playlist',
                $viaQueue => 'queue+next',
                default => 'play',
            },
            'preloaded' => $viaQueue && null === $playlistUri ? [] : \array_slice($uris, 1),
        ]);

        return [sprintf('%s: %s', $what, $this->label($wish))];
    }

    /**
     * Reiht den Wunsch ein und springt zu ihm – auch wenn in der Warteschlange etwas liegt.
     *
     * Die Warteschlange des Kontos ist eine Reihe: Was dort schon liegt, läuft vor dem
     * eingereihten Titel. Ein einzelnes „next“ landete deshalb auf einem fremden Titel – am
     * 15.11.2026 lief so ein falsches Lied, obwohl die Büchse ihren Wunsch eingereiht hatte.
     * Dort hineingekommen war er aus einer Diagnose; im Betrieb reicht ein Titel, den der Host
     * selbst eingereiht hat.
     *
     * Herausnehmen kann die Web-API nichts. Also nachsehen, an welcher Stelle der Wunsch
     * gelandet ist, und so weit springen. Was davor lag, ist danach auch aus der Reihe – ein
     * Bruchteil einer Sekunde lang zu hören, aber es liegt nicht mehr herum.
     */
    private function jumpToQueuedWish(Party $party, Suggestion $wish): void
    {
        $host = $party->getHost();
        $this->spotify->addToQueue($host, $wish->getSpotifyUri());

        $ahead = 0;
        try {
            foreach ($this->spotify->getQueue($host) as $position => $track) {
                if ($track->uri === $wish->getSpotifyUri()) {
                    $ahead = min($position, self::MAX_QUEUE_SKIPS);
                    break;
                }
            }
        } catch (SpotifyApiException $e) {
            // Ohne den Blick in die Warteschlange bleibt es beim einfachen Sprung.
            $this->logger->notice('Could not read the queue before skipping into it', [
                'party' => $party->getCode(),
                'error' => $e->getMessage(),
            ]);
        }

        for ($skip = 0; $skip <= $ahead; ++$skip) {
            $this->spotify->skipToNext($host);
        }

        if ($ahead > 0) {
            $this->logger->info('Skipped past what was waiting in the account queue', [
                'party' => $party->getCode(),
                'ahead' => $ahead,
                'wish' => $wish->getSpotifyUri(),
            ]);
        }
    }

    /** Hakt ab, was die Büchse zuletzt gestartet hat. */
    private function closeRunning(Party $party, \DateTimeImmutable $now): void
    {
        foreach ($this->suggestions->findPlayingAll($party) as $running) {
            $running->markPlayed($now);
        }
    }

    /**
     * Führt den Aufruf aus, solange kein anderer Durchgang für diese Party läuft.
     *
     * Zwei gleichzeitige Durchgänge – etwa der Hintergrunddienst und ein Seitenaufruf – würden
     * beide denselben Wunsch starten und damit den Titel mitten im Lied neu beginnen.
     *
     * @param callable(): ?SyncResult $call
     */
    private function locked(Party $party, callable $call): ?SyncResult
    {
        $lock = $this->lockFactory->createLock('party-sync-'.$party->getId(), 30.0, false);
        if (!$lock->acquire()) {
            return null;
        }

        try {
            return $call();
        } finally {
            $lock->release();
        }
    }

    /** @param string[] $actions */
    private function fail(Party $party, SpotifyApiException $e, \DateTimeImmutable $now, array $actions = []): SyncResult
    {
        $this->logger->warning('Party sync failed', ['party' => $party->getCode(), 'error' => $e->getMessage(), 'status' => $e->statusCode]);

        // Spotify sagt bei einer Drosselung selbst, wie lange es Ruhe haben will.
        if ($e->isRateLimited()) {
            $pause = $e->retryAfter ?? ($e->isQuotaExceeded() ? self::QUOTA_PAUSE_SECONDS : SpotifyApiException::DEFAULT_RETRY_AFTER);
            $party->quietenSpotify($now->modify(sprintf('+%d seconds', $pause)));
        }
        $party->setSync(Party::SYNC_ERROR, $e->userMessage(), $this->clock->now());
        $this->entityManager->flush();

        return new SyncResult(Party::SYNC_ERROR, $e->userMessage(), $actions);
    }

    private function label(Suggestion $suggestion): string
    {
        return sprintf('%s – %s', $suggestion->getTitle(), $suggestion->getArtists());
    }
}
