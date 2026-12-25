<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ExtractedPackage.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace ELearningToolkit\Package;

/** Ergebnis eines erfolgreichen Entpackens. */
final class ExtractedPackage {
    public function __construct(
        /** Inhalt der Paketbeschreibung (`imsmanifest.xml` bzw. `cmi5.xml`). */
        public readonly string $descriptorXml,
        /**
         * Ordner der Paketbeschreibung relativ zum Ziel, leer oder mit
         * abschließendem `/`. Viele Pakete sind als Ordner gezippt; alle
         * Verweise gelten dann relativ zu diesem Ordner.
         */
        public readonly string $descriptorDirectory,
        public readonly int $files,
        public readonly int $bytes,
    ) {}

    /**
     * Verweis aus der Paketbeschreibung auf einen Verweis relativ zum Zielordner,
     * samt Abfrage und Fragment. Das Ergebnis ist wie der Verweis selbst eine
     * URI-Referenz; für eine Adresse kodiert sie `Scorm\LaunchPath`. Webadressen
     * bleiben unverändert.
     *
     * @throws PackageException wenn der Verweis aus dem Paket hinausführt
     */
    public function resolve(string $href): string {
        if (PackageReference::isWebUrl($href)) {
            return $href;
        }

        // Der Ordner ist ein Dateipfad; diese Zeichen bekämen im Verweis eine Bedeutung.
        $directory = preg_replace_callback(
            '/[%?#:\x00-\x1F\x7F]/',
            static fn (array $match): string => rawurlencode($match[0]),
            $this->descriptorDirectory,
        ) ?? $this->descriptorDirectory;

        if ($href === '') {
            return $directory;
        }

        // Vor dem Zusammensetzen prüfen: Der Ordner davor verdeckte Schema und Host.
        $outside = PackageReference::hasScheme($href) || str_starts_with(PackageReference::split($href)[0], '//');
        $resolved = $outside ? null : PackageReference::normalize($directory . $href);

        if ($resolved === null) {
            throw new PackageException(PackageException::PATH_ESCAPE, 'Der Verweis führt aus dem Paket hinaus.');
        }

        return $resolved;
    }
}
