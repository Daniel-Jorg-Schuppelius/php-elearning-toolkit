<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PackageReference.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace ELearningToolkit\Package;

/**
 * Verweise aus einer Paketbeschreibung (`href`, `xml:base`, `<url>`).
 *
 * Sie sind URI-Referenzen, keine Dateipfade: Prozentkodierung, Abfrage und
 * Fragment gehören dazu und bleiben erhalten. Dateinamen mit rohem Leerzeichen
 * oder `\` als Trenner kommen in echten Paketen vor und werden verstanden.
 *
 * @internal
 */
final class PackageReference {
    /** Schemata, die im Browser Skript ausführen oder lokale Inhalte öffnen. */
    private const UNSAFE_SCHEMES = ['javascript', 'vbscript', 'livescript', 'data', 'file', 'filesystem', 'blob', 'about', 'view-source', 'jar'];

    public static function hasScheme(string $reference): bool {
        return self::scheme($reference) !== null;
    }

    /** Webadresse mit Host. */
    public static function isWebUrl(string $reference): bool {
        return in_array(self::scheme($reference), ['http', 'https'], true) && self::isExternalUrl($reference);
    }

    /** `<schema>://<ziel>` ohne die Schemata, die Skript oder lokale Inhalte öffnen. */
    public static function isExternalUrl(string $reference): bool {
        return preg_match('~^[a-z][a-z0-9+.\-]*://[^/?#\\\\]~iD', $reference) === 1
            && preg_match('/[\x00-\x1F\x7F]/', $reference) !== 1
            && !in_array(self::scheme($reference), self::UNSAFE_SCHEMES, true);
    }

    /**
     * Verweis auf eine Datei im Paket in einheitlicher Form: `/` als Trenner, ohne
     * führenden `/`, ohne leere und Punkt-Segmente. Die Kodierung der Segmente
     * bleibt sonst, wie sie war. Null, wenn der Verweis keine Datei nennt, ein Schema
     * oder einen Host trägt oder den Bezugsordner verlässt.
     */
    public static function normalize(string $reference): ?string {
        [$path, $suffix] = self::split($reference);

        if (self::hasScheme($reference) || str_starts_with($path, '//') || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
            return null;
        }

        $segments = [];

        foreach (explode('/', $path) as $segment) {
            $name = rawurldecode($segment);

            if ($name === '' || $name === '.') {
                continue;
            }

            if ($name === '..') {
                if (array_pop($segments) === null) {
                    return null;
                }

                continue;
            }

            // Ein kodierter Trenner wäre für jeden, der den Pfad später dekodiert, ein zweiter Weg hinaus.
            if (preg_match('~[/\\\\\x00]~', $name) === 1) {
                return null;
            }

            $segments[] = $segment;
        }

        if ($segments === []) {
            return null;
        }

        // Aus `./javascript:x` würde ohne den Punkt eine Adresse mit Schema (RFC 3986, 4.2).
        $segments[0] = str_replace(':', '%3A', $segments[0]);

        return implode('/', $segments) . (self::namesDirectory($path) ? '/' : '') . $suffix;
    }

    /**
     * Pfad (mit `/` als Trenner) und Abfrage samt Fragment.
     *
     * @return array{string, string}
     */
    public static function split(string $reference): array {
        $length = strcspn($reference, '?#');

        return [str_replace('\\', '/', substr($reference, 0, $length)), substr($reference, $length)];
    }

    /** Endet der Pfad auf einem Ordner? */
    public static function namesDirectory(string $path): bool {
        return preg_match('~(?:^|/)\.{0,2}$~D', $path) === 1;
    }

    private static function scheme(string $reference): ?string {
        return preg_match('/^([a-z][a-z0-9+.\-]*):/i', $reference, $match) === 1 ? strtolower($match[1]) : null;
    }

    private function __construct() {}
}
