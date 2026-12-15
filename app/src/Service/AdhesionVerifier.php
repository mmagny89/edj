<?php

namespace App\Service;

use App\Entity\Member;
use App\Entity\MembershipApplication;
use App\Repository\MemberRepository;
use App\Repository\MembershipApplicationRepository;

/**
 * Repond a la seule question qu'aqoj a le droit de poser : ce numero
 * d'adherent est-il a jour ?
 *
 * « A jour » n'a pas de definition propre ici : c'est un bulletin valide
 * (MembershipStatus::Validated) de la saison en cours, la meme regle que la
 * carte et les statistiques. Le resultat est la fin de la saison couverte, ou
 * null — et null recouvre indistinctement numero inconnu, e-mail different,
 * adhesion absente, en attente, annulee, expiree ou fiche anonymisee, pour
 * qu'on ne puisse rien deduire de la reponse.
 */
final class AdhesionVerifier
{
    public function __construct(
        private readonly MemberRepository $members,
        private readonly MembershipApplicationRepository $applications,
    ) {
    }

    /**
     * Fin de la saison couverte (jour inclus) si le numero et l'e-mail
     * designent un adherent a jour, sinon null.
     */
    public function verify(string $number, string $email, ?\DateTimeImmutable $now = null): ?string
    {
        $application = $this->currentApplication($number, $now);
        if (!$application instanceof MembershipApplication || !self::emailsMatch($application->getEmail(), $email)) {
            return null;
        }

        return self::seasonEnd($now);
    }

    /**
     * Meme reponse que verify(), sans e-mail : revalide un compte deja rattache.
     */
    public function status(string $number, ?\DateTimeImmutable $now = null): ?string
    {
        return $this->currentApplication($number, $now) instanceof MembershipApplication ? self::seasonEnd($now) : null;
    }

    /**
     * Comparaison apres trim et minuscules, a celle de la fiche du membre. Un
     * membre sans e-mail ne correspond jamais, y compris a une saisie vide.
     */
    public static function emailsMatch(?string $stored, string $given): bool
    {
        $stored = null === $stored ? '' : mb_strtolower(trim($stored));
        $given = mb_strtolower(trim($given));

        return '' !== $stored && '' !== $given && hash_equals($stored, $given);
    }

    /** Dernier jour de la saison qui contient cet instant, au format AAAA-MM-JJ. */
    public static function seasonEnd(?\DateTimeImmutable $now = null): string
    {
        return sprintf('%d-09-30', MembershipSeasons::of($now ?? new \DateTimeImmutable()));
    }

    private function currentApplication(string $number, ?\DateTimeImmutable $now): ?MembershipApplication
    {
        $member = $this->members->findOneByNumber(mb_strtoupper(trim($number)));
        if (!$member instanceof Member) {
            return null;
        }

        $application = $this->applications->findInSeason($member, MembershipSeasons::of($now ?? new \DateTimeImmutable()));

        return $application instanceof MembershipApplication && $application->isValidated() && !$application->isAnonymized()
            ? $application
            : null;
    }
}
