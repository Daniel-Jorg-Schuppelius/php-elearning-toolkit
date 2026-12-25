<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PackageExtractor.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace ELearningToolkit\Package;

use Throwable;
use ZipArchive;

/**
 * Entpackt ein Lernpaket sicher (SCORM mit `imsmanifest.xml`, cmi5 mit `cmi5.xml`).
 *
 * Die drei Gefahren beim Entpacken fremder Archive:
 *  1. **Zip-Slip**: Einträge wie `../../config/app.php` schreiben außerhalb des
 *     Zielordners. Ein solcher Eintrag verwirft das ganze Paket.
 *  2. **Ausführbarer Code**: Ein SCORM-Paket ist HTML, JavaScript und Medien.
 *     Bekannte Serverskripte und Serverkonfiguration werden ausgelassen. Die
 *     Liste ist eine zweite Schranke — der Zielordner gehört trotzdem außerhalb
 *     der Web-Wurzel, ausgeliefert als Datei.
 *  3. **Zip-Bomben**: Dateizahl, Einträge samt Ordnern, entpackte Größe und das
 *     Verhältnis zur Archivgröße sind gedeckelt.
 *
 * Geprüft wird immer der Pfad, unter dem geschrieben würde, nicht der Name im
 * Archiv. Alles, was das Inhaltsverzeichnis des Archivs verrät, ist geprüft,
 * bevor die erste Datei entsteht; danach wird blockweise geschrieben, der
 * Speicherbedarf hängt also nicht an der Größe der Dateien.
 *
 * Scheitert das Entpacken, bleibt nichts vom Paket zurück: Der Extractor
 * entfernt, was er im Zielordner angelegt hat, und einen neuen Zielordner gleich
 * mit. Fremde Dateien in einem vorhandenen Zielordner rührt er nicht an. Nur eine
 * gleichnamige Datei überschreibt er — sie gehört ab dann zum Paket.
 */
