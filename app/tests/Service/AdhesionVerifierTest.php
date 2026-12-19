<?php

namespace App\Tests\Service;

use App\Service\AdhesionVerifier;
use App\Service\AqojSignature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regles pures de la verification d'adhesion pour aqoj (fiche F10) : la
 * comparaison d'adresses, la fin de saison et la signature, sans base.
 */
final class AdhesionVerifierTest extends TestCase
{
    /** F10-S07 : majuscules et espaces ne comptent pas. */
    #[DataProvider('matchingEmails')]
    public function testEmailIsComparedAfterTrimAndLowercase(?string $stored, string $given, bool $expected): void
    {
        self::assertSame($expected, AdhesionVerifier::emailsMatch($stored, $given));
    }

    /**
     * @return iterable<string, array{?string, string, bool}>
     */
    public static function matchingEmails(): iterable
    {
        yield 'identiques' => ['camille@example.test', 'camille@example.test', true];
        yield 'majuscules' => ['camille@example.test', 'CAMILLE@Example.TEST', true];
        yield 'espaces' => ['camille@example.test', "  camille@example.test \n", true];
        yield 'fiche en majuscules' => ['Camille@Example.test', 'camille@example.test', true];
        yield 'differents' => ['camille@example.test', 'autre@example.test', false];
        // F10-S07 : un membre sans e-mail ne passe jamais, meme avec une saisie vide.
        yield 'fiche sans e-mail' => [null, 'camille@example.test', false];
        yield 'fiche sans e-mail, saisie vide' => [null, '', false];
        yield 'fiche vide, saisie vide' => ['', '  ', false];
    }

    /** F10-S02 : « jusqu_au » est la fin de la saison couverte (1er octobre au 30 septembre). */
    public function testSeasonEndIsTheLastDayOfTheCoveredSeason(): void
    {
        self::assertSame('2027-09-30', AdhesionVerifier::seasonEnd(new \DateTimeImmutable('2026-10-01 12:00:00', new \DateTimeZone('Europe/Paris'))));
        self::assertSame('2027-09-30', AdhesionVerifier::seasonEnd(new \DateTimeImmutable('2027-03-15 12:00:00')));
        self::assertSame('2027-09-30', AdhesionVerifier::seasonEnd(new \DateTimeImmutable('2027-09-30 12:00:00')));
        self::assertSame('2028-09-30', AdhesionVerifier::seasonEnd(new \DateTimeImmutable('2027-10-01 12:00:00')));
    }

    /** F10-S04 : tolerance de cinq minutes, signature fausse ou absente refusees. */
    public function testSignatureToleranceAndValidity(): void
    {
        $signature = new AqojSignature('secret-de-test');
        $now = 1_800_000_000;
        $body = '{"numero":"EDJ-0001"}';
        $good = $signature->sign((string) $now, $body);

        self::assertTrue($signature->isValid((string) $now, $good, $body, $now));
        self::assertTrue($signature->isValid((string) ($now - 300), $signature->sign((string) ($now - 300), $body), $body, $now));
        self::assertFalse($signature->isValid((string) ($now - 301), $signature->sign((string) ($now - 301), $body), $body, $now));
        self::assertFalse($signature->isValid((string) ($now + 301), $signature->sign((string) ($now + 301), $body), $body, $now));
        self::assertFalse($signature->isValid((string) $now, $good, $body.' ', $now));
        self::assertFalse($signature->isValid((string) $now, null, $body, $now));
        self::assertFalse($signature->isValid(null, $good, $body, $now));
        self::assertFalse($signature->isValid('abc', $good, $body, $now));
    }

    /** F10-S05 : sans secret, rien ne passe, pas meme une signature « vide ». */
    public function testWithoutSecretNothingIsValid(): void
    {
        $signature = new AqojSignature('');
        $now = 1_800_000_000;

        self::assertFalse($signature->isEnabled());
        self::assertFalse($signature->isValid((string) $now, $signature->sign((string) $now, 'x'), 'x', $now));
    }
}
