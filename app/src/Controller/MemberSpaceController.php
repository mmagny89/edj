<?php

namespace App\Controller;

use App\Entity\Member;
use App\Entity\MembershipApplication;
use App\Enum\MembershipType;
use App\Form\MemberAccessRequestType;
use App\Form\MemberEditType;
use App\Repository\MemberRepository;
use App\Repository\MembershipApplicationRepository;
use App\Service\MemberAccessLink;
use App\Service\MembershipCardRenderer;
use App\Service\MembershipNotifier;
use App\Service\MembershipSeasons;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Espace adherent : consulter sa fiche et telecharger sa carte, sans compte ni
 * mot de passe.
 *
 * Le parcours tient en trois pages : on saisit son numero, on recoit un lien
 * signe par courriel, le lien ouvre la fiche. Rien d'autre n'y mene — une URL
 * sans signature valable est refusee, quel que soit le numero.
 *
 * La reponse a une demande est toujours la meme, que le numero existe ou non :
 * sinon, le formulaire devient un moyen de savoir qui est adherent.
 */
final class MemberSpaceController extends AbstractController
{
    public function __construct(
        private readonly MemberRepository $members,
        private readonly MembershipApplicationRepository $applications,
        private readonly MemberAccessLink $links,
        private readonly MembershipNotifier $notifier,
        #[Target('member_access_request.limiter')]
        private readonly RateLimiterFactoryInterface $memberAccessRequestLimiter,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/adhesion/ma-fiche', name: 'member_access_request', methods: ['GET', 'POST'])]
    public function request(Request $request): Response
    {
        $form = $this->createForm(MemberAccessRequestType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Le plafond se consomme a l'envoi et non a l'affichage : un
            // visiteur qui recharge la page ne s'en prive pas lui-meme.
            if (!$this->memberAccessRequestLimiter->create($request->getClientIp())->consume()->isAccepted()) {
                return $this->render('site/membership_throttled.html.twig', [], new Response('', Response::HTTP_TOO_MANY_REQUESTS));
            }

            $this->sendLink(mb_strtoupper(trim((string) $form->get('number')->getData())));

            return $this->redirectToRoute('member_access_sent');
        }

        return $this->render('site/member_access.html.twig', ['form' => $form]);
    }

    #[Route('/adhesion/ma-fiche/envoye', name: 'member_access_sent', methods: ['GET'])]
    public function sent(): Response
    {
        return $this->render('site/member_access_sent.html.twig');
    }

    #[Route('/adhesion/espace/{number}', name: 'member_space', methods: ['GET'], requirements: ['number' => Member::PREFIX.'\d+'])]
    public function space(Request $request, string $number): Response
    {
        $application = $this->resolve($request, $number);
        if (!$application instanceof MembershipApplication) {
            return $application;
        }

        return $this->render('site/member_space.html.twig', [
            'application' => $application,
            'cardUrl' => $application->getMember()
                ? $this->links->cardUrl($application->getMember(), $this->links->expirationOf($request))
                : null,
        ]);
    }

    #[Route('/adhesion/modification/termine', name: 'member_edit_done', methods: ['GET'])]
    public function editDone(Request $request): Response
    {
        $session = $request->getSession();
        $summary = $session instanceof FlashBagAwareSessionInterface ? ($session->getFlashBag()->get('member_edit_done')[0] ?? null) : null;

        // Page rechargee ou ouverte a la main : plus de recapitulatif, on repart
        // de la demande de lien.
        if (null === $summary) {
            return $this->redirectToRoute('membership_change_request');
        }

        return $this->render('site/member_edit_done.html.twig', $summary);
    }

    /**
     * Modifier sa fiche (coordonnees, responsable legal, autorisations) et, pour
     * un consommateur de la saison en cours, passer a une formule annuelle sans
     * attendre la saison suivante.
     *
     * On n'y arrive que par le lien du parcours « Renouveler ou modifier » : la
     * page de renouvellement y redirige quand l'adhesion de la saison existe.
     * L'espace « Ma fiche », lui, reste en lecture seule.
     *
     * Comme pour le bureau, une adhesion validee redevient « en attente » des
     * qu'une cotisation est a payer : la carte n'est plus delivree tant
     * qu'elle n'est pas encaissee.
     */
    #[Route('/adhesion/espace/{number}/modifier', name: 'member_edit', methods: ['GET', 'POST'], requirements: ['number' => Member::PREFIX.'\\d+'])]
    public function edit(Request $request, string $number): Response
    {
        $member = $this->members->findOneByNumber($number);
        if (!$this->links->isValid($request) || !$member instanceof Member) {
            return $this->render('site/member_link_expired.html.twig', ['retry' => 'membership_change_request'], new Response('', Response::HTTP_FORBIDDEN));
        }

        // La fiche de la saison en cours, pas la derniere venue : c'est elle
        // qu'on modifie.
        $application = $this->applications->findInSeason($member, MembershipSeasons::of(new \DateTimeImmutable()));
        if (!$application instanceof MembershipApplication || $application->isAnonymized()) {
            return $this->render('site/member_link_expired.html.twig', ['retry' => 'membership_change_request'], new Response('', Response::HTTP_NOT_FOUND));
        }

        $canUpgrade = $application->canBecomeAnnual(MembershipSeasons::of(new \DateTimeImmutable()));
        $from = $application->getMembershipType();
        $form = $this->createForm(MemberEditType::class, $application, ['allow_upgrade' => $canUpgrade]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $application->clearGuardianUnlessMinor();
            $upgraded = $canUpgrade && null !== $from && $from !== $application->getMembershipType();

            if ($upgraded) {
                if (MembershipType::Family !== $application->getMembershipType()) {
                    $application->setPrincipalMemberName(null);
                }

                $application->recordFormulaChange($from, null);
                if (($application->amountDue() ?? 0) > 0 && $application->isValidated()) {
                    $application->reopen(null);
                }
            }
            $this->entityManager->flush();

            $this->notifier->notifyChange($application, $upgraded);

            // Redirection apres enregistrement : Turbo n'affiche pas une reponse 200
            // a un POST (il attend une redirection), et un rafraichissement ne doit
            // pas renvoyer le formulaire. Le recapitulatif voyage en flash.
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->set('member_edit_done', [[
                    'firstName' => $application->getFirstName(),
                    'upgraded' => $upgraded,
                    'formula' => mb_strtolower($application->getMembershipType()?->label() ?? ''),
                    'due' => ($application->amountDue() ?? 0) > 0,
                    'dueLabel' => $application->amountDueLabel(),
                ]]);
            }

            return $this->redirectToRoute('member_edit_done');
        }

        return $this->render('site/member_edit.html.twig', ['form' => $form, 'application' => $application, 'canUpgrade' => $canUpgrade]);
    }

