<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Console\Command\ExpiringCommand;
use KramKit\CustomerSpecificPricing\Model\Agreement\ExpiryReport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ExpiringCommandTest extends TestCase
{
    public function testOutputsJsonLinesWithDefaultWindow(): void
    {
        $report = $this->createMock(ExpiryReport::class);
        $report->expects(self::once())->method('rows')->with('1', '30', false)->willReturn([
            ['agreement_id' => 1, 'sku' => '東京'], ['agreement_id' => 2, 'sku' => 'SKU']
        ]);
        $tester = new CommandTester(new ExpiringCommand($report));
        self::assertSame(0, $tester->execute(['--website' => '1']));
        self::assertSame("{\"agreement_id\":1,\"sku\":\"東京\"}\n{\"agreement_id\":2,\"sku\":\"SKU\"}\n", $tester->getDisplay());
    }

    public function testPassesRequestedFiltersAndHidesInternalErrors(): void
    {
        $report = $this->createMock(ExpiryReport::class);
        $report->expects(self::once())->method('rows')->with('2', '90', true)
            ->willThrowException(new \RuntimeException('private SQL'));
        $tester = new CommandTester(new ExpiringCommand($report));
        self::assertSame(1, $tester->execute(['--website' => '2', '--days' => '90', '--include-renewed' => true]));
        self::assertSame("Expiry report failed because of an internal error.\n", $tester->getDisplay());
    }

    public function testRejectsMissingWebsite(): void
    {
        $resource = $this->createMock(\Magento\Framework\App\ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $tester = new CommandTester(new ExpiringCommand(new ExpiryReport($resource)));
        self::assertSame(2, $tester->execute([]));
        self::assertStringContainsString('website ID', $tester->getDisplay());
    }
}
