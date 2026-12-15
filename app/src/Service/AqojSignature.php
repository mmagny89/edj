<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signature des appels d'aqoj : HMAC-SHA256 de « horodatage, saut de ligne,
 * corps », avec un secret partage qui vit dans l'environnement et jamais dans
 * le depot (public).
 *
 * Sans secret, la fonction est desactivee : le controleur repond 404, comme
 * si la route n'existait pas.
 */
final class AqojSignature
{
    /** Ecart d'horloge accepte entre aqoj et ce site, en secondes (5 minutes). */
    public const TOLERANCE = 300;

    public function __construct(
        #[Autowire('%env(AQOJ_PARTAGE_SECRET)%')]
        private readonly string $secret,
    ) {
    }

    public function isEnabled(): bool
    {
        return '' !== $this->secret;
    }

    /**
     * Signature attendue : sert au controle, et aux tests qui jouent le role
     * d'aqoj.
     */
    public function sign(string $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp."\n".$body, $this->secret);
    }

    /**
     * Vrai si l'horodatage est dans la tolerance et la signature correcte. La
     * comparaison est a temps constant ; rien ne distingue, vu de dehors, une
     * signature fausse d'un horodatage perime.
     */
    public function isValid(?string $timestamp, ?string $signature, string $body, ?int $now = null): bool
    {
        if (!$this->isEnabled() || null === $timestamp || null === $signature || !ctype_digit($timestamp) || \strlen($timestamp) > 12) {
            return false;
        }

        $expected = $this->sign($timestamp, $body);
        $signatureOk = hash_equals($expected, strtolower($signature));
        $fresh = abs(($now ?? time()) - (int) $timestamp) <= self::TOLERANCE;

        return $signatureOk && $fresh;
    }
}
