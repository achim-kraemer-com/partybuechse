<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Host;
use App\Repository\HostRepository;
use App\Repository\PartyRepository;
use App\Repository\SuggestionRepository;
use App\Service\WishPlaylist;
use App\Spotify\PlaybackState;
use App\Spotify\SpotifyApiException;
use App\Spotify\SpotifyApiInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fragt Spotify, was die Partybüchse dort vorfindet – und ob ein Startbefehl ankommt.
 *
 * Gebaut für den Fall, der im Log nur als „Start nicht angekommen“ steht: Spotify quittiert
 * PUT /me/player/play, und gespielt wird trotzdem nichts. Aus dem Log allein ist nicht zu sehen,
 * welches Gerät gemeint war und was es ist – ein Lautsprecher, der über Spotify Connect nur
 * zuhört ("is_restricted"), nimmt Befehle an und führt sie nie aus.
 *
 *     php bin/console app:spotify:doctor                       # nur lesen: Geräte, Wiedergabestand
 *     php bin/console app:spotify:doctor --play -v             # Top-Wunsch starten und nachsehen
 *     php bin/console app:spotify:doctor --play --no-device    # ohne device_id
 *     php bin/console app:spotify:doctor --play --transfer     # erst übergeben, dann starten
 *     php bin/console app:spotify:doctor --play --queue        # einreihen statt starten
 *
 * Tokens stehen hier nie, nur ihre Laufzeit.
 */
#[AsCommand(
    name: 'app:spotify:doctor',
    description: 'Zeigt Geräte und Wiedergabestand des Spotify-Kontos und prüft, ob Startbefehle ankommen.',
)]
class SpotifyDoctorCommand extends Command
{
    /** So lange wird dem Player nach einem Startbefehl standardmässig Zeit gegeben. */
    private const WAIT_SECONDS = 4;

