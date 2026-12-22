<?php

declare(strict_types=1);

namespace App\Tests\Guards;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Source;

/**
 * Eigener Code löst keine Veraltet-Hinweise von Doctrine, Symfony und Twig aus. PHPUnit übersieht diese Hinweise, weil
 * sie im Code der Bibliotheken entstehen; im Betrieb füllen sie das Protokoll von control. Der Wächter sucht die
 * bekannten Auslöser im Quelltext und liest jede Vorlage mit Twig ein.
 */
final class DeprecationGuardTest extends KernelTestCase
{
    private const SORT_CALL = '/\b(?:addOrderBy|orderBy)\(\s*[^,()]+,\s*[\'"](?:ASC|DESC)[\'"]\s*\)|\bOrderBy\([^)]*[\'"](?:ASC|DESC)[\'"]/i';
    private const ERASE_CREDENTIALS = '/function\s+eraseCredentials\s*\(/';

    /** @return list<string> Fundstellen „Datei:Zeile“, an denen die Sortierrichtung als Zeichenkette steht */
    public static function findStringSortDirections(string $root): array
    {
        $found = [];
        foreach (self::files($root, 'php') as $path) {
            foreach (file($path, \FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
                if (preg_match(self::SORT_CALL, $line) === 1) {
                    $found[] = self::relative($root, $path).':'.($number + 1);
                }
            }
        }

        return $found;
    }

    /** @return list<string> Dateien, deren eraseCredentials() das Attribut #[\Deprecated] fehlt */
    public static function findEraseCredentialsWithoutAttribute(string $root): array
    {
        $found = [];
        foreach (self::files($root, 'php') as $path) {
            $code = (string) file_get_contents($path);
            if (preg_match(self::ERASE_CREDENTIALS, $code, $match, \PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            // Attribute stehen zwischen dem Ende der vorigen Methode oder Eigenschaft und der Signatur.
            $before = substr($code, 0, $match[0][1]);
            $start = max((int) strrpos($before, '}'), (int) strrpos($before, ';'), (int) strrpos($before, '{'));
            if (preg_match('/#\[\\\\?Deprecated\b/', substr($before, $start)) !== 1) {
                $found[] = self::relative($root, $path);
            }
        }

        return $found;
    }

    /**
     * @param iterable<Source> $sources
     *
     * @return list<string> Veraltet-Hinweise, die beim Einlesen der Vorlagen entstehen
     */
    public static function templateDeprecations(Environment $twig, iterable $sources): array
    {
        $found = [];
        $name = '';
        set_error_handler(static function (int $type, string $message) use (&$found, &$name): bool {
            $found[] = $name.': '.$message;

            return true;
        }, \E_USER_DEPRECATED | \E_DEPRECATED);
        try {
            foreach ($sources as $source) {
                $name = $source->getName();
                $twig->parse($twig->tokenize($source));
            }
        } finally {
            restore_error_handler();
        }

        return $found;
    }

    public function testQueriesPassTheSortDirectionAsEnum(): void
    {
        self::assertSame([], self::findStringSortDirections(\dirname(__DIR__, 2).'/src'), 'Diese Stellen übergeben die Sortierrichtung als Zeichenkette. Nutze \SortDirection::Ascending oder \SortDirection::Descending.');
    }

    public function testEmptyEraseCredentialsCarriesTheDeprecatedAttribute(): void
    {
        self::assertSame([], self::findEraseCredentialsWithoutAttribute(\dirname(__DIR__, 2).'/src'), 'Diesen Klassen fehlt #[\Deprecated] an eraseCredentials(); Symfony meldet sie sonst bei jeder Anfrage als veraltet.');
    }

    public function testTemplatesParseWithoutDeprecations(): void
    {
        $root = \dirname(__DIR__, 2).'/templates';
        $sources = [];
        foreach (self::files($root, 'twig') as $path) {
            $sources[] = new Source((string) file_get_contents($path), self::relative($root, $path), $path);
        }
        self::assertNotSame([], $sources, 'Unter templates/ liegen Vorlagen.');

        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');
        self::assertSame([], self::templateDeprecations($twig, $sources), 'Diese Vorlagen nutzen veraltete Schreibweisen von Twig.');
    }

    public function testGuardDetectsEachKindOfDeprecation(): void
    {
        $dir = sys_get_temp_dir().'/deprecation-guard-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/Query.php', "<?php\n\$qb->orderBy('e.at', 'DESC')->addOrderBy('e.id', \"asc\");\n\$qb->orderBy('e.at', \\SortDirection::Descending);\n#[ORM\\OrderBy(['id' => 'ASC'])]\n\$repository->findBy([], ['slug' => 'ASC']);\n");
        file_put_contents($dir.'/Plain.php', "<?php class Plain {\n    public function getRoles(): array { return []; }\n\n    public function eraseCredentials(): void\n    {\n    }\n}\n");
        file_put_contents($dir.'/Marked.php', "<?php class Marked {\n    public function getRoles(): array { return []; }\n\n    /** Nichts zu löschen. */\n    #[\\Deprecated('Seit Symfony 7.3 gibt es nichts mehr zu löschen.')]\n    public function eraseCredentials(): void\n    {\n    }\n}\n");
        try {
            self::assertSame(['Query.php:2', 'Query.php:4'], self::findStringSortDirections($dir));
            self::assertSame(['Plain.php'], self::findEraseCredentialsWithoutAttribute($dir));
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }

        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');
        $nested = new Source('{% autoescape false %}{% macro chain() %}x{% endmacro %}{% endautoescape %}', 'nested.twig');
        $root = new Source('{% macro chain() %}{% autoescape false %}x{% endautoescape %}{% endmacro %}', 'root.twig');
        $found = self::templateDeprecations($twig, [$nested, $root]);
        self::assertCount(1, $found);
        self::assertStringStartsWith('nested.twig: ', $found[0]);
        self::assertStringContainsString('"macro" tag', $found[0]);
    }

    /** @return list<string> */
    private static function files(string $root, string $extension): array
    {
        $paths = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && $file->getExtension() === $extension) {
                $paths[] = $file->getPathname();
            }
        }
        sort($paths);

        return $paths;
    }

    private static function relative(string $root, string $path): string
    {
        return str_replace('\\', '/', substr($path, \strlen($root) + 1));
    }
}
