<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ManifestTest.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace Tests\Scorm;

use ELearningToolkit\Package\PackageException;
use ELearningToolkit\Scorm\{Manifest, ManifestItem, ScormVersion};
use PHPUnit\Framework\TestCase;

/**
 * Manifest-Parser für SCORM-Pakete. Die Fixtures bilden echte Paketformen ab:
 * SCORM 1.2 mit `adlcp:scormtype`, SCORM 2004 mit `adlcp:scormType` und
 * anderem Namensraum.
 */
final class ManifestTest extends TestCase {
    /**
     * Der Parser lief früher mit `LIBXML_NOENT`. Das Flag ERSETZT Entitäten, statt
     * sie zu unterbinden, und löste damit `<!ENTITY x SYSTEM "file:///...">` auf.
     * Ein hochgeladenes Paket konnte so lesbare Serverdateien im Titel zurückliefern.
     */
    public function test_external_file_entities_are_not_resolved(): void {
        $secret = (string) tempnam(sys_get_temp_dir(), 'xxe');
        file_put_contents($secret, 'GEHEIMNIS-XXE-KANARIENVOGEL');

        try {
            $xml = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE manifest [<!ENTITY xxe SYSTEM "file://{$secret}">]>
            <manifest identifier="M" version="1.0" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2"
                      xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
              <organizations default="O"><organization identifier="O"><title>&xxe;</title>
                <item identifier="I" identifierref="R"><title>&xxe;</title></item>
              </organization></organizations>
              <resources><resource identifier="R" adlcp:scormtype="sco" href="index.html"/></resources>
            </manifest>
            XML;

            try {
                $manifest = Manifest::fromXml($xml);
            } catch (PackageException) {
                // Auch eine Ablehnung des Manifests ist ein sicheres Ergebnis.
                $this->addToAssertionCount(1);

                return;
            }

            $this->assertStringNotContainsString('KANARIENVOGEL', $manifest->title);
            $this->assertStringNotContainsString('KANARIENVOGEL', (string) json_encode($manifest->items));
        } finally {
            @unlink($secret);
        }
    }

    private function scorm12(): string {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<manifest identifier="MANIFEST-1" version="1.0"
          xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2"
          xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
  <metadata>
    <schema>ADL SCORM</schema>
    <schemaversion>1.2</schemaversion>
  </metadata>
  <organizations default="ORG-1">
    <organization identifier="ORG-1">
      <title>Brandschutzunterweisung</title>
      <item identifier="ITEM-1" identifierref="RES-1">
        <title>Grundlagen</title>
      </item>
      <item identifier="ITEM-2" identifierref="RES-2">
        <title>Merkblatt</title>
      </item>
    </organization>
  </organizations>
  <resources>
    <resource identifier="RES-1" type="webcontent" adlcp:scormtype="sco" href="start.html">
      <file href="start.html"/>
    </resource>
    <resource identifier="RES-2" type="webcontent" adlcp:scormtype="asset" href="merkblatt.pdf">
      <file href="merkblatt.pdf"/>
    </resource>
  </resources>
</manifest>
XML;
    }

    private function scorm2004(): string {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<manifest identifier="MANIFEST-2" version="1.0"
          xmlns="http://www.imsglobal.org/xsd/imscp_v1p1"
          xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_v1p3">
  <metadata>
    <schema>ADL SCORM</schema>
    <schemaversion>2004 4th Edition</schemaversion>
  </metadata>
  <organizations default="ORG-A">
    <organization identifier="ORG-A">
      <title>Datenschutz</title>
      <item identifier="I1" identifierref="R1">
        <title>Modul 1</title>
      </item>
    </organization>
  </organizations>
  <resources>
    <resource identifier="R1" type="webcontent" adlcp:scormType="sco" href="index.html"/>
  </resources>
</manifest>
XML;
    }

    public function test_detects_scorm_12_with_title_and_launch_file(): void {
        $manifest = Manifest::fromXml($this->scorm12());

        $this->assertSame(ScormVersion::Scorm12, $manifest->version);
        $this->assertSame('Brandschutzunterweisung', $manifest->title);
        $this->assertSame('start.html', $manifest->launchHref);
        $this->assertSame('API', $manifest->version->apiObjectName());
        $this->assertSame('cmi.core.lesson_status', $manifest->version->completionKey());
        $this->assertSame('cmi.core.lesson_location', $manifest->version->locationKey());
    }