    public function __construct(
        private readonly SpotifyApiInterface $spotify,
        private readonly HostRepository $hosts,
        private readonly PartyRepository $parties,
        private readonly SuggestionRepository $suggestions,
        private readonly ClockInterface $clock,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'play',
            'p',
            InputOption::VALUE_OPTIONAL,
            'Einen Titel starten und nachsehen, ob er anläuft (ohne Wert: der Top-Wunsch der laufenden Party)',
            false,
        );
        $this->addOption(
            'no-device',
            null,
            InputOption::VALUE_NONE,
            'Auch den Rückfall weglassen: keine Übergabe, wenn Spotify kein aktives Gerät meldet',
        );
        $this->addOption(
            'queue',
            null,
            InputOption::VALUE_NONE,
            'Statt zu starten einreihen (POST /me/player/queue) und die Warteschlange auslesen',
        );
        $this->addOption(
            'probe',
            null,
            InputOption::VALUE_NONE,
            'Prüfen, ob der Körper eines Schreibaufrufs bei Spotify ankommt (ändert nichts an der Wiedergabe)',
        );
        $this->addOption(
            'playlist',
            null,
            InputOption::VALUE_NONE,
            'Die Wunsch-Playlist anlegen und melden, was Spotify dazu sagt (ändert nichts an der Wiedergabe)',
        );
        $this->addOption(
            'transfer',
            't',
            InputOption::VALUE_NONE,
            'Die Wiedergabe vor dem Start ausdrücklich an das Gerät übergeben (PUT /me/player)',
        );
        $this->addOption(
            'wait',
            'w',
            InputOption::VALUE_REQUIRED,
            'Sekunden, die der Player nach dem Startbefehl bekommt',
            (string) self::WAIT_SECONDS,
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $party = $this->parties->findActive()[0] ?? null;
        $host = $party?->getHost() ?? $this->hosts->findLatest();
        if (null === $host) {
            $io->error('Kein Spotify-Konto verbunden.');

            return Command::FAILURE;
        }

        $io->section('Konto und Party');
        $io->definitionList(
            ['Spotify-Konto' => $host->getSpotifyUserId()],
            ['Token läuft ab' => $host->getTokenExpiresAt()->format('Y-m-d H:i:s T')],
            ['Laufende Party' => null === $party ? 'keine' : sprintf('%s (%s)', $party->getName(), $party->getCode())],
        );

        try {
            $this->showDevices($io, $host);
            $before = $this->showState($io, $host, 'Wiedergabestand');

            if ($input->getOption('probe')) {
                return $this->probeBody($io, $host);
            }

            if ($input->getOption('playlist')) {
                return $this->probePlaylist($io, $host);
            }

            $play = $input->getOption('play');
            if (false === $play) {
                $io->comment('Nur gelesen. Mit --play startet die Diagnose einen Titel.');

                return Command::SUCCESS;
            }

            $uri = \is_string($play) && '' !== $play
                ? $play
                : (null === $party ? null : $this->suggestions->findTopOpen($party)?->getSpotifyUri());
            if (null === $uri) {
                $io->error('Kein Titel zum Starten: --play=spotify:track:… angeben.');

                return Command::FAILURE;
            }

            $wait = max(0, (int) $input->getOption('wait'));

            $io->section('Startbefehl');

            $deviceId = $input->getOption('no-device') ? null : $before?->deviceId;

            if ($input->getOption('queue')) {
                return $this->queueInstead($io, $host, $uri, $deviceId, $wait);
            }

            if ($input->getOption('transfer')) {
                if (null === $before?->deviceId) {
                    $io->error('Ohne Gerät gibt es nichts zu übergeben.');

                    return Command::FAILURE;
                }
                $io->text(sprintf('PUT /me/player (Übergabe an %s, play: true)', $before->deviceName ?? '(unbekannt)'));
                $this->spotify->transferPlayback($host, $before->deviceId);
                $io->text('Übergabe ohne Fehler angenommen.');
            }

            // Der Aufruf selbst nennt kein Gerät mehr (siehe SpotifyClient::startPlayback);
            // die Kennung ist nur noch der Rückfall, wenn Spotify kein aktives Gerät meldet.
            $io->text(sprintf(
                'PUT /me/player/play mit %s an das aktive Gerät%s',
                $uri,
                null === $deviceId ? '' : sprintf(' (Rückfall: Übergabe an %s)', $before?->deviceName ?? '(unbekannt)'),
            ));
            $this->spotify->startPlayback($host, [$uri], null, $deviceId);
            $io->text('Spotify hat den Befehl ohne Fehler angenommen.');

            if ($wait > 0) {
                sleep($wait);
            }
            $after = $this->showState($io, $host, sprintf('Wiedergabestand %d Sekunden später', $wait));

            if ($after?->track?->uri === $uri) {
                $io->success('Der Titel läuft. Startbefehle kommen auf diesem Gerät an.');

                return Command::SUCCESS;
            }

            $io->warning('Der Titel läuft nicht. Spotify hat den Befehl angenommen und nicht ausgeführt – genau der Fall aus dem Log.');
            $io->text('Gegenprobe: --transfer (erst übergeben, dann starten) und --queue (einreihen statt starten).');

            return Command::FAILURE;
        } catch (SpotifyApiException $e) {
            $io->error(sprintf('Spotify: %s (HTTP %s)', $e->getMessage(), $e->statusCode ?? '?'));

            return Command::FAILURE;
        }
    }

