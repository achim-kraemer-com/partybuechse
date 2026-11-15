<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * party.queue_fallback: Dieser Player nimmt kein „play“ mit Titeln an.
 *
 * Am 15.11.2026 verwarf das Gerät des Hosts jedes PUT /me/player/play mit uris, sobald es auf
 * einem Zusammenhang aus einzelnen Titeln stand – quittiert mit 204, und statt zu wechseln
 * begann es den letzten Titel wieder. Aus einer Playlist heraus wirkte dasselbe Kommando jedes
 * Mal. Angekommen ist POST /me/player/queue, das seine Daten in der Query trägt, mit
 * anschliessendem /me/player/next.
 *
 * Ohne diesen Vermerk kostete jeder Wechsel drei Versuche und zwölf Sekunden, in denen der
 * vorherige Titel von vorn lief: Nach einem geglückten Start über die Warteschlange stand das
 * Zählwerk der Fehlversuche wieder auf null, und der nächste Wechsel probierte es erneut mit
 * „play“.
 */
final class Version20261115170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'party.queue_fallback: Wünsche über die Warteschlange, wenn der Player kein „play“ annimmt';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE party ADD COLUMN queue_fallback BOOLEAN NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('party')->dropColumn('queue_fallback');
    }
}
