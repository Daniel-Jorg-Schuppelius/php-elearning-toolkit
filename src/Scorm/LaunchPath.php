<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LaunchPath.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace ELearningToolkit\Scorm;

use ELearningToolkit\Package\PackageReference;

/**
 * Startpfad eines Pakets für eine URL kodieren.
 *
 * Jedes Segment einzeln: Wer den ganzen Pfad kodiert, macht aus `/` ein `%2F`,
 * und relative Verweise im Paket (`js/app.js`, `../bilder/a.png`) zeigen ins
 * Leere. Bereits kodierte Zeichen (`my%20file.html`) werden nicht noch einmal
 * kodiert. Abfrage und Fragment bleiben, wie das Manifest sie nennt.
 *
 * `..`-Segmente werden aufgelöst und enden spätestens am Paketordner, wie im
 * Browser am Wurzelpfad.
 */
final class LaunchPath {
    public static function encode(string $href): string {
        [$path, $suffix] = PackageReference::split($href);
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            $name = rawurldecode($segment);

            if ($name === '..') {
                array_pop($segments);
            } elseif ($name !== '' && $name !== '.') {
                $segments[] = rawurlencode($name);
            }
        }

        $encoded = implode('/', $segments);

        return $encoded . ($encoded !== '' && PackageReference::namesDirectory($path) ? '/' : '') . ($suffix !== '?' ? $suffix : '');
    }
}