    /**
     * La carte ne se telecharge qu'une fois l'adhesion validee : une carte
     * remise avant encaissement vaudrait acceptation.
     */
    #[Route('/adhesion/espace/{number}/carte.pdf', name: 'member_card', methods: ['GET'], requirements: ['number' => Member::PREFIX.'\d+'])]
    public function card(Request $request, string $number, MembershipCardRenderer $renderer): Response
    {
        $application = $this->resolve($request, $number);
        if (!$application instanceof MembershipApplication) {
            return $application;
        }

        if (!$application->isValidated()) {
            $this->addFlash('error', "Votre carte sera disponible dès que l'association aura validé votre adhésion.");

            return $this->redirectToRoute('member_access_request');
        }

        $response = new Response($renderer->render($application), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $renderer->filename($application)),
        ]);
        // Une carte nominative ne se garde ni dans le cache du navigateur ni
        // dans celui d'un intermediaire.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * Verifie la signature puis retrouve le bulletin. Renvoie le bulletin, ou
     * la reponse a servir quand l'acces est refuse.
     */
    private function resolve(Request $request, string $number): MembershipApplication|Response
    {
        if (!$this->links->isValid($request)) {
            return $this->render('site/member_link_expired.html.twig', [], new Response('', Response::HTTP_FORBIDDEN));
        }

        $member = $this->members->findOneByNumber($number);
        $application = $member instanceof Member ? $this->applications->findLatestForMember($member) : null;

        // Signature valable mais bulletin disparu ou anonymise depuis l'envoi :
        // la meme page que pour un lien perime, qui dit quoi faire.
        return $application ?? $this->render('site/member_link_expired.html.twig', [], new Response('', Response::HTTP_NOT_FOUND));
    }

    /**
     * Envoie le lien si le numero correspond a une adhesion consultable.
     * Silencieuse dans tous les autres cas : l'appelant repond pareil.
     */
    private function sendLink(string $number): void
    {
        $member = $this->members->findOneByNumber($number);
        if (!$member instanceof Member) {
            return;
        }

        $application = $this->applications->findLatestForMember($member);
        if (!$application instanceof MembershipApplication) {
            return;
        }

        $this->notifier->sendAccessLink($application, $this->links->sheetUrl($member));
    }
}
