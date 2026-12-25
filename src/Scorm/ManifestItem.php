<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ManifestItem.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace ELearningToolkit\Scorm;

/** Ein Eintrag der gewählten Organisation eines Manifests. */
final class ManifestItem {
    public function __construct(
        public readonly string $identifier,
        public readonly string $title,
        /**
         * Startdatei relativ zum Manifest. `null` bei reinen Gliederungsknoten und
         * bei Verweisen, die aus dem Paket hinausführen.
         */
        public readonly ?string $href,
        /** Nur ein SCO meldet Status an die Laufzeit; ein Asset nie. */
        public readonly bool $isSco,
        /** `parameters` des Eintrags, wie das Manifest sie nennt. */
        public readonly string $parameters = '',
    ) {}

    /**
     * Startdatei samt Parametern, zusammengesetzt nach IMS Content Packaging
     * 1.1.4, Abschnitt 4.2 (von SCORM 2004 übernommen).
     */
    public function launchHref(): ?string {
        $parameters = ltrim($this->parameters, '?&');

        if ($this->href === null || $parameters === '') {
            return $this->href;
        }

        if ($parameters[0] === '#') {
            return str_contains($this->href, '#') ? $this->href : $this->href . $parameters;
        }

        return $this->href . (str_contains($this->href, '?') ? '&' : '?') . $parameters;
    }
}
