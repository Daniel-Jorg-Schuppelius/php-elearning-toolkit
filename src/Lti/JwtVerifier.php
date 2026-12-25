<?php
/*
 * Created on   : Mon Sep 14 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : JwtVerifier.php
 * License      : Apache-2.0
 * License Uri  : https://www.apache.org/licenses/LICENSE-2.0
 */

declare(strict_types=1);

namespace ELearningToolkit\Lti;

use DateTimeImmutable;
use Jose\Component\Core\{AlgorithmManager, JWKSet};
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use JsonException;
use Throwable;

/**
 * Prüft Signatur und Gültigkeitszeitraum eines JWT.
 *
 * **Nur RS256.** LTI 1.3 schreibt RS256 vor; ein Token mit `none` oder einem
 * symmetrischen Verfahren wird abgelehnt, bevor irgendein Schlüssel ins Spiel
 * kommt — sonst ließe sich der öffentliche Schlüssel als HMAC-Geheimnis
 * missbrauchen.
 *
 * **Begrenzte Laufzeit.** Ein Token, das länger als einen Tag gilt, wird
 * abgelehnt: Solange es gilt, muss seine Nonce gespeichert bleiben (Security
 * Framework 5.1.3), und ein mitgeschnittenes bliebe entsprechend lange brauchbar.
 *
 * Aussteller, Empfänger und Nonce prüft die jeweilige Nachrichtenprüfung; hier
 * geht es nur um Echtheit und Zeit.
 */
final class JwtVerifier {
    /**
     * @param  int|null  $maxLifetimeSeconds  größter Abstand von `iat` bis `exp`; null schaltet die Prüfung ab
     */
    public function __construct(
        private readonly int $leewaySeconds = 60,
        private readonly ?int $maxLifetimeSeconds = 86400,
    ) {}

    /**
     * @return array<string, mixed> die Claims
     *
     * @throws LtiException
     */
    public function verify(string $jwt, JWKSet $keys, DateTimeImmutable $now): array {
        try {
            $jws = (new CompactSerializer)->unserialize($jwt);
        } catch (Throwable $e) {
            throw new LtiException(LtiException::MALFORMED_TOKEN, '', $e);
        }

        if ($jws->countSignatures() !== 1) {
            throw new LtiException(LtiException::MALFORMED_TOKEN, 'signatures');
        }

        $payload = $jws->getPayload();

        // Eine leere Nutzlast hieße „abgetrennt"; LTI überträgt sie immer mit.
        if ($payload === null || $payload === '') {
            throw new LtiException(LtiException::MALFORMED_TOKEN, 'payload');
        }

        $header = $jws->getSignature(0)->getProtectedHeader();

        // RFC 7515, Abschnitt 4.1.11: Wer eine als kritisch markierte Erweiterung nicht versteht,
        // muss das Token ablehnen. LTI kennt keine solche Erweiterung.
        if (array_key_exists('crit', $header)) {
            throw new LtiException(LtiException::MALFORMED_TOKEN, 'crit');
        }

        if (($header['alg'] ?? null) !== 'RS256') {
            throw new LtiException(LtiException::UNSUPPORTED_ALGORITHM, is_string($header['alg'] ?? null) ? $header['alg'] : '');
        }

        $kid = $header['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            throw new LtiException(LtiException::MISSING_KEY_ID);
        }
        if (!$keys->has($kid)) {
            throw new LtiException(LtiException::UNKNOWN_KEY, $kid);
        }

        $key = $keys->get($kid);
        if ($key->get('kty') !== 'RSA') {
            throw new LtiException(LtiException::UNSUPPORTED_ALGORITHM, 'kty');
        }

        try {
            $authentic = (new JWSVerifier(new AlgorithmManager([new RS256])))->verifyWithKey($jws, $key->toPublic(), 0);
        } catch (Throwable $e) {
            throw new LtiException(LtiException::INVALID_SIGNATURE, '', $e);
        }

        if (!$authentic) {
            throw new LtiException(LtiException::INVALID_SIGNATURE);
        }

        try {
            $claims = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new LtiException(LtiException::MALFORMED_TOKEN, 'payload', $e);
        }

        if (!is_array($claims) || array_is_list($claims)) {
            throw new LtiException(LtiException::MALFORMED_TOKEN, 'payload');
        }

        $timestamp = $now->getTimestamp();

        if (!is_int($claims['exp'] ?? null)) {
            throw new LtiException(LtiException::MISSING_CLAIM, 'exp');
        }
        if (!is_int($claims['iat'] ?? null)) {
            throw new LtiException(LtiException::MISSING_CLAIM, 'iat');
        }
        if ($timestamp > $claims['exp'] + $this->leewaySeconds) {
            throw new LtiException(LtiException::EXPIRED);
        }
        if ($timestamp < $claims['iat'] - $this->leewaySeconds) {
            throw new LtiException(LtiException::ISSUED_IN_FUTURE);
        }
        if (array_key_exists('nbf', $claims)) {
            // RFC 7519: eine Zahl, auch mit Nachkommastellen.
            if (!is_int($claims['nbf']) && !is_float($claims['nbf'])) {
                throw new LtiException(LtiException::INVALID_CLAIM, 'nbf');
            }
            if ($timestamp < $claims['nbf'] - $this->leewaySeconds) {
                throw new LtiException(LtiException::NOT_YET_VALID);
            }
        }
        if ($this->maxLifetimeSeconds !== null && $this->maxLifetimeSeconds < $claims['exp'] - $claims['iat']) {
            throw new LtiException(LtiException::INVALID_CLAIM, 'exp');
        }

        /** @var array<string, mixed> $claims */
        return $claims;
    }

    /**
     * Bis wann die Nonce eines geprüften Tokens gesperrt bleiben muss: mindestens
     * die gewünschte Zeit, aber nie kürzer, als {@see verify()} das Token annimmt.
     *
     * @param  array<string, mixed>  $claims  Ergebnis von {@see verify()}
     */
    public function nonceExpiry(array $claims, DateTimeImmutable $now, int $lifetimeSeconds): DateTimeImmutable {
        $byLifetime = $now->modify('+' . $lifetimeSeconds . ' seconds');
        $expiry = $claims['exp'] ?? null;

        if (!is_int($expiry)) {
            return $byLifetime;
        }

        $byToken = $now->setTimestamp(min($expiry, PHP_INT_MAX - $this->leewaySeconds - 1) + $this->leewaySeconds + 1);

        return $byToken > $byLifetime ? $byToken : $byLifetime;
    }
}
