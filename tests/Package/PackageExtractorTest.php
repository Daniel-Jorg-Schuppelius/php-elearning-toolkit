<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PackageExtractorTest.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace Tests\Package;

use ELearningToolkit\Package\{ExtractedPackage, PackageException, PackageExtractor};
use ELearningToolkit\Scorm\LaunchPath;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Sicheres Entpacken fremder SCORM-Pakete. Der Test spielt die Angriffe durch,
 * die dabei zählen: Zip-Slip, ausführbarer Code und übergroße Archive.
 */
final class PackageExtractorTest extends TestCase {
    private string $workDir;

    protected function setUp(): void {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/scorm-test-' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0775, true);
    }

    protected function tearDown(): void {
        $this->removeTree($this->workDir);
        parent::tearDown();
    }

    /** @param array<string, string> $entries */
    private function makeZip(array $entries): string {
        $path = $this->workDir . '/package.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return $path;
    }

    private function manifest(): string {
        return '<?xml version="1.0"?><manifest xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">'
            . '<metadata><schema>ADL SCORM</schema><schemaversion>1.2</schemaversion></metadata>'
            . '<organizations default="O"><organization identifier="O"><title>T</title>'
            . '<item identifier="I" identifierref="R"><title>Start</title></item></organization></organizations>'
            . '<resources><resource identifier="R" adlcp:scormtype="sco" href="start.html"/></resources></manifest>';
    }

    private function removeTree(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }

