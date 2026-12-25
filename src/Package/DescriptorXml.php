<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DescriptorXml.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace ELearningToolkit\Package;

use CommonToolkit\Helper\Data\XmlHelper;
use DOMElement;
use DOMText;

/**
 * Lädt eine fremde Paketbeschreibung (`imsmanifest.xml`, `cmi5.xml`) und liest
 * sie ohne Rücksicht auf Namensraum-Präfixe.
 *
 * **Kein Dokumenttyp.** Mit ihm kämen Entitäten: Externe lesen Serverdateien,
 * interne vervielfachen sich beim Lesen — 200 KB genügen für einen Titel von
 * 400 MB. Beide Formate brauchen ihn nicht. Geprüft wird vor dem Parsen am
 * Vorspann (auch in UTF-16) und danach am Dokument, weil eine exotische
 * Kodierung den Vorspann verbergen kann.
 *
 * @internal
 */
final class DescriptorXml {
    /** Größte Beschreibung; echte Manifeste liegen auch mit tausenden Dateien darunter. */
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** Meiste Tags; winzige Elemente brauchen im Speicher ein Vielfaches ihres Textes. */
    private const MAX_TAGS = 200000;

    /** Erlaubt vor dem Wurzelelement: Leerraum, Verarbeitungsanweisungen, Kommentare. */
    private const PROLOG = '~\A(?:\xEF\xBB\xBF|\xFE\xFF|\xFF\xFE)?(?:[\x20\t\r\n]++|<\?.*?\?>|<!--.*?-->)*+<[^!?]~s';

    /** Wurzelelement oder null, wenn der Text kein zulässiges XML ist. */
    public static function load(string $xml): ?DOMElement {
        // In UTF-16 steht neben jedem ASCII-Zeichen ein Nullbyte.
        if (strlen($xml) > self::MAX_BYTES
            || substr_count($xml, '<') > self::MAX_TAGS
            || preg_match(self::PROLOG, str_replace("\0", '', $xml)) !== 1) {
            return null;
        }

        $element = XmlHelper::safeLoadString($xml);

        if ($element === false) {
            return null;
        }

        $root = dom_import_simplexml($element);

        return $root instanceof DOMElement && $root->ownerDocument?->doctype === null ? $root : null;
    }

    /** @return list<DOMElement> Kindelemente, wahlweise nur mit diesem Namen */
    public static function children(DOMElement $parent, ?string $name = null): array {
        $children = [];

        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && ($name === null || $child->localName === $name)) {
                $children[] = $child;
            }
        }

        return $children;
    }

    /** Eigener Text eines Elements ohne den seiner Kindelemente. */
    public static function text(DOMElement $element): string {
        $text = '';

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->data;
            }
        }

        return trim($text);
    }

    public static function attribute(DOMElement $element, string $name): string {
        return trim($element->getAttribute($name));
    }

    /** Attribut aus dem reservierten Namensraum `xml:` (`xml:base`, `xml:lang`). */
    public static function xmlAttribute(DOMElement $element, string $name): string {
        return trim($element->getAttributeNS('http://www.w3.org/XML/1998/namespace', $name));
    }

    private function __construct() {}
}
