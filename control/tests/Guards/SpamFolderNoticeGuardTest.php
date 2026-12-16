<?php

declare(strict_types=1);

namespace App\Tests\Guards;

use PHPUnit\Framework\TestCase;

/**
 * Jede Meldung, die eine Mail ankündigt, nennt den Spam-Ordner. Der Wächter sucht solche Texte in Code, Vorlagen und Oberfläche.
 */
final class SpamFolderNoticeGuardTest extends TestCase
{
    private const PATTERN = '/(Mail|E-Mail)[^.\n]{0,60}(geschickt|verschickt|zugeschickt|unterwegs|senden wir|schicken wir|erhältst|bekommst)/iu';
    private const MARKERS = ['SpamFolderNotice', 'spam_folder_notice', 'MailSentNotice', 'spamFolderNotice'];

    /** @return list<string> Dateien mit Ankündigung ohne Hinweis */
    public static function findViolations(string $root): array
    {
        $violations = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!preg_match('/\.(php|twig|vue|ts)$/', $file->getFilename()) || str_contains($file->getPathname(), 'node_modules') || str_ends_with($file->getFilename(), '.test.ts')) {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            if (!preg_match(self::PATTERN, $content)) {
                continue;
            }
            foreach (self::MARKERS as $marker) {
                if (str_contains($content, $marker)) {
                    continue 2;
                }
            }
            $violations[] = $file->getPathname();
        }

        return $violations;
    }

    public function testEveryMailAnnouncementCarriesSpamFolderNotice(): void
    {
        $root = \dirname(__DIR__, 2);
        $violations = [];
        foreach (['src', 'templates', 'frontend/src'] as $dir) {
            if (is_dir($root.'/'.$dir)) {
                $violations = [...$violations, ...self::findViolations($root.'/'.$dir)];
            }
        }
        self::assertSame([], $violations, "Diese Dateien kündigen eine Mail an, ohne auf den Spam-Ordner hinzuweisen. Nutze SpamFolderNotice::append() oder <MailSentNotice>.");
    }

    public function testGuardDetectsMissingNotice(): void
    {
        $dir = sys_get_temp_dir().'/spam-guard-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/Example.php', "<?php return 'Wir haben dir eine Mail geschickt.';");
        file_put_contents($dir.'/Fine.php', "<?php return \\App\\Shared\\Mail\\SpamFolderNotice::append('Wir haben dir eine Mail geschickt.');");
        try {
            $violations = self::findViolations($dir);
            self::assertCount(1, $violations);
            self::assertStringEndsWith('Example.php', $violations[0]);
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }
    }
}
