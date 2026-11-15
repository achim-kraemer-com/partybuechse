<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * host.wish_playlist_id und host.wish_playlist_refused: die Playlist, aus der gespielt wird.
 *
 * Der Player des Hosts verwarf am 15.11.2026 jedes „play“ mit einzelnen Titeln (uris), solange
 * er spielte – quittiert mit 204, und statt zu wechseln begann er den letzten Titel wieder.
 * Einen Playlist-Zusammenhang (context_uri) nahm derselbe Player im selben Zustand an, auch
 * während er spielte (nachgemessen an der Fallback-Playlist).
 *
 * Deshalb schreibt die Büchse die Rangliste jetzt in eine eigene, private Playlist und spielt
 * diese. In wish_playlist_id steht, welche es ist; wish_playlist_refused hält fest, dass
 * Spotify sie nicht hergibt – das ist bei jedem Token so, das vor dieser Erweiterung erteilt
 * wurde, denn ihm fehlt „playlist-modify-private“. Dann bleibt es beim alten Weg, bis der Host
 * Spotify neu verbindet.
 */
final class Version20261115190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'host.wish_playlist_id und host.wish_playlist_refused: Wünsche aus einer eigenen Playlist starten';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE host ADD COLUMN wish_playlist_id VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE host ADD COLUMN wish_playlist_refused BOOLEAN NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $host = $schema->getTable('host');
        $host->dropColumn('wish_playlist_id');
        $host->dropColumn('wish_playlist_refused');
    }
}
