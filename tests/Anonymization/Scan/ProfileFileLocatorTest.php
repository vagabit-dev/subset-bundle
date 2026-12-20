<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Anonymization\Scan;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\Scan\ProfileFileLocator;

final class ProfileFileLocatorTest extends TestCase
{
    public function testUsesShortNamesUnlessThereIsACollision(): void
    {
        $locator = new ProfileFileLocator('/project/config/subset', '/project');

        self::assertSame(
            '/project/config/subset/anonymization/gdpr/Customer.yaml',
            $locator->entityFile('gdpr', 'App\\Entity\\Customer', ['App\\Entity\\Customer']),
        );
        self::assertSame(
            '/project/config/subset/anonymization/gdpr/Billing/Invoice.yaml',
            $locator->entityFile('gdpr', 'App\\Entity\\Billing\\Invoice', [
                'App\\Entity\\Billing\\Invoice',
                'App\\Entity\\Sales\\Invoice',
            ]),
        );
        self::assertSame(
            '/project/config/subset/pending/gdpr/Sales/Invoice.pending.yaml',
            $locator->pendingFile('gdpr', 'App\\Entity\\Sales\\Invoice', [
                'App\\Entity\\Billing\\Invoice',
                'App\\Entity\\Sales\\Invoice',
            ], 'config'),
        );
    }
}