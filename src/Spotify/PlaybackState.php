<?php

declare(strict_types=1);

namespace App\Spotify;

/**
 * Snapshot of the host's Spotify player (GET /me/player).
 */
final class PlaybackState
{
    public function __construct(
        public readonly ?string $deviceId,
        public readonly ?string $deviceName,
        public readonly bool $isPlaying,
        public readonly int $progressMs,
        public readonly ?TrackInfo $track,
        public readonly \DateTimeImmutable $fetchedAt,
        /**
         * „off“, „track“ oder „context“ – und „track“ ist der Grund für diese Eigenschaft.
         *
         * Steht am Player „Titel wiederholen“, spielt er denselben Titel endlos und nimmt
         * jeden Startbefehl mit 204 an, ohne ihn auszuführen. Am 14.11.2026 lief so dieselben
         * 150 Sekunden immer wieder, und die Büchse übernahm im Takt des Titels, ohne dass sich
         * etwas änderte.
         */
        public readonly ?string $repeatState = null,
        public readonly bool $shuffleState = false,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function fromApi(array $payload, \DateTimeImmutable $fetchedAt): self
    {
        $item = $payload['item'] ?? null;

        return new self(
            deviceId: isset($payload['device']['id']) ? (string) $payload['device']['id'] : null,
            deviceName: isset($payload['device']['name']) ? (string) $payload['device']['name'] : null,
            isPlaying: (bool) ($payload['is_playing'] ?? false),
            progressMs: (int) ($payload['progress_ms'] ?? 0),
            track: \is_array($item) && !empty($item['uri']) ? TrackInfo::fromApi($item) : null,
            fetchedAt: $fetchedAt,
            repeatState: isset($payload['repeat_state']) ? (string) $payload['repeat_state'] : null,
            shuffleState: (bool) ($payload['shuffle_state'] ?? false),
        );
    }

    /** Spielt der Player denselben Titel endlos? Dann kann die Büchse keinen anderen starten. */
    public function repeatsOneTrack(): bool
    {
        return 'track' === $this->repeatState;
    }

    public function remainingMs(): ?int
    {
        if (null === $this->track) {
            return null;
        }

        return max(0, $this->track->durationMs - $this->progressMs);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'deviceName' => $this->deviceName,
            'isPlaying' => $this->isPlaying,
            'progressMs' => $this->progressMs,
            'track' => $this->track?->toArray(),
            'repeatState' => $this->repeatState,
            'fetchedAt' => $this->fetchedAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