    public function test_tells_sco_from_asset(): void {
        $manifest = Manifest::fromXml($this->scorm12());

        $this->assertCount(2, $manifest->items);
        $this->assertTrue($manifest->items[0]->isSco, 'Nur ein SCO meldet Fortschritt zurück.');
        $this->assertFalse($manifest->items[1]->isSco, 'Ein Asset ist Beiwerk, kein Lernobjekt.');
        $this->assertSame('ITEM-2', $manifest->items[1]->identifier);
        $this->assertSame('Merkblatt', $manifest->items[1]->title);
    }

    public function test_detects_scorm_2004_despite_other_namespace_and_spelling(): void {
        $manifest = Manifest::fromXml($this->scorm2004());

        $this->assertSame(ScormVersion::Scorm2004, $manifest->version);
        $this->assertSame('Datenschutz', $manifest->title);
        $this->assertSame('index.html', $manifest->launchHref);
        $this->assertSame('API_1484_11', $manifest->version->apiObjectName());
        $this->assertSame('cmi.completion_status', $manifest->version->completionKey());
        $this->assertTrue($manifest->items[0]->isSco, 'adlcp:scormType mit großem T muss ebenso greifen.');
    }

    public function test_works_without_organization(): void {
        $xml = <<<'XML'
<?xml version="1.0"?>
<manifest xmlns="http://www.imsglobal.org/xsd/imscp_v1p1"
          xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_v1p3">
  <metadata><schema>ADL SCORM</schema><schemaversion>2004 3rd Edition</schemaversion></metadata>
  <organizations/>
  <resources>
    <resource identifier="R" type="webcontent" adlcp:scormType="sco" href="run.html"/>
  </resources>
</manifest>
XML;

        $manifest = Manifest::fromXml($xml);

        // Manche Pakete führen nur Ressourcen — dann gilt die erste startbare.
        $this->assertSame('run.html', $manifest->launchHref);
    }

    public function test_picks_the_default_organization(): void {
        $xml = <<<'XML'
<?xml version="1.0"?>
<manifest xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2"
          xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
  <metadata><schema>ADL SCORM</schema><schemaversion>1.2</schemaversion></metadata>
  <organizations default="ZWEITE">
    <organization identifier="ERSTE">
      <title>Nicht diese</title>
      <item identifier="A" identifierref="RA"><title>A</title></item>
    </organization>
    <organization identifier="ZWEITE">
      <title>Diese</title>
      <item identifier="B" identifierref="RB"><title>B</title></item>
    </organization>
  </organizations>
  <resources>
    <resource identifier="RA" adlcp:scormtype="sco" href="a.html"/>
    <resource identifier="RB" adlcp:scormtype="sco" href="b.html"/>
  </resources>
</manifest>
XML;

        $manifest = Manifest::fromXml($xml);

        $this->assertSame('Diese', $manifest->title);
        $this->assertSame('b.html', $manifest->launchHref);
    }

    public function test_invalid_xml_is_rejected_with_a_reason(): void {
        try {
            Manifest::fromXml('<manifest><nicht geschlossen>');
            $this->fail('Ungültiges XML darf kein Manifest ergeben.');
        } catch (PackageException $e) {
            $this->assertSame(PackageException::UNREADABLE, $e->reason);
        }
    }

    public function test_xml_base_shifts_the_launch_path(): void {
        // Häufiges Autorenwerkzeug-Muster: die Dateien liegen unter
        // scormcontent/, das Manifest nennt nur `index.html`.
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<manifest identifier="M" version="1"
          xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2"
          xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2"
          xmlns:xml="http://www.w3.org/XML/1998/namespace">
  <metadata><schema>ADL SCORM</schema><schemaversion>1.2</schemaversion></metadata>
  <organizations default="ORG"><organization identifier="ORG">
    <title>Kurs</title>
    <item identifier="I" identifierref="R"><title>Teil</title></item>
  </organization></organizations>
  <resources xml:base="scormcontent/">
    <resource identifier="R" adlcp:scormtype="sco" href="index.html">
      <file href="index.html"/>
    </resource>
  </resources>
</manifest>
XML;

        $this->assertSame('scormcontent/index.html', Manifest::fromXml($xml)->launchHref);
    }

    private function reasonOf(string $xml): string {
        try {
            Manifest::fromXml($xml);
        } catch (PackageException $e) {
            return $e->reason;
        }

        $this->fail('Erwartete PackageException blieb aus.');
    }

    private function manifest(string $items, string $resources, string $attributes = ''): string {
        return '<?xml version="1.0"?><manifest ' . $attributes . ' xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">'
            . '<organizations><organization identifier="O"><title>T</title>' . $items . '</organization></organizations>'
            . $resources . '</manifest>';
    }