final class PackageExtractor {
    /** Nicht auszupackende Endungen — alles, was ein Server ausführen könnte. */
    public const FORBIDDEN_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'phtm', 'pht', 'phar', 'phps', 'inc',
        'shtml', 'shtm', 'stm', 'asp', 'aspx', 'asa', 'asax', 'ascx', 'ashx', 'asmx', 'cshtml', 'vbhtml',
        'jsp', 'jspx', 'jspf', 'cfm', 'cfml', 'cfc', 'cgi', 'fcgi', 'pl', 'py', 'rb', 'sh', 'bash',
        'bat', 'cmd', 'ps1', 'exe', 'dll', 'so', 'htaccess', 'htpasswd',
    ];

    /** Nicht auszupackende Dateinamen: Serverkonfiguration. Dateien mit Punkt am Anfang bleiben ohnehin draußen. */
    public const FORBIDDEN_NAMES = ['web.config', 'php.ini'];

    public const SCORM_DESCRIPTOR = 'imsmanifest.xml';

    public const CMI5_DESCRIPTOR = 'cmi5.xml';

    /** Bis zu dieser entpackten Größe zählt das Verhältnis zur Archivgröße nicht. */
    private const RATIO_FREE_BYTES = 64 * 1024 * 1024;

    /** Längster Pfad eines Eintrags; er begrenzt zugleich die Ordnertiefe. */
    private const MAX_PATH_BYTES = 2048;

    private const CHUNK_BYTES = 65536;

    /**
     * @param  int  $maxBytes  entpackte Bytes insgesamt
     * @param  int  $maxFiles  ausgepackte Dateien (ohne Ordner und ausgelassene Dateien)
     * @param  float|null  $maxRatio  Kompressionsverhältnis je Eintrag; ohne Vorgabe, weil einzelne Textdateien sich beliebig gut packen lassen
     * @param  int|null  $maxEntries  Dateien, Ordner und ausgelassene Einträge zusammen; null leitet die Grenze aus $maxFiles ab
     * @param  float|null  $maxArchiveRatio  entpackte Bytes je Byte des Archivs, geprüft ab 64 MB; null schaltet die Prüfung ab
     */
    public function __construct(
        private readonly int $maxBytes = 512 * 1024 * 1024,
        private readonly int $maxFiles = 5000,
        private readonly ?float $maxRatio = null,
        private readonly ?int $maxEntries = null,
        private readonly ?float $maxArchiveRatio = 100.0,
    ) {}

    /**
     * @param  string  $descriptor  Dateiname der Paketbeschreibung; gesucht wird die flachste Fundstelle
     *
     * @throws PackageException
     */
    public function extract(string $zipPath, string $targetDir, string $descriptor = self::SCORM_DESCRIPTOR): ExtractedPackage {
        if (!is_file($zipPath)) {
            throw new PackageException(PackageException::UNREADABLE, 'Das Paket existiert nicht.');
        }

        $zip = new ZipArchive;

        if (@$zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new PackageException(PackageException::UNREADABLE, 'Das Paket ließ sich nicht öffnen.');
        }

        try {
            [$directories, $files] = $this->plan($zip, $this->byteLimit((int) filesize($zipPath)));
            $descriptorPath = self::findDescriptor($files, $descriptor);

            return self::write($zip, $targetDir, $directories, $files, $descriptorPath);
        } finally {
            @$zip->close();
        }
    }

    /** Ist der Eintragsname eine Datei, die nicht ausgepackt werden darf? */
    public static function isForbidden(string $name): bool {
        $path = self::normalize($name);

        if ($path === null) {
            return true;
        }

        // Windows verwirft Punkte und Leerzeichen am Ende und liest hinter `:`
        // einen Datenstrom derselben Datei; Zeilenumbrüche am Ende übersieht `$`
        // in den Dateimustern mancher Server.
        $file = strtolower(self::nameOf($path));

        if (str_starts_with($file, '.')) {
            return true;
        }

        $file = rtrim(explode(':', $file, 2)[0], "\x00..\x20.");
        $dot = strrpos($file, '.');

        if ($dot === false) {
            return false;
        }

        $extension = substr($file, $dot + 1);

        return in_array($file, self::FORBIDDEN_NAMES, true)
            || in_array($extension, self::FORBIDDEN_EXTENSIONS, true)
            || preg_match('/^php\d+$/D', $extension) === 1;
    }

    /**
     * Prüft das Inhaltsverzeichnis, ohne etwas zu schreiben.
     *
     * @return array{list<string>, array<array-key, array{index: int, size: int, crc: int}>} Ordner (Eltern zuerst) und Dateien nach Zielpfad
     */
    private function plan(ZipArchive $zip, int $maxBytes): array {
        $maxEntries = $this->maxEntries ?? max(1000, 4 * $this->maxFiles);

        if ($zip->numFiles > $maxEntries) {
            throw new PackageException(PackageException::TOO_MANY_FILES, 'Das Paket enthält zu viele Einträge.');
        }

        $directories = [];
        $files = [];
        $skipped = 0;
        $bytes = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);

            if ($stat === false) {
                throw new PackageException(PackageException::UNREADABLE, 'Ein Eintrag des Pakets ist nicht lesbar.');
            }

            $path = self::normalize($stat['name']);

            if ($path === null) {
                throw new PackageException(PackageException::PATH_ESCAPE, 'Das Paket enthält einen Pfad außerhalb des Zielordners.');
            }

            if (strlen($path) > self::MAX_PATH_BYTES) {
                throw new PackageException(PackageException::UNREADABLE, 'Das Paket enthält einen überlangen Pfad.');
            }

            // Unter Windows gepackte Archive trennen mit `\`, auch am Ende eines Ordners.
            $isDirectory = str_ends_with($stat['name'], '/') || ($stat['size'] === 0 && str_ends_with($stat['name'], '\\'));

            if (!$isDirectory && ($path === '' || self::isForbidden($path))) {
                $skipped++;

                continue;
            }

            $parent = $isDirectory ? $path : self::parentOf($path);

            for ($end = strpos($parent, '/'); $end !== false; $end = strpos($parent, '/', $end + 1)) {
                $directories[substr($parent, 0, $end)] = true;
            }

            if ($parent !== '') {
                $directories[$parent] = true;
            }

            if (!$isDirectory) {
                // Bei doppelten Namen gilt der letzte Eintrag, wie beim Überschreiben.
                $bytes += $stat['size'] - ($files[$path]['size'] ?? 0);
                $files[$path] = ['index' => $index, 'size' => $stat['size'], 'crc' => $stat['crc']];

                if (count($files) > $this->maxFiles) {
                    throw new PackageException(PackageException::TOO_MANY_FILES, 'Das Paket enthält zu viele Dateien.');
                }

                if ($stat['size'] < 0 || $bytes > $maxBytes || $this->exceedsEntryRatio($stat['size'], $stat['comp_size'])) {
                    throw new PackageException(PackageException::TOO_LARGE, 'Das Paket überschreitet eine Grenze.');
                }
            }

            if (count($directories) + count($files) + $skipped > $maxEntries) {
                throw new PackageException(PackageException::TOO_MANY_FILES, 'Das Paket enthält zu viele Einträge.');
            }
        }

        if (array_intersect_key($directories, $files) !== []) {
            throw new PackageException(PackageException::UNREADABLE, 'Ein Name im Paket ist zugleich Datei und Ordner.');
        }

        return [array_map(strval(...), array_keys($directories)), $files];
    }

    /**
     * Die flachste Fundstelle gewinnt; eine zweite tief im Paket ist Beiwerk.
     * Liegen mehrere gleich tief, gilt die genaue Schreibweise. Bleibt es dann
     * mehrdeutig, wird nicht geraten.
     *
     * @param  array<array-key, array{index: int, size: int, crc: int}>  $files
     */
    private static function findDescriptor(array $files, string $descriptor): string {
        $candidates = [];

        foreach (array_map(strval(...), array_keys($files)) as $path) {
            if (strcasecmp(self::nameOf($path), $descriptor) === 0) {
                $candidates[substr_count($path, '/')][] = $path;
            }
        }

        if ($candidates === []) {
            throw new PackageException(PackageException::MANIFEST_MISSING, 'Im Paket fehlt die ' . $descriptor . '.');
        }

        $candidates = $candidates[min(array_keys($candidates))];
        $exact = array_values(array_filter($candidates, static fn (string $path): bool => self::nameOf($path) === $descriptor));
        $candidates = $exact !== [] ? $exact : $candidates;

        if (count($candidates) > 1) {
            throw new PackageException(PackageException::MANIFEST_AMBIGUOUS, 'Das Paket enthält mehrere gleichrangige ' . $descriptor . '.');
        }

        if ($files[$candidates[0]]['size'] > DescriptorXml::MAX_BYTES) {
            throw new PackageException(PackageException::TOO_LARGE, 'Die ' . $descriptor . ' ist zu groß.');
        }

        return $candidates[0];
    }

    /**
     * @param  list<string>  $directories
     * @param  array<array-key, array{index: int, size: int, crc: int}>  $files
     */
    private static function write(ZipArchive $zip, string $targetDir, array $directories, array $files, string $descriptorPath): ExtractedPackage {
        $created = self::createDirectory($targetDir) ? [$targetDir] : [];
        $written = [];

        try {
            $root = realpath($targetDir);

            if ($root === false) {
                throw new PackageException(PackageException::TARGET_UNWRITABLE, 'Der Zielordner ließ sich nicht auflösen.');
            }

            $root = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

            foreach ($directories as $directory) {
                self::assertNoLink($root . $directory);

                if (self::createDirectory($root . $directory, 0755)) {
                    $created[] = $root . $directory;
                }
            }

            foreach ($files as $path => $entry) {
                self::assertNoLink($root . $path);
                $target = @fopen($root . $path, 'wb');

                if ($target === false) {
                    throw new PackageException(PackageException::TARGET_UNWRITABLE, 'Eine Datei ließ sich nicht anlegen.');
                }

                $written[] = $root . $path;
                self::copyEntry($zip, $entry, $target);
            }

            $xml = @file_get_contents($root . $descriptorPath);

            if ($xml === false) {
                throw new PackageException(PackageException::UNREADABLE, 'Die Paketbeschreibung ist nicht lesbar.');
            }
        } catch (Throwable $e) {
            foreach ($written as $file) {
                @unlink($file);
            }

            foreach (array_reverse($created) as $directory) {
                @rmdir($directory);
            }

            throw $e instanceof PackageException ? $e : new PackageException(PackageException::UNREADABLE, 'Das Paket ließ sich nicht entpacken.', $e);
        }

        $directory = self::parentOf($descriptorPath);

        return new ExtractedPackage($xml, $directory === '' ? '' : $directory . '/', count($files), array_sum(array_column($files, 'size')));
    }

    /**
     * Schreibt einen Eintrag blockweise. Größe und Prüfsumme im Archiv sind
     * Behauptungen des Absenders, und der Datenstrom meldet Abweichungen nicht —
     * deshalb wird beides mitgezählt.
     *
     * @param  array{index: int, size: int, crc: int}  $entry
     * @param  resource  $target  wird hier geschlossen
     */
    private static function copyEntry(ZipArchive $zip, array $entry, $target): void {
        $source = @$zip->getStreamIndex($entry['index']);

        if ($source === false) {
            fclose($target);

            throw new PackageException(PackageException::UNREADABLE, 'Ein Eintrag des Pakets ist nicht lesbar.');
        }

        $size = 0;
        $crc = hash_init('crc32b');
        $complete = true;

        while ($size <= $entry['size'] && ($chunk = @fread($source, self::CHUNK_BYTES)) !== false && $chunk !== '') {
            $size += strlen($chunk);
            hash_update($crc, $chunk);

            if (@fwrite($target, $chunk) !== strlen($chunk)) {
                $complete = false;

                break;
            }
        }

        fclose($source);

        if (!@fclose($target) || !$complete) {
            throw new PackageException(PackageException::TARGET_UNWRITABLE, 'Eine Datei ließ sich nicht vollständig schreiben.');
        }

        if ($size !== $entry['size'] || hash_final($crc) !== sprintf('%08x', $entry['crc'])) {
            throw new PackageException(PackageException::UNREADABLE, 'Ein Eintrag des Pakets ist beschädigt.');
        }
    }

    /**
     * Zielpfad eines Eintrags relativ zum Zielordner: `\` als Trenner, ohne leere
     * und `.`-Segmente, `..` aufgelöst. Null, wenn er den Zielordner verlässt.
     */
    private static function normalize(string $name): ?string {
        $segments = [];

        foreach (explode('/', str_replace('\\', '/', $name)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment !== '..') {
                $segments[] = $segment;
            } elseif (array_pop($segments) === null) {
                return null;
            }
        }

        return implode('/', $segments);
    }

    /** Letztes Segment; `basename()` hinge an der Zeichenkodierung der Locale. */
    private static function nameOf(string $path): string {
        $end = strrpos($path, '/');

        return $end === false ? $path : substr($path, $end + 1);
    }

    private static function parentOf(string $path): string {
        $end = strrpos($path, '/');

        return $end === false ? '' : substr($path, 0, $end);
    }

    /** Ein ganzes Archiv packt sich nicht hundertfach; darunter bleibt Luft für kleine Textpakete. */
    private function byteLimit(int $archiveBytes): int {
        if ($this->maxArchiveRatio === null) {
            return $this->maxBytes;
        }

        return (int) min($this->maxBytes, max(self::RATIO_FREE_BYTES, $this->maxArchiveRatio * $archiveBytes));
    }

    private function exceedsEntryRatio(int $size, int $compressedSize): bool {
        // Komprimierte Größe 0 heißt leerer Eintrag, nicht unendliches Verhältnis.
        return $this->maxRatio !== null && $compressedSize > 0 && $size / $compressedSize > $this->maxRatio;
    }

    /** Durch einen Link im vorhandenen Zielordner schriebe das Paket nach draußen. */
    private static function assertNoLink(string $path): void {
        if (is_link($path)) {
            throw new PackageException(PackageException::PATH_ESCAPE, 'Im Zielordner liegt ein Link auf dem Weg einer Datei.');
        }
    }

    /**
     * Legt den Ordner an und meldet, ob er neu ist. Schlägt `mkdir` fehl, kann
     * ein paralleler Prozess ihn gerade angelegt haben — das ist kein Fehler.
     */
    private static function createDirectory(string $directory, int $mode = 0775): bool {
        if (is_dir($directory)) {
            return false;
        }

        if (@mkdir($directory, $mode, true)) {
            return true;
        }

        if (is_dir($directory)) {
            return false;
        }

        throw new PackageException(PackageException::TARGET_UNWRITABLE, 'Ein Ordner ließ sich nicht anlegen.');
    }
}
