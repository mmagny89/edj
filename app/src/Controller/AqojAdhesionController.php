<?php

namespace App\Controller;

use App\Service\AdhesionVerifier;
use App\Service\AqojSignature;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Verification d'adhesion pour aqoj, de serveur a serveur.
 *
 * Hors pare-feu de session (security.yaml) : ni cookie ni CSRF, l'appel porte
 * sa propre signature. Le site ne revele rien d'autre que « actif » et la fin de
 * la saison : une seule reponse negative pour tous les cas d'echec, et ni
 * numero ni adresse dans les journaux.
 *
 * Ordre des controles : fonction desactivee (404), plafond par IP, signature
 * (401), plafond global, forme du corps (400). Le plafond par IP s'applique avant
 * la signature, pour borner aussi qui cherche a la deviner ; le plafond global
 * ne se consomme qu'apres, pour qu'un inconnu ne puisse pas priver aqoj de ses
 * propres appels.
 */
final class AqojAdhesionController extends AbstractController
{
    private const MAX_BODY_BYTES = 2048;

    public function __construct(
        private readonly AqojSignature $signature,
        private readonly AdhesionVerifier $verifier,
        #[Target('aqoj_adhesion_ip.limiter')]
        private readonly RateLimiterFactoryInterface $ipLimiter,
        #[Target('aqoj_adhesion_global.limiter')]
        private readonly RateLimiterFactoryInterface $globalLimiter,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $securityLogger,
    ) {
    }

    #[Route('/api/aqoj/adhesion/verifier', name: 'aqoj_adhesion_verify', methods: ['POST'])]
    public function verify(Request $request): Response
    {
        return $this->handle($request, ['numero', 'email'], fn (array $data): ?string => $this->verifier->verify($data['numero'], $data['email']));
    }

    #[Route('/api/aqoj/adhesion/statut', name: 'aqoj_adhesion_status', methods: ['POST'])]
    public function status(Request $request): Response
    {
        return $this->handle($request, ['numero'], fn (array $data): ?string => $this->verifier->status($data['numero']));
    }

    /**
     * @param list<string>                             $fields champs texte obligatoires du corps
     * @param callable(array<string, string>): ?string $check  fin de saison, ou null si pas a jour
     */
    private function handle(Request $request, array $fields, callable $check): Response
    {
        if (!$this->signature->isEnabled()) {
            return $this->reply(Response::HTTP_NOT_FOUND);
        }

        if (!$this->ipLimiter->create($request->getClientIp())->consume()->isAccepted()) {
            return $this->reply(Response::HTTP_TOO_MANY_REQUESTS);
        }

        $body = $request->getContent();
        if (!$this->signature->isValid($request->headers->get('X-Aqoj-Horodatage'), $request->headers->get('X-Aqoj-Signature'), $body)) {
            // Ni corps, ni numero, ni valeur d'en-tete : seulement le fait.
            $this->securityLogger->warning('Appel aqoj refuse : signature absente, fausse ou horodatage hors tolerance.', ['event' => 'aqoj_signature_refused']);

            return $this->reply(Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->globalLimiter->create('global')->consume()->isAccepted()) {
            return $this->reply(Response::HTTP_TOO_MANY_REQUESTS);
        }

        $data = \strlen($body) <= self::MAX_BODY_BYTES ? json_decode($body, true) : null;
        if (!\is_array($data)) {
            return $this->reply(Response::HTTP_BAD_REQUEST);
        }
        $values = [];
        foreach ($fields as $field) {
            if (!isset($data[$field]) || !\is_string($data[$field])) {
                return $this->reply(Response::HTTP_BAD_REQUEST);
            }
            $values[$field] = $data[$field];
        }

        $until = $check($values);

        return $this->reply(Response::HTTP_OK, null === $until ? ['actif' => false] : ['actif' => true, 'jusqu_au' => $until]);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function reply(int $status, ?array $payload = null): JsonResponse
    {
        $response = new JsonResponse($payload ?? new \stdClass(), $status);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
