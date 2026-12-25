<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Shared\Application\UniqueConflicts;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Events;

/** Kommen zwei gleiche Anfragen gleichzeitig an, bekommt die zweite einen Hinweis statt eines Serverfehlers (Issue 196). */
final class UniqueConflictTest extends ApiTestCase
{
    private const SLUG = 'mp3-doppelt';

    /** Eindeutige Spalten, die kein Formular doppelt treffen kann: Zufallswerte und Tabellen, die nur Dienste füllen. */
    private const WITHOUT_MESSAGE = [
        'invitations_token_key',
        'password_resets_token_key',
        'login_links_token_key',
        'uniq_b9aca4e3b3bc57da', // report_shares.token_hash
        'uniq_80525fffc5b81ece', // stats_listener_keys.period
        'stats_connections_line_idx',
        'stats_hls_variants_variant_idx', // Namen der HLS-Qualitäten, gemerkt mit ON CONFLICT DO NOTHING
        'report_mails_unique', // legt nur die Planung an
        'uniq_7241eff5f37a13b', // report_recipients.token
    ];

    public function testTheLaterOfTwoSimultaneousRequestsGetsAConflict(): void
    {
        $this->login($this->createUser());
        $other = DriverManager::getConnection($this->service(Connection::class)->getParams());
        // Zwischen Prüfung und Speichern legt eine zweite, echte Verbindung denselben Eintrag an und schließt ab.
        $rival = new class($other, self::SLUG) {
            public int $calls = 0;

            public function __construct(private readonly Connection $other, private readonly string $slug)
            {
            }

            public function onFlush(): void
            {
                if (++$this->calls === 1) {
                    $this->other->executeStatement("INSERT INTO stream_templates SELECT (jsonb_populate_record(t, jsonb_build_object('id', gen_random_uuid(), 'slug', CAST(? AS text)))).* FROM stream_templates t LIMIT 1", [$this->slug]);
                }
            }
        };
        $this->em()->getEventManager()->addEventListener(Events::onFlush, $rival);
        $input = ['slug' => self::SLUG, 'label' => 'MP3 doppelt', 'codec' => 'mp3', 'bitrate' => 128, 'samplerate' => 44100, 'channels' => 2];
        try {
            $body = $this->json('POST', '/api/stream-templates', $input);
            self::assertSame(1, $rival->calls, json_encode($body, \JSON_THROW_ON_ERROR));
            $this->assertStatus(409);
            self::assertSame('slug_taken', $body['error']['code']);
            self::assertStringContainsString('gibt es schon', $body['error']['message']);
            self::assertStringContainsString('doppelt abgeschickt', $body['error']['message']);

            // Danach arbeitet derselbe Worker normal weiter und nennt den Konflikt schon bei der Prüfung.
            $body = $this->json('POST', '/api/stream-templates', $input);
            $this->assertStatus(409);
            self::assertSame('slug_taken', $body['error']['code']);
            self::assertSame(1, $rival->calls);
        } finally {
            $this->em()->getEventManager()->removeEventListener(Events::onFlush, $rival);
            $other->executeStatement('DELETE FROM stream_templates WHERE slug = ?', [self::SLUG]);
            $other->close();
        }
    }

    public function testEveryUniqueIndexHasAMessageOrIsListedAsUnreachable(): void
    {
        $indexes = $this->service(Connection::class)->executeQuery("SELECT i.relname FROM pg_index x JOIN pg_class i ON i.oid = x.indexrelid JOIN pg_class t ON t.oid = x.indrelid JOIN pg_namespace n ON n.oid = t.relnamespace WHERE n.nspname = 'public' AND x.indisunique AND NOT x.indisprimary AND NOT EXISTS (SELECT 1 FROM pg_inherits h WHERE h.inhrelid = x.indexrelid)")->fetchFirstColumn();

        self::assertEqualsCanonicalizing($indexes, [...array_keys(UniqueConflicts::MESSAGES), ...self::WITHOUT_MESSAGE]);
    }
}