    /**
     * Legt die Wunsch-Playlist an und sagt, was Spotify dazu antwortet.
     *
     * Am 15.11.2026 blieb sie bei „403 Forbidden“, obwohl das Token
     * „playlist-modify-private“ nachweislich trug (im Log: granted, missing: []). Diese Probe
     * macht den Aufruf allein und zeigt die Antwort – und sie hebt den Vermerk auf, mit dem
     * sich der Host die Absage gemerkt hat, damit überhaupt noch einmal gefragt wird.
     */
    private function probePlaylist(SymfonyStyle $io, Host $host): int
    {
        $io->section('Wunsch-Playlist');
        $io->definitionList(
            ['Konto in der Datenbank' => $host->getSpotifyUserId()],
            ['Playlist bisher' => $host->getWishPlaylistId() ?? '(keine)'],
            ['Abgelehnt vermerkt' => $host->isWishPlaylistRefused() ? 'ja' : 'nein'],
        );

        $host->forgetWishPlaylist();
        $this->entityManager->flush();

        $io->text(sprintf('POST /users/%s/playlists', $host->getSpotifyUserId()));

        try {
            $id = $this->spotify->createPlaylist($host, WishPlaylist::NAME, WishPlaylist::DESCRIPTION);
        } catch (SpotifyApiException $e) {
            $io->warning(sprintf('Mit Beschreibung: HTTP %s – %s', $e->statusCode ?? '?', $e->getMessage()));

            // Gegenprobe mit dem kürzesten Körper, den Spotify annimmt: nur ein Name.
            $io->text('POST /users/…/playlists nur mit {"name":…,"public":false}');

            try {
                $id = $this->spotify->createPlaylist($host, WishPlaylist::NAME);
            } catch (SpotifyApiException $second) {
                $io->error(sprintf('Auch ohne Beschreibung: HTTP %s – %s', $second->statusCode ?? '?', $second->getMessage()));
                $io->text('Dann liegt es nicht am Aufruf. Die Begründung steht als „body“ in var/log/prod-*.log.');
                $io->text('Ausweg: eine Playlist in Spotify selbst anlegen und ihre Adresse in der Host-Ansicht eintragen.');

                return Command::FAILURE;
            }
        }

        $host->setWishPlaylistId($id);
        $this->entityManager->flush();

        $io->success(sprintf('Playlist angelegt: %s. Die Partybüchse spielt ab jetzt daraus.', $id));

        return Command::SUCCESS;
    }

    /**
     * Kommt der Körper eines Schreibaufrufs überhaupt bei Spotify an?
     *
     * Die Frage stellt sich, weil zwei Sorten Befehl sich verschieden verhalten: Was seine
     * Daten in der Query trägt (POST /me/player/queue?uri=…), kommt an. Was sie im Körper
     * trägt (PUT /me/player/play mit {"uris":…}, PUT /me/player mit {"device_ids":…}), wird mit
     * 204 quittiert und hat keine Wirkung – und ein play OHNE Körper heisst bei Spotify
     * „weiterspielen“. Genau so sah es am 14.11.2026 jedes Mal aus.
     *
     * Die Probe übergibt an ein erfundenes Gerät. Kommt der Körper an, antwortet Spotify mit
     * 404: Dieses Gerät kennt es nicht. Kommt er nicht an, sieht Spotify einen leeren Aufruf
     * und antwortet anders. Die Wiedergabe kann das nicht verändern – das Gerät gibt es nicht.
     */
    private function probeBody(SymfonyStyle $io, Host $host): int
    {
        $invented = str_repeat('0', 40);

        $io->section('Körper-Probe');
        $io->text(sprintf('PUT /me/player mit {"device_ids":["%s…"],"play":false}', mb_substr($invented, 0, 8)));

        try {
            $this->spotify->transferPlayback($host, $invented, false);
        } catch (SpotifyApiException $e) {
            if (404 === $e->statusCode) {
                $io->success('404 – Spotify kennt dieses Gerät nicht. Der Körper kommt also an.');

                return Command::SUCCESS;
            }

            $io->warning(sprintf('HTTP %s: %s', $e->statusCode ?? '?', $e->getMessage()));
            $io->text('Kein 404 auf ein erfundenes Gerät: Spotify hat die Kennung nicht gesehen.');

            return Command::FAILURE;
        }

        $io->warning('Spotify hat die Übergabe an ein erfundenes Gerät angenommen.');
        $io->text('Dann hat es die Kennung nie gelesen – der Körper des Aufrufs kommt nicht an.');
        $io->text('Damit ist jedes „play“ mit Titeln für Spotify ein leeres „weiterspielen“.');

        return Command::FAILURE;
    }

