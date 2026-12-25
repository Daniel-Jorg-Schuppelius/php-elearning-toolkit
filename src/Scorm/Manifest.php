<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Manifest.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace ELearningToolkit\Scorm;

use DOMElement;
use DOMXPath;
use ELearningToolkit\Package\{DescriptorXml, PackageException, PackageReference};

/**
 * Parser für `imsmanifest.xml`.
 *
 * **Namensraum-agnostisch.** Pakete unterscheiden sich in den Präfixen
 * (`adlcp` mit `_rootv1p2` bei SCORM 1.2, `_v1p3` bei 2004) und im
 * Attributnamen (`scormtype` vs. `scormType`). Wer auf feste Präfixe parst,
 * scheitert am ersten Paket eines anderen Autorenwerkzeugs.
 *
 * **Fremder Inhalt.** Geladen wird über {@see DescriptorXml} — ohne Dokumenttyp
 * und in begrenzter Größe. Verweise zeigen in das Paket oder auf eine
 * Webadresse; führt die Startadresse woanders hin, wird das Manifest abgelehnt.
 *
 * Ob die Startdatei im Paket liegt, prüft der Parser nicht: Er sieht nur das XML.
 */
final class Manifest {
    /**
     * @param  list<ManifestItem>  $items
     */
    private function __construct(
        public readonly ScormVersion $version,
        public readonly string $title,
        /** Startadresse des ersten startbaren Eintrags samt seiner `parameters`. */
        public readonly ?string $launchHref,
        public readonly array $items,
    ) {}

    /** @throws PackageException */
    public static function fromXml(string $xml): self {
        $root = DescriptorXml::load($xml);
        $document = $root?->ownerDocument;

        if ($root === null || $document === null) {
            throw new PackageException(PackageException::UNREADABLE, 'Das Manifest ist kein gültiges XML.');
        }

        $xpath = new DOMXPath($document);
        $version = self::detectVersion($xpath, $root);
        $resources = self::readResources($xpath);
        [$title, $items, $launch] = self::readOrganization($xpath, $resources);

        // Manche Pakete führen nur Ressourcen ohne Organisation: dann gilt die
        // erste startbare Ressource.
        if ($launch === null) {
            foreach ($resources as $resource) {
                if ($resource['has_href']) {
                    $launch = self::launchable($resource['href']);
                    break;
                }
            }
        }

        return new self($version, $title, $launch, $items);
    }

    private static function detectVersion(DOMXPath $xpath, DOMElement $root): ScormVersion {
        $node = self::elements($xpath, '//*[local-name()="schemaversion"]')[0] ?? null;
        $schemaVersion = $node !== null ? DescriptorXml::text($node) : '';

        // „2004 3rd Edition", „2004 4th Edition", „CAM 1.3" — alles 2004.
        if (str_contains($schemaVersion, '2004') || str_contains($schemaVersion, '1.3')) {
            return ScormVersion::Scorm2004;
        }

        if ($schemaVersion === '1.2') {
            return ScormVersion::Scorm12;
        }

        // Ohne verwertbare Angabe entscheidet der Namensraum.
        $namespaces = simplexml_import_dom($root)?->getDocNamespaces(true);

        foreach (is_array($namespaces) ? $namespaces : [] as $uri) {
            if (str_contains($uri, 'adlcp_v1p3')) {
                return ScormVersion::Scorm2004;
            }
        }

        return ScormVersion::Scorm12;
    }

    /**
     * @return array<string, array{href: string|null, has_href: bool, is_sco: bool}>
     */
    private static function readResources(DOMXPath $xpath): array {
        $resources = [];

        foreach (self::elements($xpath, '//*[local-name()="resource"]') as $resource) {
            $identifier = DescriptorXml::attribute($resource, 'identifier');

            if ($identifier === '') {
                continue;
            }

            $href = DescriptorXml::attribute($resource, 'href');

            $resources[$identifier] = [
                'href' => $href !== '' ? self::resolve(self::base($resource), $href) : null,
                'has_href' => $href !== '',
                'is_sco' => self::isSco($resource),
            ];
        }

        return $resources;
    }

