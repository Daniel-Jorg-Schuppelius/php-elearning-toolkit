<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LaunchPathTest.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace Tests\Scorm;

use ELearningToolkit\Scorm\LaunchPath;
use PHPUnit\Framework\TestCase;

final class LaunchPathTest extends TestCase {
    public function test_encodes_each_segment_and_keeps_slashes(): void {
        $this->assertSame('scormcontent/index%20neu.html', LaunchPath::encode('/scormcontent/index neu.html'));
    }

    public function test_keeps_the_query_as_the_manifest_names_it(): void {
        $this->assertSame('start.html?lang=de&x=1', LaunchPath::encode('start.html?lang=de&x=1'));
    }

    /** Elearning-10: Ein `href` ist eine URI-Referenz, kein Dateipfad. */
    public function test_encoded_names_and_fragments_survive(): void {
        $cases = [
            'my%20file.html' => 'my%20file.html',
            'my file.html' => 'my%20file.html',
            'index.html#seite2' => 'index.html#seite2',
            'index.html?x=1#seite2' => 'index.html?x=1#seite2',
            'index.html#a?b=1' => 'index.html#a?b=1',
            'Übung/100%.html' => '%C3%9Cbung/100%25.html',
            'kurs%20%231/a%3Fb.html' => 'kurs%20%231/a%3Fb.html',
            'inhalt\\index.html' => 'inhalt/index.html',
            'kurs/' => 'kurs/',
            'index.html?' => 'index.html',
            '' => '',
        ];

        foreach ($cases as $href => $expected) {
            $this->assertSame($expected, LaunchPath::encode($href), $href);
        }
    }

    public function test_dot_segments_never_leave_the_package(): void {
        $cases = [
            '../../andere/index.html' => 'andere/index.html',
            'a/../../b.html' => 'b.html',
            '%2e%2e/%2E./b.html' => 'b.html',
            './a/./b.html' => 'a/b.html',
            'a/..%2F..%2Fb.html' => 'a/..%2F..%2Fb.html',
            'http://evil.example/a.html' => 'http%3A/evil.example/a.html',
        ];

        foreach ($cases as $href => $expected) {
            $this->assertSame($expected, LaunchPath::encode($href), $href);
        }
    }
}