    /**
     * Die Gegenprobe: Reiht den Titel ein, statt ihn zu starten.
     *
     * Kommt er in der Warteschlange an, nimmt der Player Befehle entgegen – dann liegt es
     * ausschliesslich am „play“. Kommt er nicht an, verwirft Spotify jeden Schreibbefehl.
     */
    private function queueInstead(SymfonyStyle $io, Host $host, string $uri, ?string $deviceId, int $wait): int
    {
        $io->section('Einreihen');
        $io->text(sprintf('POST /me/player/queue mit %s%s', $uri, null === $deviceId ? ' ohne device_id' : ''));
        $this->spotify->addToQueue($host, $uri, $deviceId);
        $io->text('Spotify hat den Befehl ohne Fehler angenommen.');

        if ($wait > 0) {
            sleep($wait);
        }

        $queue = $this->spotify->getQueue($host);
        $io->section('Warteschlange');
        if ([] === $queue) {
            $io->text('(leer)');
        }
        foreach (\array_slice($queue, 0, 5) as $i => $track) {
            $io->text(sprintf('%d. %s – %s', $i + 1, $track->title, $track->artists));
        }

        foreach ($queue as $track) {
            if ($track->uri === $uri) {
                $io->success('Der Titel steht in der Warteschlange. Schreibbefehle kommen an.');

                return Command::SUCCESS;
            }
        }

        $io->warning('Der Titel steht nicht in der Warteschlange. Auch das Einreihen verpufft.');

        return Command::FAILURE;
    }

    private function showDevices(SymfonyStyle $io, Host $host): void
    {
        $devices = $this->spotify->getDevices($host);

        $io->section('Geräte');
        if ([] === $devices) {
            $io->warning('Spotify meldet kein einziges Gerät. Dann kann kein Startbefehl ankommen.');

            return;
        }

        $rows = [];
        foreach ($devices as $device) {
            $rows[] = [
                $device['name'],
                $device['type'],
                $device['is_active'] ? 'aktiv' : '–',
                $device['is_restricted'] ? 'nimmt keine Befehle an' : 'steuerbar',
                '…'.mb_substr($device['id'], -6),
            ];
        }
        $io->table(['Gerät', 'Art', 'Aktiv', 'Steuerbar', 'Kennung'], $rows);
    }

    private function showState(SymfonyStyle $io, Host $host, string $title): ?PlaybackState
    {
        $state = $this->spotify->getPlaybackState($host);

        $io->section($title);
        if (null === $state) {
            $io->warning('Kein aktives Gerät (Spotify antwortet mit 204).');

            return null;
        }

        $io->definitionList(
            ['Gerät' => $state->deviceName ?? '(unbekannt)'],
            ['Spielt' => $state->isPlaying ? 'ja' : 'nein'],
            ['Titel' => null === $state->track ? '(keiner)' : sprintf('%s – %s', $state->track->title, $state->track->artists)],
            ['URI' => $state->track?->uri ?? '–'],
            ['Position' => sprintf('%d s von %d s', (int) ($state->progressMs / 1000), (int) (($state->track?->durationMs ?? 0) / 1000))],
            ['Rest' => null === $state->remainingMs() ? '–' : sprintf('%d ms', $state->remainingMs())],
            // „Titel wiederholen“ erklärt den Fall, in dem der Player jeden Startbefehl
            // annimmt und denselben Titel weiterspielt.
            ['Wiederholen' => $state->repeatState ?? '(unbekannt)'],
            ['Zufall' => $state->shuffleState ? 'ja' : 'nein'],
            ['Gelesen um' => $this->clock->now()->format('H:i:s')],
        );

        return $state;
    }
}
