<?php

namespace App\Controller\app;

use App\Entity\CashCount;
use App\Entity\CashMovement;
use App\Entity\User;
use App\Repository\CashCountRepository;
use App\Repository\CashMovementRepository;
use App\Service\Day;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * La caisse : les mouvements d'argent (entrees, sorties) et les soldes
 * declares, avec la mention « verifie en physique ».
 */
#[Route('/admin/comptabilite/caisse')]
#[IsGranted('ROLE_CONTRIBUTOR')]
final class CashController extends AbstractController
{
    public function __construct(
        private readonly CashMovementRepository $movements,
        private readonly CashCountRepository $counts,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $securityLogger,
    ) {
    }

    #[Route('', name: 'app_accounting_cash', methods: ['GET'])]
    public function index(): Response
    {
        $recent = $this->counts->findRecent();

        return $this->render('app/accounting/cash.html.twig', [
            'movements' => $this->movements->findAllOrdered(),
            'balance' => $this->movements->balanceCents(),
            'counts' => $recent,
            'lastCount' => $recent[0] ?? null,
            'today' => Day::today()->format('Y-m-d'),
        ]);
    }

    #[Route('/mouvement', name: 'app_accounting_cash_movement', methods: ['POST'])]
    public function addMovement(Request $request): Response
    {
        $back = $this->redirectToRoute('app_accounting_cash', [], Response::HTTP_SEE_OTHER);

        if (!$this->isCsrfTokenValid('caisse-mouvement', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Action expirée, recommencez.');

            return $back;
        }

        $day = Day::parse(trim((string) $request->request->get('date')));
        $label = trim((string) $request->request->get('label'));
        $cents = $this->parseCents((string) $request->request->get('amount'));
        $direction = 'sortie' === $request->request->get('direction') ? -1 : 1;

        if (null === $day || $day > Day::today() || '' === $label || mb_strlen($label) > 160 || null === $cents || $cents <= 0) {
            $this->addFlash('error', 'Le mouvement n\'est pas valide : date (pas dans l\'avenir), libellé (160 caractères au plus) et montant positif sont obligatoires.');

            return $back;
        }

        $this->entityManager->persist(new CashMovement($day, $label, $direction * $cents, $this->userId()));
        $this->entityManager->flush();

        $this->securityLogger->info('Mouvement de caisse', [
            'event' => 'cash_movement',
            'user' => $this->getUser()?->getUserIdentifier(),
            'date' => $day->format('Y-m-d'),
            'cents' => $direction * $cents,
        ]);
        $this->addFlash('success', 'Mouvement enregistré.');

        return $back;
    }

    #[Route('/mouvement/{id}/supprimer', name: 'app_accounting_cash_movement_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function deleteMovement(Request $request, CashMovement $movement): Response
    {
        $back = $this->redirectToRoute('app_accounting_cash', [], Response::HTTP_SEE_OTHER);

        if (!$this->isCsrfTokenValid('caisse-supprimer-'.$movement->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Action expirée, recommencez.');

            return $back;
        }

        $this->securityLogger->info('Mouvement de caisse supprime', [
            'event' => 'cash_movement_deleted',
            'user' => $this->getUser()?->getUserIdentifier(),
            'date' => $movement->getOccurredOn()->format('Y-m-d'),
            'cents' => $movement->getAmountCents(),
        ]);
        $this->entityManager->remove($movement);
        $this->entityManager->flush();
        $this->addFlash('success', 'Mouvement supprimé.');

        return $back;
    }

    #[Route('/solde', name: 'app_accounting_cash_count', methods: ['POST'])]
    public function addCount(Request $request): Response
    {
        $back = $this->redirectToRoute('app_accounting_cash', [], Response::HTTP_SEE_OTHER);

        if (!$this->isCsrfTokenValid('caisse-solde', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Action expirée, recommencez.');

            return $back;
        }

        $day = Day::parse(trim((string) $request->request->get('date')));
        $cents = $this->parseCents((string) $request->request->get('amount'));
        $note = trim((string) $request->request->get('note'));

        if (null === $day || $day > Day::today() || null === $cents || mb_strlen($note) > 255) {
            $this->addFlash('error', 'Le solde n\'est pas valide : date (pas dans l\'avenir) et montant sont obligatoires.');

            return $back;
        }

        $this->entityManager->persist(new CashCount(
            $day,
            $cents,
            $request->request->getBoolean('verified'),
            '' === $note ? null : $note,
            $this->userId(),
        ));
        $this->entityManager->flush();

        $this->securityLogger->info('Solde de caisse declare', [
            'event' => 'cash_count',
            'user' => $this->getUser()?->getUserIdentifier(),
            'date' => $day->format('Y-m-d'),
            'verified' => $request->request->getBoolean('verified'),
        ]);
        $this->addFlash('success', 'Solde enregistré.');

        return $back;
    }

    /**
     * « 12,50 » ou « 12.5 » en centimes ; nul si ce n'est pas un montant.
     */
    private function parseCents(string $value): ?int
    {
        $value = str_replace([' ', "\u{a0}", ','], ['', '', '.'], trim($value));

        if (!preg_match('/^-?\d{1,7}(\.\d{1,2})?$/', $value)) {
            return null;
        }

        return (int) round((float) $value * 100);
    }

    private function userId(): ?int
    {
        return $this->getUser() instanceof User ? $this->getUser()->getId() : null;
    }
}
