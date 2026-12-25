<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ContentItem.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace ELearningToolkit\Lti;

use CommonToolkit\Helper\Data\WebLinkHelper;

/**
 * Inhaltselemente einer Deep-Linking-Antwort (Deep Linking 2.0, 3.x).
 * Leere Angaben werden weggelassen statt als `null` gesendet.
 */
final class ContentItem {
    /** @return array<string, mixed> */
    public static function link(string $url, ?string $title = null, ?string $text = null): array {
        return self::compact(['type' => 'link', 'url' => $url, 'title' => $title, 'text' => $text]);
    }

    /**
     * @param  array<string, string>  $custom
     * @return array<string, mixed>
     */
    public static function ltiResourceLink(?string $url = null, ?string $title = null, ?string $text = null, array $custom = []): array {
        return self::compact(['type' => 'ltiResourceLink', 'url' => $url, 'title' => $title, 'text' => $text, 'custom' => $custom === [] ? null : $custom]);
    }

    /** @return array<string, mixed> */
    public static function file(string $url, ?string $title = null, ?string $mediaType = null): array {
        return self::compact(['type' => 'file', 'url' => $url, 'title' => $title, 'mediaType' => $mediaType]);
    }

    /** @return array<string, mixed> */
    public static function html(string $html, ?string $title = null): array {
        return self::compact(['type' => 'html', 'html' => $html, 'title' => $title]);
    }

    /** @return array<string, mixed> */
    public static function image(string $url, ?string $title = null, ?int $width = null, ?int $height = null): array {
        return self::compact(['type' => 'image', 'url' => $url, 'title' => $title, 'width' => $width, 'height' => $height]);
    }

    /**
     * Erstes unbrauchbares Feld eines Inhalts (`url`, `icon.url`, …) oder null.
     *
     * Geprüft werden die Pflichtfelder und Feldtypen der fünf Arten aus Deep
     * Linking 2.0; Adressen müssen Webadressen sein, denn die Plattform macht
     * daraus Links und Rahmen. `null` zählt wie ein fehlendes Feld. Eigene Arten
     * kennt nur, wer sie vereinbart hat — sie bleiben ungeprüft.
     *
     * Nachsichtig bei `custom`: Die Spezifikation verlangt Strings, eine Zahl oder
     * ein Wahrheitswert lässt sich aber eindeutig umwandeln.
     *
     * @param  array<string, mixed>  $item
     */
    public static function invalidField(array $item): ?string {
        $type = $item['type'] ?? null;

        if (!in_array($type, ['link', 'ltiResourceLink', 'file', 'html', 'image'], true)) {
            return null;
        }

        $url = $item['url'] ?? null;

        if ($type === 'html') {
            if (!is_string($item['html'] ?? null) || $item['html'] === '') {
                return 'html';
            }
        } elseif (!self::isWebUrl($url) && ($url !== null || $type !== 'ltiResourceLink')) {
            return 'url';
        }

        foreach (['title', 'text'] as $name) {
            if (!is_string($item[$name] ?? '')) {
                return $name;
            }
        }

        if ($type === 'image' && ($field = self::invalidSize($item)) !== null) {
            return $field;
        }

        foreach (['icon', 'thumbnail', 'embed', 'window', 'iframe'] as $name) {
            $part = $item[$name] ?? null;

            if ($part === null) {
                continue;
            }
            if (!is_array($part)) {
                return $name;
            }

            $field = self::invalidPart($name, $part, $type === 'link');

            if ($field !== null) {
                return $name . '.' . $field;
            }
        }

        $custom = $item['custom'] ?? [];

        return is_array($custom) && $custom === array_filter($custom, is_scalar(...)) ? null : 'custom';
    }

    /** @param array<mixed> $part */
    private static function invalidPart(string $name, array $part, bool $isLink): ?string {
        switch ($name) {
            case 'icon':
            case 'thumbnail':
                if (!self::isWebUrl($part['url'] ?? null)) {
                    return 'url';
                }
                break;
            case 'embed':
                return is_string($part['html'] ?? null) ? null : 'html';
            case 'window':
                foreach (['targetName', 'windowFeatures'] as $text) {
                    if (!is_string($part[$text] ?? '')) {
                        return $text;
                    }
                }
                break;
            case 'iframe':
                // Beim LTI-Link nennt der Rahmen nur Maße, die Adresse ergibt sich aus dem Start.
                if (!self::isWebUrl($part['src'] ?? null) && ($isLink || isset($part['src']))) {
                    return 'src';
                }
                break;
        }

        return self::invalidSize($part);
    }

    /** @param array<mixed> $values */
    private static function invalidSize(array $values): ?string {
        foreach (['width', 'height'] as $name) {
            if (!is_int($values[$name] ?? 0)) {
                return $name;
            }
        }

        return null;
    }

    private static function isWebUrl(mixed $value): bool {
        return is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1 && WebLinkHelper::origin($value) !== null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function compact(array $values): array {
        return array_filter($values, static fn (mixed $value): bool => $value !== null);
    }

    private function __construct() {}
}
