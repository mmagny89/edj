<?php

namespace App\Repository;

use App\Entity\CashMovement;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CashMovement>
 */
class CashMovementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CashMovement::class);
    }

    /**
     * @return list<CashMovement> du plus recent au plus ancien
     */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('m')
            ->orderBy('m.occurredOn', \SortDirection::Descending)
            ->addOrderBy('m.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Solde theorique en centimes : somme de tous les mouvements.
     */
    public function balanceCents(): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COALESCE(SUM(m.amountCents), 0)')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
