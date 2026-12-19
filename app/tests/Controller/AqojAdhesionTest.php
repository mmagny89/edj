<?php

namespace App\Tests\Controller;

use App\Entity\Member;
use App\Entity\MembershipApplication;
use App\Enum\MembershipType;
use App\Enum\PaymentMethod;
use App\Service\AqojSignature;
use App\Service\MembershipSeasons;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Verification d'adhesion pour aqoj (fiche F10) : appels signes de serveur a
 * serveur, une seule reponse negative, rien d'autre que « actif » et la fin de
 * la saison.
 */
final class AqojAdhesionTest extends WebTestCase
{
    private const SECRET = 'secret-de-test-aqoj-pas-un-vrai';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    /** Adresse propre a chaque test : les compteurs de debit survivent entre deux lancements. */
    private string $ip;

    protected function setUp(): void
    {
        $this->ip = '10.'.random_int(1, 254).'.'.random_int(1, 254).'.'.random_int(1, 254);
        $this->boot(self::SECRET);
    }

    protected function tearDown(): void
    {
        $this->purge();
        unset($_SERVER['AQOJ_PARTAGE_SECRET'], $_ENV['AQOJ_PARTAGE_SECRET']);
        parent::tearDown();
    }

    private function boot(string $secret): void
    {
        self::ensureKernelShutdown();
        $_SERVER['AQOJ_PARTAGE_SECRET'] = $_ENV['AQOJ_PARTAGE_SECRET'] = $secret;
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->purge();
    }

    private function purge(): void
    {
        $this->entityManager->createQuery('DELETE FROM '.MembershipApplication::class)->execute();
        $this->entityManager->createQuery('DELETE FROM '.Member::class)->execute();
    }

    private function create(bool $validated = true, ?string $email = 'camille@example.test', ?\DateTimeImmutable $submittedAt = null, bool $anonymized = false): MembershipApplication
    {
        $member = new Member('EDJ-'.random_int(100000, 999999));
        $application = (new MembershipApplication())
            ->setLastName('Durand')
            ->setFirstName('Camille')
            ->setBirthDate(new \DateTimeImmutable('1990-04-02'))
            ->setPostalCode('89300')
            ->setCity('Joigny')
            ->setEmail($email)
            ->setMembershipType(MembershipType::Individual)
            ->setSignaturePlace('Joigny')
            ->setSignatureName('Camille Durand')
            ->setMember($member);

        if (null !== $submittedAt) {
            $application->setSubmittedAt($submittedAt);
        }
        if ($validated) {
            $application->validate(PaymentMethod::Cheque, null);
        }
        if ($anonymized) {
            $application->anonymize();
        }

        $this->entityManager->persist($member);
        $this->entityManager->persist($application);
        $this->entityManager->flush();

        return $application;
    }

    /**
     * Joue le role d'aqoj : corps JSON, horodatage et signature.
     *
     * @param array<string, mixed>|string $payload
     */
    private function call(string $action, array|string $payload, ?int $timestamp = null, ?string $signature = null, bool $sign = true, string $secret = self::SECRET): void
    {
        $body = \is_string($payload) ? $payload : json_encode($payload, \JSON_THROW_ON_ERROR);
        $timestamp ??= time();
        $server = ['REMOTE_ADDR' => $this->ip, 'CONTENT_TYPE' => 'application/json'];
        if ($sign) {
            $server['HTTP_X_AQOJ_HORODATAGE'] = (string) $timestamp;
            $server['HTTP_X_AQOJ_SIGNATURE'] = $signature ?? hash_hmac('sha256', $timestamp."\n".$body, $secret);
        }

        $this->client->request('POST', '/api/aqoj/adhesion/'.$action, server: $server, content: $body);
    }

    private function seasonEnd(): string
    {
        return sprintf('%d-09-30', MembershipSeasons::of(new \DateTimeImmutable()));
    }

