<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Host;
use App\Entity\Suggestion;
use App\Spotify\SpotifyApiException;
use App\Spotify\SpotifyApiInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Die Playlist, aus der die Partybüchse spielt – eine pro Spotify-Konto, immer neu beschrieben.
 *
 * Warum überhaupt eine Playlist? Weil der Player des Hosts am 15.11.2026 jedes
 * „PUT /me/player/play“ mit einzelnen Titeln (uris) verwarf, solange er spielte: Spotify
 * quittierte mit 204, und statt zu wechseln begann das Gerät den letzten Titel wieder. Denselben
 * Aufruf mit einem Playlist-Zusammenhang (context_uri) nahm es im selben Zustand an – gemessen
 * an der Fallback-Playlist, die mitten im Betrieb anlief.
 *
 * Also schreibt die Büchse die Rangliste in eine eigene, private Playlist und spielt diese. Das
 * ist nicht Spotifys Warteschlange: Dieser Inhalt gehört der Büchse, sie ersetzt ihn vollständig
 * (ein PUT pro Start), und es bleibt nichts darin liegen, was in der nächsten Party anläuft.
 *
 * Fehlt dem Token die Berechtigung „playlist-modify-private“ – so ist es bei jedem Token, das
 * vor dieser Erweiterung erteilt wurde –, antwortet Spotify mit 403. Dann merkt sich der Host
 * das und es bleibt beim alten Weg, bis er Spotify neu verbindet.
 */
class WishPlaylist
{
    public const NAME = 'Partybüchse';

    public const DESCRIPTION = 'Wird von der Partybüchse beschrieben: die Wunschliste der laufenden Party. Eigene Änderungen gehen beim nächsten Titelwechsel verloren.';

    public function __construct(
        private readonly SpotifyApiInterface $spotify,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Schreibt diese Wünsche in die Playlist des Hosts und gibt deren URI zurück.
     *
     * Null heisst: Dieser Weg steht nicht zur Verfügung – dann gilt der alte.
     *
     * @param Suggestion[] $wishes der erste läuft als Nächstes
     */
    public function fill(Host $host, array $wishes): ?string
    {
        if ([] === $wishes || $host->isWishPlaylistRefused()) {
            return null;
        }

        $uris = array_values(array_unique(array_map(
            static fn (Suggestion $wish): string => $wish->getSpotifyUri(),
            array_values($wishes),
        )));

        try {
            $id = $host->getWishPlaylistId() ?? $this->create($host);
            $this->spotify->replacePlaylistTracks($host, $id, $uris);
        } catch (SpotifyApiException $e) {
            return $this->giveUp($host, $e);
        } catch (\Throwable $e) {
            // Zeitüberschreitung, Netz weg: Diesmal nichts, aber kein Grund, den Weg
            // aufzugeben. Der Startbefehl geht gleich einzeln hinaus.
            $this->logger->warning('Could not write the wish playlist this time', [
                'host' => $host->getSpotifyUserId(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return 'spotify:playlist:'.$id;
    }

    private function create(Host $host): string
    {
        $id = $this->spotify->createPlaylist($host, self::NAME, self::DESCRIPTION);
        $host->setWishPlaylistId($id);
        $this->entityManager->flush();

        return $id;
    }

    /**
     * Spotify gibt die Playlist nicht her. Warum, entscheidet, ob es einen zweiten Versuch wert ist.
     */
    private function giveUp(Host $host, SpotifyApiException $e): ?string
    {
        // 404: Die Playlist gab es, und der Host hat sie gelöscht. Dann legt der nächste
        // Durchgang eine neue an – das ist kein Grund, den Weg aufzugeben.
        if (404 === $e->statusCode && null !== $host->getWishPlaylistId()) {
            $this->logger->notice('The wish playlist is gone, a new one will be created', [
                'host' => $host->getSpotifyUserId(),
                'playlist' => $host->getWishPlaylistId(),
            ]);
            $host->setWishPlaylistId(null);
            $this->entityManager->flush();

            return null;
        }

        // Eine fehlende Berechtigung ändert sich erst mit einer neuen Anmeldung. Jeden
        // Durchgang dagegen zu laufen hiesse, Spotifys Kontingent für eine Antwort zu
        // verbrennen, die feststeht.
        if (\in_array($e->statusCode, [401, 403], true)) {
            $this->logger->warning('Spotify refuses the wish playlist, falling back to single tracks', [
                'host' => $host->getSpotifyUserId(),
                'status' => $e->statusCode,
                'error' => $e->getMessage(),
            ]);
            $host->refuseWishPlaylist();
            $this->entityManager->flush();

            return null;
        }

        // Alles andere kann vorübergehen – eine Drosselung (429), ein Fehler bei Spotify. Das
        // darf den Weg nicht dauerhaft abschalten: Dann liefe die Party den Rest des Abends
        // über die Krücke, obwohl die Playlist längst wieder ginge.
        $this->logger->warning('The wish playlist did not work this time', [
            'host' => $host->getSpotifyUserId(),
            'status' => $e->statusCode,
            'error' => $e->getMessage(),
        ]);

        return null;
    }
}
