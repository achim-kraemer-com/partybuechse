<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Host;
use App\Spotify\PlaybackState;
use App\Spotify\SpotifyApiInterface;
use App\Spotify\TrackInfo;
use Psr\Clock\ClockInterface;

/**
 * Ein Spotify-Player, der sich wirklich wie einer verhält – Sekunde für Sekunde.
 *
 * FakeSpotifyApi beantwortet einzelne Fragen; dieser hier spielt. Er hält den Zusammenhang
 * fest, an dem der Wechsel der Lieder hängt und den ein Einzeltest nicht prüfen kann:
 *
 *  - Ein „play“ mit mehreren Titeln spielt sie in dieser Reihenfolge, ohne Lücke.
 *  - Gehen dem Player die Titel aus, sucht Spotify sich selbst etwas (Autoplay) – drei
 *    Minuten lang etwas, das sich niemand gewünscht hat.
 *  - GET /me/player antwortet verzögert: progress und Titel können Sekunden alt sein
 *    ($lagSeconds). Genau daran hat sich die Büchse verschluckt.
 *
 * $heard ist der Mitschnitt: ein Eintrag pro gehörter Sekunde, in der Reihenfolge, in der sie
 * aus den Boxen kam. Darin steht am Ende, ob der Abend funktioniert hat.
 */
final class SpotifyPlayerSimulator implements SpotifyApiInterface
{
    /** Was Spotify von sich aus spielt, wenn ihm die Titel ausgehen. */
    public const AUTOPLAY_URI = 'spotify:track:autoplay00000000';

    /** Ein Titel aus der Fallback-Playlist. */
    public const FALLBACK_URI = 'spotify:track:fallback00000000';

    /** So alt ist die Antwort von GET /me/player. */
    public int $lagSeconds = 0;

    /**
     * Der Player vom 15.11.2026: Er lässt sich seinen Zusammenhang nicht ersetzen.
     *
     * Zwei Eigenheiten, beide im Prod-Log nachgemessen:
     *  - Ein „play“ mit Titeln wird quittiert und verworfen, solange er spielt. Nur aus dem
     *    Stand heraus (oder aus einer Playlist, deren Titel gerade endet) wirkt es.
     *  - Gehen ihm die Titel aus, hört er nicht auf und sucht sich auch nichts aus: Er beginnt
     *    den letzten Titel wieder.
     *
     * Einreihen und hineinspringen nimmt er an – darauf baut der Rückfall in PlaybackSync.
     */
    public bool $keepsItsOwnContext = false;

    /** @var string[] eine Sekunde Musik pro Eintrag */
    public array $heard = [];

    /** @var array<int, array<int, mixed>> */
    public array $calls = [];

    /** @var array<string, int> uri => durationMs */
    private array $durations = [
        self::AUTOPLAY_URI => 180_000,
        self::FALLBACK_URI => 180_000,
    ];

    /** @var array<string, TrackInfo> */
    private array $known = [];

    /** @var string[] was der Player der Reihe nach abspielt */
    private array $context = [];
    private int $index = 0;
    private int $progressMs = 0;
    private bool $playing = false;

    /** @var array<int, array{0: ?string, 1: int, 2: bool}> Zustand je verstrichener Sekunde */
    private array $answers = [];

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function know(TrackInfo ...$tracks): void
    {
        foreach ($tracks as $track) {
            $this->known[$track->uri] = $track;
            $this->durations[$track->uri] = $track->durationMs;
        }
    }

    /** Eine Sekunde Musik – und ein Zustand, den Spotify später beantworten kann. */
    public function tick(): void
    {
        if ($this->playing) {
            $uri = $this->context[$this->index] ?? null;
            if (null === $uri) {
                $this->playing = false;
            } else {
                $this->heard[] = $uri;
                $this->progressMs += 1_000;
                if ($this->progressMs >= ($this->durations[$uri] ?? 0)) {
                    $this->toNext();
                }
            }
        }

        $this->answers[] = [$this->context[$this->index] ?? null, $this->progressMs, $this->playing];
    }

    /** @return array<int, array{uri: string, seconds: int}> der Mitschnitt, zu Blöcken zusammengefasst */
    public function heardRuns(): array
    {
        $runs = [];
        foreach ($this->heard as $uri) {
            $last = array_key_last($runs);
            if (null !== $last && $runs[$last]['uri'] === $uri) {
                ++$runs[$last]['seconds'];

                continue;
            }
            $runs[] = ['uri' => $uri, 'seconds' => 1];
        }

        return $runs;
    }