    /**
     * Elearning-02: Interne Entitäten vervielfachen sich erst beim Lesen. Ohne die
     * Ablehnung braucht der Titel hier 400 MB.
     */
    public function test_a_document_type_is_rejected_in_every_encoding(): void {
        $xml = '<!DOCTYPE manifest [<!ENTITY a "' . str_repeat('a', 200000) . '">]>'
            . '<manifest><organizations><organization><title>' . str_repeat('&a;', 2000) . '</title></organization></organizations></manifest>';
        $utf16 = static fn (string $encoding): string => (string) mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . $xml, $encoding, 'UTF-8');

        $documents = [
            'ohne Deklaration' => $xml,
            'UTF-8' => '<?xml version="1.0"?>' . $xml,
            'UTF-8 mit BOM, Kommentar und Verarbeitungsanweisung' => "\xEF\xBB\xBF" . '<?xml version="1.0"?>' . "\n<!-- <manifest> -->\n<?pi x?>" . $xml,
            'UTF-16LE mit BOM' => "\xFF\xFE" . $utf16('UTF-16LE'),
            'UTF-16BE mit BOM' => "\xFE\xFF" . $utf16('UTF-16BE'),
            'UTF-16LE ohne BOM' => $utf16('UTF-16LE'),
            'UTF-32BE' => "\x00\x00\xFE\xFF" . mb_convert_encoding($xml, 'UTF-32BE', 'UTF-8'),
            'EBCDIC' => (string) iconv('UTF-8', 'CP037', '<?xml version="1.0" encoding="CP037"?>' . $xml),
            'EBCDIC hinter lesbarer Deklaration' => '<?xml version="1.0" encoding="CP037"?>' . iconv('UTF-8', 'CP037', $xml),
        ];

        $before = memory_get_usage();
        memory_reset_peak_usage();

        foreach ($documents as $label => $document) {
            $this->assertSame(PackageException::UNREADABLE, $this->reasonOf($document), $label);
        }

        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function test_a_document_type_inside_the_text_is_harmless(): void {
        $manifest = Manifest::fromXml('<?xml version="1.0"?><!-- <!DOCTYPE html> --><manifest><organizations><organization>'
            . '<title><![CDATA[Was <!DOCTYPE html> und <!ENTITY> bedeuten]]></title></organization></organizations></manifest>');

        $this->assertSame('Was <!DOCTYPE html> und <!ENTITY> bedeuten', $manifest->title);
    }

