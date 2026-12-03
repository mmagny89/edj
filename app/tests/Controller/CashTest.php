<?php

namespace App\Tests\Controller;

use App\Entity\CashCount;
use App\Entity\CashMovement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CashTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->purge();
        $provider = static::getContainer()->get('security.user.provider.concrete.test_memory_provider');
        $this->client->loginUser($provider->loadUserByIdentifier('contributeur@example.test'));
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testMovementsAndCountAreRecorded(): void
    {
        $crawler = $this->client->request('GET', '/admin/comptabilite/caisse');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[action$="/caisse/mouvement"]')->form([
            'label' => 'Test caisse entree', 'date' => '2020-12-05', 'amount' => '12,50', 'direction' => 'entree',
        ]));
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('form[action$="/caisse/mouvement"]')->form([
            'label' => 'Test caisse sortie', 'date' => '2020-12-06', 'amount' => '2', 'direction' => 'sortie',
        ]));
        $crawler = $this->client->followRedirect();

        $cents = array_map(
            static fn (CashMovement $m) => $m->getAmountCents(),
            $this->em->getRepository(CashMovement::class)->findBy(['label' => ['Test caisse entree', 'Test caisse sortie']], ['id' => 'ASC']),
        );
        self::assertSame([1250, -200], $cents);

        $this->client->submit($crawler->filter('form[action$="/caisse/solde"]')->form([
            'date' => '2020-12-06', 'amount' => '10,50', 'note' => 'Test caisse', 'verified' => '1',
        ]));

        $count = $this->em->getRepository(CashCount::class)->findOneBy(['note' => 'Test caisse']);
        self::assertNotNull($count);
        self::assertSame(1050, $count->getAmountCents());
        self::assertTrue($count->isVerified());
    }

    public function testAnInvalidAmountIsRefused(): void
    {
        $crawler = $this->client->request('GET', '/admin/comptabilite/caisse');
        $this->client->submit($crawler->filter('form[action$="/caisse/mouvement"]')->form([
            'label' => 'Test caisse invalide', 'date' => '2020-12-05', 'amount' => 'abc',
        ]));

        self::assertNull($this->em->getRepository(CashMovement::class)->findOneBy(['label' => 'Test caisse invalide']));
    }

    private function purge(): void
    {
        $this->em->createQuery('DELETE FROM '.CashMovement::class.' m WHERE m.label LIKE :l')->setParameter('l', 'Test caisse%')->execute();
        $this->em->createQuery('DELETE FROM '.CashCount::class.' c WHERE c.note = :n')->setParameter('n', 'Test caisse')->execute();
        $this->em->clear();
    }
}
