<?php

namespace App\Entity;

use App\Repository\CashCountRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un solde de caisse declare a une date, avec la mention « verifie en
 * physique » : l'argent a-t-il ete compte dans la caisse, ou le chiffre est-il
 * repris de la comptabilite ?
 */
#[ORM\Entity(repositoryClass: CashCountRepository::class)]
#[ORM\Table(name: 'cash_count')]
#[ORM\Index(name: 'idx_cash_count_date', columns: ['counted_on'])]
class CashCount
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(type: 'date_immutable')]
        private \DateTimeImmutable $countedOn,
        #[ORM\Column]
        private int $amountCents,
        #[ORM\Column]
        private bool $verified,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $note = null,
        #[ORM\Column(nullable: true)]
        private ?int $recordedById = null,
        #[ORM\Column(type: 'datetime_immutable')]
        private \DateTimeImmutable $recordedAt = new \DateTimeImmutable(),
    ) {
        $this->countedOn = $countedOn->setTime(0, 0);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCountedOn(): \DateTimeImmutable
    {
        return $this->countedOn;
    }

    public function getAmountCents(): int
    {
        return $this->amountCents;
    }

    public function isVerified(): bool
    {
        return $this->verified;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getRecordedAt(): \DateTimeImmutable
    {
        return $this->recordedAt;
    }
}