    public function getPlaybackState(Host $host): ?PlaybackState
    {
        $this->calls[] = ['state'];

        $answer = [$this->context[$this->index] ?? null, $this->progressMs, $this->playing];
        if ([] !== $this->answers) {
            $at = \count($this->answers) - 1 - $this->lagSeconds;
            $answer = $this->answers[max(0, $at)];
        }

        [$uri, $progressMs, $playing] = $answer;

        // Der Zeitstempel kommt von uns, nicht von Spotify: Eine veraltete Antwort trägt
        // trotzdem die aktuelle Uhrzeit. Sonst könnte die Büchse den Rückstand herausrechnen,
        // und das kann sie in Wirklichkeit nicht.
        return new PlaybackState(
            deviceId: 'sim-device',
            deviceName: 'Simulator',
            isPlaying: $playing,
            progressMs: $progressMs,
            track: null === $uri ? null : $this->track($uri),
            fetchedAt: $this->clock->now(),
        );
    }

    /** @var array<string, string[]> Playlists dieses Kontos: Kennung => Titel */
    private array $playlists = [];

    public function createPlaylist(Host $host, string $name, string $description = ''): string
    {
        $this->calls[] = ['createPlaylist', $name];
        $id = 'pb-'.(\count($this->playlists) + 1);
        $this->playlists[$id] = [];

        return $id;
    }

    public function replacePlaylistTracks(Host $host, string $playlistId, array $uris): void
    {
        $this->calls[] = ['playlistTracks', $playlistId, array_values($uris)];
        $this->playlists[$playlistId] = array_values($uris);
    }

    public function startPlayback(Host $host, array $uris = [], ?string $contextUri = null, ?string $deviceId = null, ?int $offset = null): void
    {
        $this->calls[] = ['play', array_values($uris), $contextUri];

        // Die Eigenheit des Geräts vom 15.11.2026: Ein Zusammenhang aus einzelnen Titeln wird
        // verworfen, solange es spielt – ein Playlist-Zusammenhang nicht.
        if ($this->keepsItsOwnContext && $this->playing && [] !== $uris) {
            return; // quittiert und verworfen
        }

        $playlist = null === $contextUri ? null : ($this->playlists[str_replace('spotify:playlist:', '', $contextUri)] ?? null);

        if ([] !== $uris) {
            $this->context = array_values($uris);
        } elseif (null !== $playlist) {
            $this->context = $playlist;
        } elseif (null !== $contextUri) {
            // Eine fremde Playlist läuft von sich aus weiter; ein Titel daraus genügt hier.
            $this->context = [self::FALLBACK_URI];
        } else {
            return; // „weiterspielen“ ohne Angabe
        }

        if ([] === $this->context) {
            return;
        }

        $this->index = 0;
        $this->progressMs = 0;
        $this->playing = true;
    }

    public function skipToNext(Host $host, ?string $deviceId = null): void
    {
        $this->calls[] = ['next'];
        $this->toNext();
    }

    public function searchTracks(Host $host, string $query, int $limit = 10): array
    {
        return array_values($this->known);
    }

    public function getTrack(Host $host, string $id): ?TrackInfo
    {
        foreach ($this->known as $track) {
            if (str_ends_with($track->uri, ':'.$id)) {
                return $track;
            }
        }

        return null;
    }

    public function transferPlayback(Host $host, string $deviceId, bool $play = true): void
    {
        $this->calls[] = ['transfer', $deviceId, $play];
    }

    /**
     * Reiht ein – und zwar direkt hinter den laufenden Titel.
     *
     * Die Warteschlange des Kontos hat Vorrang vor dem Zusammenhang: Was dort liegt, läuft als
     * Nächstes, noch vor dem Rest der mitgegebenen Titel. Am Ende angehängt (so stand es hier
     * zuerst) landete ein „einreihen und hineinspringen“ beim falschen Titel.
     */
    public function addToQueue(Host $host, string $uri, ?string $deviceId = null): void
    {
        $this->calls[] = ['queue', $uri];
        array_splice($this->context, $this->index + 1, 0, [$uri]);
    }

    public function getQueue(Host $host): array
    {
        $queue = [];
        foreach (\array_slice($this->context, $this->index + 1) as $uri) {
            $queue[] = $this->track($uri);
        }

        return $queue;
    }

    public function getDevices(Host $host): array
    {
        return [['id' => 'sim-device', 'name' => 'Simulator', 'type' => 'Computer', 'is_active' => true, 'is_restricted' => false]];
    }

    /** Titel zu Ende: der nächste aus dem Zusammenhang – oder Spotifys eigene Wahl. */
    private function toNext(): void
    {
        ++$this->index;
        $this->progressMs = 0;

        if (!isset($this->context[$this->index])) {
            if ($this->keepsItsOwnContext) {
                // Dieser Player beginnt den letzten Titel wieder, statt aufzuhören.
                --$this->index;
                $this->playing = true;

                return;
            }

            $this->context = [self::AUTOPLAY_URI];
            $this->index = 0;
        }

        $this->playing = true;
    }

    private function track(string $uri): TrackInfo
    {
        return $this->known[$uri] ?? new TrackInfo(
            uri: $uri,
            title: self::AUTOPLAY_URI === $uri ? 'Autoplay' : 'Fallback',
            artists: 'Spotify',
            album: null,
            imageUrl: null,
            durationMs: $this->durations[$uri] ?? 180_000,
        );
    }
}