    /**
     * @param  array<string, array{href: string|null, has_href: bool, is_sco: bool}>  $resources
     * @return array{string, list<ManifestItem>, string|null} Titel, Einträge, Startadresse
     */
    private static function readOrganization(DOMXPath $xpath, array $resources): array {
        $organizations = self::elements($xpath, '//*[local-name()="organizations"]');
        $default = $organizations !== [] ? DescriptorXml::attribute($organizations[0], 'default') : '';

        $chosen = null;
        foreach (self::elements($xpath, '//*[local-name()="organization"]') as $organization) {
            $isDefault = $default !== '' && DescriptorXml::attribute($organization, 'identifier') === $default;

            if ($chosen === null || $isDefault) {
                $chosen = $organization;
            }

            if ($isDefault) {
                break;
            }
        }

        if ($chosen === null) {
            return ['', [], null];
        }

        $items = [];
        $launch = null;

        foreach (self::elements($xpath, './/*[local-name()="item"]', $chosen) as $element) {
            $resource = $resources[DescriptorXml::attribute($element, 'identifierref')] ?? null;

            $item = new ManifestItem(
                DescriptorXml::attribute($element, 'identifier'),
                self::title($element),
                $resource['href'] ?? null,
                $resource['is_sco'] ?? false,
                DescriptorXml::attribute($element, 'parameters'),
            );

            $items[] = $item;

            if ($launch === null && $resource !== null && $resource['has_href']) {
                $launch = self::launchable($item->launchHref());
            }
        }

        return [self::title($chosen), $items, $launch];
    }

    private static function title(DOMElement $element): string {
        $title = DescriptorXml::children($element, 'title')[0] ?? null;

        return $title !== null ? DescriptorXml::text($title) : '';
    }

    /** Einen späteren Eintrag statt des ersten zu starten, wäre stillschweigend der falsche. */
    private static function launchable(?string $href): string {
        return $href ?? throw new PackageException(PackageException::PATH_ESCAPE, 'Die Startadresse führt aus dem Paket hinaus.');
    }

    private static function resolve(string $base, string $href): ?string {
        if (PackageReference::hasScheme($href)) {
            return PackageReference::isWebUrl($href) ? $href : null;
        }

        if (PackageReference::hasScheme($base)) {
            return PackageReference::isWebUrl($base . $href) ? $base . $href : null;
        }

        // Vor dem Zusammensetzen prüfen: Der Bezugsordner davor verdeckte den Host.
        return str_starts_with(PackageReference::split($href)[0], '//') ? null : PackageReference::normalize($base . $href);
    }

    /**
     * Bezugsordner einer Ressource, leer oder mit `/` am Ende.
     *
     * `xml:base` verschiebt ihn — am Manifest, am `<resources>`-Block und an der
     * `<resource>`, nacheinander angewandt. Wer es übergeht, sucht im falschen
     * Ordner. Die Angabe eines Untermanifests ersetzt die des übergeordneten
     * (IMS Content Packaging 1.1.4).
     */
    private static function base(DOMElement $resource): string {
        $base = '';

        for ($element = $resource; $element instanceof DOMElement; $element = $element->parentNode) {
            $own = DescriptorXml::xmlAttribute($element, 'base');

            if ($own === '') {
                continue;
            }

            $base = rtrim($own, '/') . '/' . $base;

            if ($element->localName === 'manifest' || PackageReference::hasScheme($own)) {
                break;
            }
        }

        return $base;
    }

    /**
     * `adlcp:scormtype` (1.2) bzw. `adlcp:scormType` (2004) — über alle
     * Namensräume und ohne Rücksicht auf Groß-/Kleinschreibung.
     */
    private static function isSco(DOMElement $resource): bool {
        foreach ($resource->attributes as $attribute) {
            if (strcasecmp($attribute->localName ?? $attribute->nodeName, 'scormtype') === 0) {
                return strcasecmp(trim($attribute->value), 'sco') === 0;
            }
        }

        return false;
    }

    /** @return list<DOMElement> */
    private static function elements(DOMXPath $xpath, string $expression, ?DOMElement $context = null): array {
        $nodes = $xpath->query($expression, $context);
        $elements = [];

        foreach ($nodes !== false ? $nodes : [] as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }
}