        rmdir($dir);
    }

    private function reasonOf(callable $action): string {
        try {
            $action();
        } catch (PackageException $e) {
            return $e->reason;
        }

        $this->fail('Erwartete PackageException blieb aus.');
    }

    public function test_extracts_a_valid_package(): void {
        $zip = $this->makeZip([
            'imsmanifest.xml' => $this->manifest(),
            'start.html' => '<html>Hallo</html>',
            'assets/logo.png' => 'binär',
        ]);
        $target = $this->workDir . '/out';

        $result = (new PackageExtractor)->extract($zip, $target);

        $this->assertStringContainsString('ADL SCORM', $result->descriptorXml);
        $this->assertSame('', $result->descriptorDirectory);
        $this->assertSame(3, $result->files);
        $this->assertSame('start.html', $result->resolve('start.html'));
        $this->assertFileExists($target . '/start.html');
        $this->assertFileExists($target . '/assets/logo.png');
    }

    public function test_manifest_in_a_subfolder_shifts_every_reference(): void {
        // Viele Pakete sind als Ordner gezippt. Die Verweise im Manifest gelten
        // dann relativ zu diesem Ordner, nicht zum Zielordner.
        $zip = $this->makeZip([
            'kurs/imsmanifest.xml' => $this->manifest(),
            'kurs/start.html' => '<html></html>',
            'kurs/tief/imsmanifest.xml' => '<manifest/>',
        ]);

        $result = (new PackageExtractor)->extract($zip, $this->workDir . '/out');

        $this->assertSame('kurs/', $result->descriptorDirectory, 'Das flachste Manifest gewinnt.');
        $this->assertSame('kurs/start.html', $result->resolve('start.html'));
        $this->assertStringContainsString('ADL SCORM', $result->descriptorXml);
    }

    public function test_rejects_paths_outside_the_target(): void {
        $zip = $this->makeZip([
            'imsmanifest.xml' => $this->manifest(),
            '../../boeser.txt' => 'nicht hierhin',
        ]);

        $this->assertSame(PackageException::PATH_ESCAPE, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $this->workDir . '/out')));
    }

    public function test_does_not_extract_executable_files(): void {
        $zip = $this->makeZip([
            'imsmanifest.xml' => $this->manifest(),
            'start.html' => '<html></html>',
            'shell.php' => '<?php system($_GET["cmd"]); ?>',
            '.htaccess' => 'php_flag engine on',
            'sub/Tool.PHAR' => 'x',
        ]);
        $target = $this->workDir . '/out';

        $result = (new PackageExtractor)->extract($zip, $target);

        $this->assertFileDoesNotExist($target . '/shell.php', 'Ausführbarer Code gehört nicht in den Auslieferungspfad.');
        $this->assertFileDoesNotExist($target . '/.htaccess');
        $this->assertFileDoesNotExist($target . '/sub/Tool.PHAR', 'Die Endung zählt ohne Rücksicht auf Groß-/Kleinschreibung.');
        $this->assertSame(2, $result->files);
    }

    public function test_caps_the_extracted_size(): void {
        $zip = $this->makeZip([
            'imsmanifest.xml' => $this->manifest(),
            'gross.bin' => str_repeat('A', 5000),
        ]);

        $this->assertSame(PackageException::TOO_LARGE, $this->reasonOf(fn () => (new PackageExtractor(maxBytes: 1000))->extract($zip, $this->workDir . '/out')));
    }

    public function test_caps_the_number_of_files(): void {
        $zip = $this->makeZip([
            'imsmanifest.xml' => $this->manifest(),
            'a.html' => 'a',
            'b.html' => 'b',
        ]);

        $this->assertSame(PackageException::TOO_MANY_FILES, $this->reasonOf(fn () => (new PackageExtractor(maxFiles: 2))->extract($zip, $this->workDir . '/out')));
    }

    public function test_package_without_manifest_is_rejected_and_cleaned_up(): void {
        $zip = $this->makeZip(['start.html' => '<html></html>']);
        $target = $this->workDir . '/out';

        $this->assertSame(PackageException::MANIFEST_MISSING, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $target)));
        $this->assertDirectoryDoesNotExist($target, 'Einen selbst angelegten Zielordner räumt der Extractor wieder ab.');
    }

    public function test_an_existing_target_is_left_to_its_owner(): void {
        $target = $this->workDir . '/vorhanden';
        mkdir($target);
        file_put_contents($target . '/fremd.txt', 'bleibt');

        $zip = $this->makeZip(['start.html' => '<html></html>']);
        $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $target));

        $this->assertFileExists($target . '/fremd.txt');
    }

    public function test_unreadable_package_has_its_own_reason(): void {
        file_put_contents($this->workDir . '/kaputt.zip', 'kein zip');

        $this->assertSame(PackageException::UNREADABLE, $this->reasonOf(fn () => (new PackageExtractor)->extract($this->workDir . '/kaputt.zip', $this->workDir . '/out')));
        $this->assertSame(PackageException::UNREADABLE, $this->reasonOf(fn () => (new PackageExtractor)->extract($this->workDir . '/fehlt.zip', $this->workDir . '/out')));
    }

    public function test_forbidden_names(): void {
        foreach (['shell.php', '.htaccess', 'a/b.PHTML', 'run.sh'] as $name) {
            $this->assertTrue(PackageExtractor::isForbidden($name), $name);
        }
        foreach (['index.html', 'php.js', 'php', 'medien/film.mp4'] as $name) {
            $this->assertFalse(PackageExtractor::isForbidden($name), $name);
        }
    }

    /**
     * Alle Dateien und Ordner unterhalb des Ordners, sortiert.
     *
     * @return list<string>
     */
    private function tree(string $dir, string $prefix = ''): array {
        $found = [];

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $found[] = $prefix . $entry;

            if (is_dir($dir . '/' . $entry)) {
                $found = [...$found, ...$this->tree($dir . '/' . $entry, $prefix . $entry . '/')];
            }
        }

        return $found;
    }

    /**
     * Eintrag aus Nullbytes, ohne ihn im Speicher aufzubauen.
     *
     * @param int<0, max> $bytes
     */
    private function makeZeroZip(int $bytes): string {
        $zeros = $this->workDir . '/zeros.bin';
        $handle = fopen($zeros, 'wb');
        $this->assertNotFalse($handle);
        ftruncate($handle, $bytes);
        fclose($handle);

        $path = $this->workDir . '/zeros.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('imsmanifest.xml', $this->manifest());
        $zip->addFile($zeros, 'video.bin');
        $zip->close();
        unlink($zeros);

        return $path;
    }

    /** Elearning-01: geprüft wird der Name, unter dem geschrieben wird, nicht der im Archiv. */
    public function test_the_extension_check_sees_the_written_name(): void {
        $names = [
            'evil.php\\', 'evil2.php/.', 'evil3.php/x/..', 'evil4.php//', 'sub\\evil5.PhP\\.', './evil6.phtml/./',
            'evil7.php.', 'evil8.php ', 'evil9.PHP. . ', "evil10.php\n", 'evil11.php::$DATA',
        ];
        $entries = ['imsmanifest.xml' => $this->manifest(), 'start.html' => 'x'];

        foreach ($names as $name) {
            $entries[$name] = '<?php echo 1;';
        }

        $target = $this->workDir . '/out';
        $result = (new PackageExtractor)->extract($this->makeZip($entries), $target);

        // `/` am Ende heißt Ordner; ein leerer Ordner dieses Namens schadet nicht.
        $files = array_values(array_filter($this->tree($target), static fn (string $path): bool => is_file($target . '/' . $path)));
        $this->assertSame(['imsmanifest.xml', 'start.html'], $files);
        $this->assertSame(2, $result->files);

        foreach ($names as $name) {
            $this->assertTrue(PackageExtractor::isForbidden($name), $name);
        }
    }

    public function test_windows_separators_and_dot_segments_still_extract(): void {
        $zip = $this->makeZip([
            'imsmanifest.xml' => $this->manifest(),
            'assets\\' => '',
            'assets\\bild.png' => 'b',
            './tief/../tief/a.html' => 'a',
            'leer/' => '',
        ]);
        $target = $this->workDir . '/out';

        $result = (new PackageExtractor)->extract($zip, $target);

        $this->assertSame(['assets', 'assets/bild.png', 'imsmanifest.xml', 'leer', 'tief', 'tief/a.html'], $this->tree($target));
        $this->assertSame(3, $result->files);
        $this->assertSame(strlen($this->manifest()) + 2, $result->bytes);
    }

    public function test_an_escape_is_rejected_even_for_a_skipped_or_empty_entry(): void {
        foreach (['../evil.php', 'a/../../b.html', '..\\..\\b.html', '..', '../ordner/'] as $name) {
            $zip = $this->makeZip(['imsmanifest.xml' => $this->manifest(), $name => 'x']);

            $this->assertSame(PackageException::PATH_ESCAPE, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $this->workDir . '/out')), $name);
            $this->assertDirectoryDoesNotExist($this->workDir . '/out');
        }
    }

    /** Elearning-06 */
    public function test_server_handlers_and_configuration_are_forbidden(): void {
        $forbidden = [
            'a.pht', 'a.phtm', 'a.php6', 'a.php9', 'a.shtml', 'a.inc', 'a.jsp', 'a.jspx', 'a.asp', 'a.aspx', 'a.ashx', 'a.cfm',
            'a.fcgi', 'a.rb', 'a.bat', 'web.config', 'sub/Web.Config', 'php.ini', '.user.ini', '.env', 'sub/.htpasswd', '__MACOSX/._start.html',
        ];

        foreach ($forbidden as $name) {
            $this->assertTrue(PackageExtractor::isForbidden($name), $name);
        }

        // Was echte Kurse enthalten, bleibt erlaubt — auch alte Formate und Namen mit mehreren Punkten.
        $allowed = [
            'index.html', 'story_html5.html', 'mobile/data.js', 'a.swf', 'a.jar', 'a.xsd', 'a.dtd', 'a.woff2', 'a.vtt', 'a.pdf',
            'index.php.html', 'v1.2.json', 'config', 'a.config', 'ordner.php/start.html', 'LICENSE', 'a.wasm',
        ];

        foreach ($allowed as $name) {
            $this->assertFalse(PackageExtractor::isForbidden($name), $name);
        }
    }

    /** Elearning-05: der Speicherbedarf hängt nicht an der Größe des Eintrags. */
    public function test_a_large_entry_is_streamed(): void {
        $bytes = 60 * 1024 * 1024;
        $zip = $this->makeZeroZip($bytes);
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $result = (new PackageExtractor)->extract($zip, $this->workDir . '/out');

        $this->assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
        $this->assertSame($bytes, filesize($this->workDir . '/out/video.bin'));
        $this->assertSame($bytes + strlen($this->manifest()), $result->bytes);
    }

    public function test_an_archive_that_expands_a_thousandfold_is_rejected(): void {
        $zip = $this->makeZeroZip(100 * 1024 * 1024);

        $this->assertSame(PackageException::TOO_LARGE, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $this->workDir . '/out')));
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');
    }

    public function test_the_archive_ratio_can_be_switched_off(): void {
        $zip = $this->makeZeroZip(70 * 1024 * 1024);

        $result = (new PackageExtractor(maxArchiveRatio: null))->extract($zip, $this->workDir . '/out');

        $this->assertGreaterThan(70 * 1024 * 1024, $result->bytes);
    }

    public function test_the_entry_ratio_stays_an_option_of_the_caller(): void {
        $zip = $this->makeZip(['imsmanifest.xml' => $this->manifest(), 'text.txt' => str_repeat('A', 100000)]);

        $this->assertSame(PackageException::TOO_LARGE, $this->reasonOf(fn () => (new PackageExtractor(maxRatio: 50.0))->extract($zip, $this->workDir . '/out')));
        $this->assertSame(2, (new PackageExtractor)->extract($zip, $this->workDir . '/out')->files);
    }

    public function test_directories_count_towards_the_entry_limit(): void {
        $entries = ['imsmanifest.xml' => $this->manifest()];

        for ($i = 0; $i < 12; $i++) {
            $entries['ordner' . $i . '/'] = '';
        }

        $explicit = $this->makeZip($entries);
        $this->assertSame(PackageException::TOO_MANY_FILES, $this->reasonOf(fn () => (new PackageExtractor(maxEntries: 10))->extract($explicit, $this->workDir . '/out')));

        // Ein einziger Eintrag kann beliebig viele Ordner nach sich ziehen.
        $implicit = $this->makeZip(['imsmanifest.xml' => $this->manifest(), str_repeat('a/', 12) . 'b.html' => 'b']);
        $this->assertSame(PackageException::TOO_MANY_FILES, $this->reasonOf(fn () => (new PackageExtractor(maxEntries: 10))->extract($implicit, $this->workDir . '/out')));
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');
    }

    public function test_a_course_with_thousands_of_small_files_passes_the_defaults(): void {
        $entries = ['imsmanifest.xml' => $this->manifest()];

        for ($i = 0; $i < 4500; $i++) {
            $entries['seite' . intdiv($i, 3) . '/bild' . $i . '.svg'] = '<svg/>';
        }

        $this->assertSame(4501, (new PackageExtractor)->extract($this->makeZip($entries), $this->workDir . '/out')->files);
    }

    /** Größe und Prüfsumme im Verzeichnis des Archivs sind Behauptungen des Absenders. */
    public function test_a_wrong_checksum_or_size_is_unreadable(): void {
        $content = str_repeat('Kursinhalt ', 50);
        $manipulations = [
            'Prüfsumme' => [pack('V', crc32($content)), pack('V', crc32($content) ^ 1)],
            'zu klein' => [pack('V', strlen($content)), pack('V', 10)],
            'zu groß' => [pack('V', strlen($content)), pack('V', 100000)],
        ];

        foreach ($manipulations as $label => [$from, $to]) {
            $path = $this->makeZip(['imsmanifest.xml' => $this->manifest(), 'inhalt.txt' => $content]);
            $raw = (string) file_get_contents($path);
            $this->assertStringContainsString($from, $raw);
            file_put_contents($path, str_replace($from, $to, $raw));

            $this->assertSame(PackageException::UNREADABLE, $this->reasonOf(fn () => (new PackageExtractor)->extract($path, $this->workDir . '/out')), $label);
            $this->assertDirectoryDoesNotExist($this->workDir . '/out', $label);
        }
    }

    public function test_an_encrypted_entry_is_unreadable(): void {
        $path = $this->makeZip(['imsmanifest.xml' => $this->manifest(), 'geheim.html' => 'x']);
        $zip = new ZipArchive;
        $zip->open($path);

        if (!@$zip->setEncryptionName('geheim.html', ZipArchive::EM_AES_256, 'geheim')) {
            $zip->close();
            $this->markTestSkipped('libzip ohne Verschlüsselung.');
        }

        $zip->close();

        $this->assertSame(PackageException::UNREADABLE, $this->reasonOf(fn () => (new PackageExtractor)->extract($path, $this->workDir . '/out')));
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');
    }

    public function test_a_symlink_entry_becomes_a_plain_file(): void {
        $path = $this->makeZip(['imsmanifest.xml' => $this->manifest(), 'link.html' => '/etc/passwd']);
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setExternalAttributesName('link.html', ZipArchive::OPSYS_UNIX, (0120777 << 16) & 0xFFFFFFFF);
        $zip->close();

        (new PackageExtractor)->extract($path, $this->workDir . '/out');

        $this->assertFalse(is_link($this->workDir . '/out/link.html'));
        $this->assertSame('/etc/passwd', file_get_contents($this->workDir . '/out/link.html'));
    }

    public function test_a_file_that_is_also_a_directory_is_unreadable(): void {
        foreach ([['a' => 'x', 'a/b.html' => 'y'], ['a/b.html' => 'y', 'a' => 'x']] as $entries) {
            $zip = $this->makeZip(['imsmanifest.xml' => $this->manifest(), ...$entries]);

            $this->assertSame(PackageException::UNREADABLE, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $this->workDir . '/out')));
            $this->assertDirectoryDoesNotExist($this->workDir . '/out');
        }
    }

    /** Elearning-15: im Ordner des Aufrufers bleibt nach einem Fehler nichts vom Paket zurück. */
    public function test_a_failure_removes_only_what_was_extracted(): void {
        $target = $this->workDir . '/vorhanden';
        mkdir($target . '/bestand', 0775, true);
        file_put_contents($target . '/bestand/fremd.txt', 'bleibt');

        $content = str_repeat('Kursinhalt ', 50);
        $path = $this->makeZip(['imsmanifest.xml' => $this->manifest(), 'neu/a.html' => 'a', 'bestand/b.html' => 'b', 'z.txt' => $content]);
        file_put_contents($path, str_replace(pack('V', crc32($content)), 'XXXX', (string) file_get_contents($path)));

        $this->assertSame(PackageException::UNREADABLE, $this->reasonOf(fn () => (new PackageExtractor)->extract($path, $target)));
        $this->assertSame(['bestand', 'bestand/fremd.txt'], $this->tree($target));

        $tooMany = $this->makeZip(['a.html' => 'a', 'b.html' => 'b', 'imsmanifest.xml' => $this->manifest()]);
        $this->assertSame(PackageException::TOO_MANY_FILES, $this->reasonOf(fn () => (new PackageExtractor(maxFiles: 2))->extract($tooMany, $target)));
        $this->assertSame(['bestand', 'bestand/fremd.txt'], $this->tree($target));
    }

    public function test_foreign_files_in_the_target_are_neither_counted_nor_read(): void {
        $target = $this->workDir . '/vorhanden';
        mkdir($target);
        file_put_contents($target . '/alt.txt', 'alter Inhalt');
        file_put_contents($target . '/IMSMANIFEST.XML', '<fremd/>');

        $result = (new PackageExtractor)->extract($this->makeZip(['kurs/imsmanifest.xml' => $this->manifest(), 'kurs/start.html' => 'x']), $target);

        $this->assertSame(2, $result->files);
        $this->assertSame(strlen($this->manifest()) + 1, $result->bytes);
        $this->assertSame('kurs/', $result->descriptorDirectory);
    }

    public function test_links_in_an_existing_target_are_not_followed(): void {
        $outside = $this->workDir . '/draussen';
        $target = $this->workDir . '/vorhanden';
        mkdir($outside);
        mkdir($target);

        if (!@symlink($outside, $target . '/link') || !@symlink($outside . '/neu.html', $target . '/datei.html')) {
            $this->markTestSkipped('Keine symbolischen Links möglich.');
        }

        foreach (['link/a.html', 'datei.html'] as $name) {
            $zip = $this->makeZip(['imsmanifest.xml' => $this->manifest(), $name => 'a']);

            $this->assertSame(PackageException::PATH_ESCAPE, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $target)), $name);
            $this->assertSame([], $this->tree($outside), $name);
        }

        unlink($target . '/link');
        unlink($target . '/datei.html');
    }

    public function test_the_exact_spelling_of_the_descriptor_wins(): void {
        foreach ([['IMSMANIFEST.XML', 'imsmanifest.xml'], ['imsmanifest.xml', 'IMSMANIFEST.XML']] as [$first, $second]) {
            $contents = ['IMSMANIFEST.XML' => '<falsch/>', 'imsmanifest.xml' => $this->manifest()];
            $zip = $this->makeZip([$first => $contents[$first], $second => $contents[$second]]);

            $this->assertSame($this->manifest(), (new PackageExtractor)->extract($zip, $this->workDir . '/' . $first . '-zuerst')->descriptorXml);
        }

        // Allein zählt auch die abweichende Schreibweise, wie bisher.
        $alone = $this->makeZip(['ImsManifest.xml' => $this->manifest()]);
        $this->assertSame($this->manifest(), (new PackageExtractor)->extract($alone, $this->workDir . '/allein')->descriptorXml);
    }

    public function test_equally_deep_descriptors_are_ambiguous(): void {
        foreach ([['a/imsmanifest.xml', 'b/imsmanifest.xml'], ['IMSMANIFEST.xml', 'ImsManifest.xml']] as [$first, $second]) {
            $zip = $this->makeZip([$first => $this->manifest(), $second => $this->manifest()]);

            $this->assertSame(PackageException::MANIFEST_AMBIGUOUS, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $this->workDir . '/out')));
            $this->assertDirectoryDoesNotExist($this->workDir . '/out');
        }
    }

    public function test_an_oversized_descriptor_is_not_loaded(): void {
        $zip = $this->makeZip(['imsmanifest.xml' => str_repeat(' ', 11 * 1024 * 1024), 'start.html' => 'x']);

        $this->assertSame(PackageException::TOO_LARGE, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $this->workDir . '/out')));
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');
    }

    public function test_an_overlong_entry_name_is_unreadable(): void {
        $zip = $this->makeZip(['imsmanifest.xml' => $this->manifest(), str_repeat('a/', 3000) . 'b.html' => 'b']);

        $this->assertSame(PackageException::UNREADABLE, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $this->workDir . '/out')));
    }

    public function test_an_unwritable_target_has_its_own_reason(): void {
        file_put_contents($this->workDir . '/datei', 'x');
        $zip = $this->makeZip(['imsmanifest.xml' => $this->manifest()]);

        $this->assertSame(PackageException::TARGET_UNWRITABLE, $this->reasonOf(fn () => (new PackageExtractor)->extract($zip, $this->workDir . '/datei/out')));
    }

    public function test_a_cmi5_package_is_found_by_its_own_descriptor(): void {
        $zip = $this->makeZip([
            'kurs/cmi5.xml' => '<courseStructure/>',
            'kurs/au/index.html' => '<html></html>',
        ]);

        $result = (new PackageExtractor)->extract($zip, $this->workDir . '/out', PackageExtractor::CMI5_DESCRIPTOR);

        $this->assertSame('<courseStructure/>', $result->descriptorXml);
        $this->assertSame('kurs/au/index.html', $result->resolve('au/index.html'));

        $scormOnly = $this->makeZip(['imsmanifest.xml' => $this->manifest()]);
        $this->assertSame(PackageException::MANIFEST_MISSING, $this->reasonOf(fn () => (new PackageExtractor)->extract($scormOnly, $this->workDir . '/out2', PackageExtractor::CMI5_DESCRIPTOR)));
    }

    /** Elearning-10: Der Verweis wird im Paket aufgelöst, der Ordnername dabei zur URI-Schreibweise. */
    public function test_resolve_stays_inside_the_package(): void {
        $package = new ExtractedPackage('<manifest/>', 'kurs/', 1, 1);

        $this->assertSame('kurs/start.html', $package->resolve('/start.html'));
        $this->assertSame('kurs/a%20b.html?x=1#y', $package->resolve('./t/../a%20b.html?x=1#y'));
        $this->assertSame('gemeinsam/a.html', $package->resolve('../gemeinsam/a.html'));
        $this->assertSame('https://cdn.example.org/a.html', $package->resolve('https://cdn.example.org/a.html'));
        $this->assertSame('kurs/', $package->resolve(''));

        foreach (['../../../etc/passwd', '%2e%2e/%2e%2e/x', '//evil.example/a', 'javascript:alert(1)'] as $href) {
            $this->assertSame(PackageException::PATH_ESCAPE, $this->reasonOf(static fn () => $package->resolve($href)), $href);
        }

        $special = new ExtractedPackage('<manifest/>', 'Kurs #1 50%?/', 1, 1);
        $this->assertSame('Kurs%20%231%2050%25%3F/start.html', LaunchPath::encode($special->resolve('start.html')));
        $root = new ExtractedPackage('<manifest/>', '', 1, 1);
        $this->assertSame('start.html', $root->resolve('start.html'));

        // Ein Doppelpunkt im Ordnernamen ist kein Schema, und das Auflösen lässt keines entstehen.
        $this->assertSame('kurs%3A teil 1/start.html', (new ExtractedPackage('<manifest/>', 'kurs: teil 1/', 1, 1))->resolve('start.html'));
        $this->assertSame('javascript%3Aalert(1)', $root->resolve('./javascript:alert(1)'));
        $this->assertSame('javascript%3Aalert(1)', $root->resolve('x/../javascript:alert(1)'));
    }
}
