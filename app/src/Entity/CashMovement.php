<?php

namespace App\Entity;

use App\Repository\CashMovementRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un mouvement d'argent de la caisse : une somme entree (positive) ou sortie
 * (negative), a une date, avec son libelle.
 *
 * Le montant est signe et en centimes : le solde theorique de la caisse est la
 * somme des mouvements, sans cas particulier entre entrees et sorties.
 */
#[ORM\Entity(repositoryClass: CashMovementRepository::class)]
#[ORM\Table(name: 'cash_movement')]
#[ORM\Index(name: 'idx_cash_movement_date', columns: ['occurred_on'])]
class CashMovement
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(type: 'date_immutable')]
        private \DateTimeImmutable $occurredOn,
        #[ORM\Column(length: 160)]
        private string $label,
        #[ORM\Column]
        private int $amountCents,
        #[ORM\Column(nullable: true)]
        private ?int $recordedById = null,
        #[ORM\Column(type: 'datetime_immutable')]
        private \DateTimeImmutable $recordedAt = new \DateTimeImmutable(),
    ) {
        $this->occurredOn = $occurredOn->setTime(0, 0);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOccurredOn(): \DateTimeImmutable
    {
        return $this->occurredOn;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * Positif : somme entree en caisse ; negatif : somme sortie.
     */
    public function getAmountCents(): int
    {
        return $this->amountCents;
    }

    public function isIncome(): bool
    {
        return $this->amountCents >= 0;
    }

    public function getRecordedById(): ?int
    {
        return $this->recordedById;
    }

    public function getRecordedAt(): \DateTimeImmutable
    {
        return $this->recordedAt;
    }
}