    /** F10-S01 */
    public function testVerifyReturnsActiveAndSeasonEndForAMemberUpToDate(): void
    {
        $application = $this->create();

        $this->call('verifier', ['numero' => $application->getMember()->getNumber(), 'email' => 'camille@example.test']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['actif' => true, 'jusqu_au' => $this->seasonEnd()], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    /** F10-S02 : aqoj ne garde pas l'e-mail, le numero suffit. */
    public function testStatusReturnsActiveAndSeasonEndFromTheNumberAlone(): void
    {
        $application = $this->create();

        $this->call('statut', ['numero' => $application->getMember()->getNumber()]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['actif' => true, 'jusqu_au' => $this->seasonEnd()], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    /**
     * F10-S03 : numero inconnu, e-mail faux, expire, anonymise (et en attente,
     * annule, sans e-mail) : meme statut, memes octets.
     */
    public function testEveryNegativeCaseGivesTheSameResponse(): void
    {
        $cases = [];
        $cases['inconnu'] = ['EDJ-000000', 'camille@example.test'];
        $cases['email faux'] = [$this->create()->getMember()->getNumber(), 'autre@example.test'];
        $cases['expire'] = [$this->create(submittedAt: new \DateTimeImmutable('-2 years'))->getMember()->getNumber(), 'camille@example.test'];
        $cases['anonymise'] = [$this->create(anonymized: true)->getMember()->getNumber(), 'camille@example.test'];
        $cases['en attente'] = [$this->create(validated: false)->getMember()->getNumber(), 'camille@example.test'];
        $cancelled = $this->create();
        $cancelled->cancel(null);
        $this->entityManager->flush();
        $cases['annule'] = [$cancelled->getMember()->getNumber(), 'camille@example.test'];
        $cases['sans e-mail'] = [$this->create(email: null)->getMember()->getNumber(), ''];

        $responses = [];
        foreach ($cases as $label => [$number, $email]) {
            $this->call('verifier', ['numero' => $number, 'email' => $email]);
            $responses[$label] = [$this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent()];
        }

        foreach ($responses as $label => $response) {
            self::assertSame([200, '{"actif":false}'], $response, $label);
        }

        // Meme chose pour `statut` : inconnu, expire et anonymise.
        foreach (['inconnu' => 'EDJ-000000', 'expire' => $cases['expire'][0], 'anonymise' => $cases['anonymise'][0]] as $label => $number) {
            $this->call('statut', ['numero' => $number]);
            self::assertSame('{"actif":false}', (string) $this->client->getResponse()->getContent(), $label);
        }
    }

    /** F10-S07 : e-mail en majuscules ou avec espaces accepte ; fiche sans e-mail inactive. */
    public function testEmailIsNormalisedAndAMemberWithoutEmailCannotVerify(): void
    {
        $withEmail = $this->create();
        $without = $this->create(email: null);

        $this->call('verifier', ['numero' => strtolower($withEmail->getMember()->getNumber()), 'email' => '  CAMILLE@EXAMPLE.TEST ']);
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['actif']);

        $this->call('verifier', ['numero' => $without->getMember()->getNumber(), 'email' => '']);
        self::assertFalse(json_decode((string) $this->client->getResponse()->getContent(), true)['actif']);
    }

    /** F10-S04 */
    public function testMissingWrongOrStaleSignatureIsRefusedWithoutDetail(): void
    {
        $application = $this->create();
        $payload = ['numero' => $application->getMember()->getNumber(), 'email' => 'camille@example.test'];

        $attempts = [
            'absente' => fn () => $this->call('verifier', $payload, sign: false),
            'fausse' => fn () => $this->call('verifier', $payload, signature: str_repeat('0', 64)),
            'autre secret' => fn () => $this->call('verifier', $payload, secret: 'un-autre-secret'),
            'rejouee apres 5 min' => fn () => $this->call('verifier', $payload, timestamp: time() - 301),
            'dans le futur' => fn () => $this->call('verifier', $payload, timestamp: time() + 301),
            'corps modifie' => fn () => $this->call('verifier', $payload, signature: hash_hmac('sha256', time()."\n{}", self::SECRET)),
        ];

        foreach ($attempts as $label => $attempt) {
            $attempt();
            self::assertResponseStatusCodeSame(401, $label);
            self::assertSame('{}', (string) $this->client->getResponse()->getContent(), $label);
        }

        // Le meme ordre pour `statut`.
        $this->call('statut', ['numero' => $payload['numero']], sign: false);
        self::assertResponseStatusCodeSame(401);
    }

    /** F10-S05 : secret absent = fonction desactivee. */
    public function testWithoutSecretTheEndpointsDoNotExist(): void
    {
        $this->boot('');
        $payload = ['numero' => 'EDJ-0001', 'email' => 'camille@example.test'];

        $this->call('verifier', $payload, secret: self::SECRET);
        self::assertResponseStatusCodeSame(404);

        $this->call('statut', ['numero' => 'EDJ-0001'], secret: self::SECRET);
        self::assertResponseStatusCodeSame(404);
    }

    /** F10-S05 : JSON invalide ou champs absents. */
    public function testInvalidJsonOrMissingFieldsGiveBadRequest(): void
    {
        foreach (['pas du json', '[1,2]', '{"numero":"EDJ-0001"}', '{"numero":12,"email":"a@b.test"}', '{"numero":"EDJ-0001","email":null}'] as $body) {
            $this->call('verifier', $body);
            self::assertResponseStatusCodeSame(400, $body);
        }

        $this->call('statut', '{"email":"a@b.test"}');
        self::assertResponseStatusCodeSame(400);

        $this->call('statut', str_repeat('x', 5000));
        self::assertResponseStatusCodeSame(400);
    }

    /** F10-S06 : le 31e appel d'une meme minute depuis la meme IP recoit 429. */
    public function testThirtyFirstCallInAMinuteIsRateLimited(): void
    {
        $payload = ['numero' => 'EDJ-000000', 'email' => 'x@example.test'];

        for ($i = 1; $i <= 30; ++$i) {
            $this->call('verifier', $payload);
            self::assertResponseStatusCodeSame(200, "appel $i");
        }

        $this->call('verifier', $payload);
        self::assertResponseStatusCodeSame(429);

        // Une autre IP n'est pas touchee.
        $this->ip = '10.200.'.random_int(1, 254).'.'.random_int(1, 254);
        $this->call('verifier', $payload);
        self::assertResponseStatusCodeSame(200);
    }

    /** F10-S08 : seulement `actif` et `jusqu_au` ; journaux sans numero ni e-mail. */
    public function testResponseHoldsOnlyTheTwoKeysAndLogsCarryNoNumberNorEmail(): void
    {
        $application = $this->create();
        $number = $application->getMember()->getNumber();

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $level.' '.$message.' '.json_encode($context);
            }
        };
        // Sans cela le noyau redemarre entre deux requetes et reprend le vrai journal.
        $this->client->disableReboot();
        static::getContainer()->set('monolog.logger.security', $logger);

        $this->call('verifier', ['numero' => $number, 'email' => 'camille@example.test']);
        $keys = array_keys(json_decode((string) $this->client->getResponse()->getContent(), true));
        sort($keys);
        self::assertSame(['actif', 'jusqu_au'], $keys);
        self::assertStringNotContainsString('Durand', (string) $this->client->getResponse()->getContent());

        // Une signature fausse est journalisee, sans corps ni numero.
        $this->call('verifier', ['numero' => $number, 'email' => 'camille@example.test'], signature: str_repeat('0', 64));
        self::assertResponseStatusCodeSame(401);

        self::assertNotSame([], $logger->lines, 'le refus de signature doit etre journalise');
        foreach ($logger->lines as $line) {
            self::assertStringNotContainsString($number, $line);
            self::assertStringNotContainsString('camille@example.test', $line);
            self::assertStringNotContainsString(self::SECRET, $line);
        }
    }

    /** F10-S04 / S08 : aucune session ni cookie n'accompagne la reponse. */
    public function testNoSessionCookieIsSet(): void
    {
        $this->call('verifier', ['numero' => 'EDJ-000000', 'email' => 'x@example.test']);

        self::assertCount(0, $this->client->getResponse()->headers->getCookies());
    }

    public function testSignatureServiceIsWiredFromTheEnvironment(): void
    {
        self::assertTrue(static::getContainer()->get(AqojSignature::class)->isEnabled());
    }
}
