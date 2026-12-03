<?php

namespace App\Tests\Entity;

use App\Entity\MembershipApplication;
use App\Enum\MembershipStatus;
use App\Enum\MembershipType;
use PHPUnit\Framework\TestCase;

final class InitialStatusTest extends TestCase
{
    public function testAConsumerApplicationIsValidatedOnArrival(): void
    {
        $application = (new MembershipApplication())->setMembershipType(MembershipType::Consumer)
            ->setBirthDate(new \DateTimeImmutable('1990-01-01'));

        $application->settleInitialStatus();

        self::assertSame(MembershipStatus::Validated, $application->getStatus());
    }

    public function testAnAnnualApplicationWaitsForItsContribution(): void
    {
        $application = (new MembershipApplication())->setMembershipType(MembershipType::Individual)
            ->setBirthDate(new \DateTimeImmutable('1990-01-01'));

        $application->settleInitialStatus();

        self::assertSame(MembershipStatus::Pending, $application->getStatus());
        self::assertSame('En attente de cotisation', $application->getStatus()->label());
    }
}
