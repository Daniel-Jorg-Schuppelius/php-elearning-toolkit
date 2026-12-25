<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PruningNonceStore.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace Tests\Lti;

use DateTimeImmutable;
use ELearningToolkit\Lti\NonceStore;

/** Nonce-Speicher, der abgelaufene Einträge vergisst — wie eine Datenbank mit Aufräumlauf. */
final class PruningNonceStore implements NonceStore {
    /** @var array<string, int> Nonce → Ablaufzeitpunkt */
    public array $used = [];

    public function __construct(public DateTimeImmutable $now) {}

    public function consume(string $nonce, DateTimeImmutable $expiresAt): bool {
        $this->used = array_filter($this->used, fn (int $expires): bool => $expires >= $this->now->getTimestamp());

        if (isset($this->used[$nonce])) {
            return false;
        }

        $this->used[$nonce] = $expiresAt->getTimestamp();

        return true;
    }
}