    public function test_utf_16_manifests_are_read(): void {
        $xml = str_replace('encoding="UTF-8"', 'encoding="UTF-16"', $this->scorm12());

        $manifest = Manifest::fromXml("\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'));

        $this->assertSame('Brandschutzunterweisung', $manifest->title);
        $this->assertSame('start.html', $manifest->launchHref);
    }

    public function test_an_oversized_manifest_is_not_parsed(): void {
        $this->assertSame(PackageException::UNREADABLE, $this->reasonOf($this->manifest('<!--' . str_repeat('x', 11 * 1024 * 1024) . '-->', '')));
        $this->assertSame(PackageException::UNREADABLE, $this->reasonOf($this->manifest(str_repeat('<item/>', 300000), '')));
    }

    /** Jede Datei eine eigene Ressource: Das kam vor und dauerte früher quadratisch lange. */
    public function test_thousands_of_resources_are_read_in_one_pass(): void {
        $items = '';
        $resources = '';

        for ($i = 0; $i < 8000; $i++) {
            $items .= '<item identifier="I' . $i . '" identifierref="R' . $i . '"><title>Teil ' . $i . '</title></item>';
            $resources .= '<resource identifier="R' . $i . '" adlcp:scormtype="sco" href="teil' . $i . '.html"/>';
        }

        $start = microtime(true);
        $manifest = Manifest::fromXml($this->manifest($items, '<resources>' . $resources . '</resources>'));

        $this->assertCount(8000, $manifest->items);
        $this->assertSame('teil7999.html', $manifest->items[7999]->href);
        $this->assertTrue($manifest->items[7999]->isSco);
        $this->assertLessThan(3.0, microtime(true) - $start);
    }

    /** Elearning-11: Anfügen nach IMS CP 1.1.4, Abschnitt 4.2. */
    public function test_item_parameters_belong_to_the_launch_address(): void {
        $cases = [
            ['index.html', '?mode=x', 'index.html?mode=x'],
            ['index.html', 'mode=x', 'index.html?mode=x'],
            ['index.html', '&amp;?mode=x&amp;y=1', 'index.html?mode=x&y=1'],
            ['index.html?lang=de', '?mode=x', 'index.html?lang=de&mode=x'],
            ['index.html', '#seite2', 'index.html#seite2'],
            ['index.html#seite1', '#seite2', 'index.html#seite1'],
            ['index.html', '?', 'index.html'],
            ['index.html', '', 'index.html'],
        ];

        foreach ($cases as [$href, $parameters, $expected]) {
            $manifest = Manifest::fromXml($this->manifest(
                '<item identifier="I" identifierref="R" parameters="' . $parameters . '"/>',
                '<resources><resource identifier="R" href="' . $href . '"/></resources>',
            ));

            $this->assertSame($expected, $manifest->launchHref, $href . ' + ' . $parameters);
            $this->assertSame($expected, $manifest->items[0]->launchHref());
            $this->assertSame($href, $manifest->items[0]->href, 'Die Datei selbst bleibt ohne Parameter lesbar.');
        }
    }

    public function test_xml_base_is_chained_from_the_root(): void {
        $item = '<item identifier="I" identifierref="R"/>';
        $cases = [
            ['xml:base="root/"', '', '', 'root/index.html'],
            ['xml:base="root/"', 'xml:base="inhalt/"', 'xml:base="teil"', 'root/inhalt/teil/index.html'],
            ['', 'xml:base="inhalt/"', 'xml:base="../anders/"', 'anders/index.html'],
            ['xml:base="root/"', 'xml:base="https://cdn.example.org/kurs/"', 'xml:base="teil/"', 'https://cdn.example.org/kurs/teil/index.html'],
        ];

        foreach ($cases as [$manifest, $resources, $resource, $expected]) {
            $xml = $this->manifest($item, '<resources ' . $resources . '><resource identifier="R" ' . $resource . ' href="index.html"/></resources>', $manifest);

            $this->assertSame($expected, Manifest::fromXml($xml)->launchHref);
        }
    }

    public function test_the_base_of_a_sub_manifest_replaces_that_of_its_parent(): void {
        $xml = $this->manifest(
            '<item identifier="I" identifierref="R"/>',
            '<manifest xml:base="unter/"><resources xml:base="b/"><resource identifier="R" href="index.html"/></resources></manifest>',
            'xml:base="root/"',
        );

        $this->assertSame('unter/b/index.html', Manifest::fromXml($xml)->launchHref);
    }

    /** Elearning-10: Verweise bleiben im Paket oder nennen eine Webadresse. */
    public function test_references_are_normalised(): void {
        $cases = [
            'inhalt\\index.html' => 'inhalt/index.html',
            './inhalt/../index.html' => 'index.html',
            '/index.html' => 'index.html',
            '/javascript:alert(1)' => 'javascript%3Aalert(1)',
            'my%20file.html?x=../y#z' => 'my%20file.html?x=../y#z',
            'https://cdn.example.org/a.html' => 'https://cdn.example.org/a.html',
        ];

        foreach ($cases as $href => $expected) {
            $xml = $this->manifest('<item identifier="I" identifierref="R"/>', '<resources><resource identifier="R" href="' . $href . '"/></resources>');

            $this->assertSame($expected, Manifest::fromXml($xml)->launchHref, $href);
        }
    }

    public function test_a_launch_address_outside_the_package_is_rejected(): void {
        $hrefs = [
            '../../anderes-paket/index.html', '%2e%2e/index.html', '..\\index.html', '//evil.example/a.html', '/\\evil.example/a.html',
            'javascript:alert(1)', 'data:text/html,x', 'file:///etc/passwd', 'C:\\kurs\\index.html', 'https:///a.html', 'a%2F..%2F..%2Fb.html', '?x=1',
        ];

        foreach ($hrefs as $href) {
            $resources = '<resources><resource identifier="R" href="' . $href . '"/></resources>';

            $this->assertSame(PackageException::PATH_ESCAPE, $this->reasonOf($this->manifest('<item identifier="I" identifierref="R"/>', $resources)), $href);
            $this->assertSame(PackageException::PATH_ESCAPE, $this->reasonOf('<manifest>' . $resources . '</manifest>'), $href);
        }
    }

    public function test_an_unusable_reference_further_down_does_not_reject_the_package(): void {
        $manifest = Manifest::fromXml($this->manifest(
            '<item identifier="A"><title>Kapitel</title></item><item identifier="B" identifierref="RB"/><item identifier="C" identifierref="RC" parameters="?x=1"/>',
            '<resources><resource identifier="RB" href="b.html"/><resource identifier="RC" href="../c.html"/></resources>',
        ));

        $this->assertSame('b.html', $manifest->launchHref);
        $this->assertSame([null, 'b.html', null], array_map(static fn (ManifestItem $item): ?string => $item->href, $manifest->items));
        $this->assertNull($manifest->items[2]->launchHref());
    }
}
