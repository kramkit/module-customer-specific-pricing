<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Sync;

use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use KramKit\CustomerSpecificPricing\Model\Sync\ContractWriter;
use KramKit\CustomerSpecificPricing\Model\Sync\Revision;
use Magento\Authorization\Model\UserContextInterface as Actor;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SourceAccessTest extends TestCase
{
    #[DataProvider('denied')]
    public function testSourceMustBeExplicitlyGrantedBeforeAnyAgreementRead(
        string $grants,
        int $type,
        int $id
    ): void {
        $resources = $this->createMock(ResourceConnection::class);
        $resources->expects(self::never())->method('getConnection');
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->expects(self::once())->method('getValue')
            ->with(ContractWriter::SOURCES, ScopeInterface::SCOPE_WEBSITE, 2)->willReturn($grants);
        $service = new ContractWriter(
            $resources, $scope, $this->createStub(StoreManagerInterface::class),
            new Revision(new InputValidator()), $this->createStub(AgreementManager::class)
        );
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('not enabled for this website');
        $service->status(['website_id' => 2, 'external_source' => 'atlas', 'external_id' => 'line-1'], $type, $id);
    }

    public static function denied(): array
    {
        return [
            'default off' => ['', 0, 0],
            'different CLI source' => ['atlas2, beta', 0, 0],
            'no implicit integration' => ['atlas', Actor::USER_TYPE_INTEGRATION, 12],
            'integration mismatch' => ['atlas:123, beta:12', Actor::USER_TYPE_INTEGRATION, 12],
            'no implicit Admin' => ['atlas:12', Actor::USER_TYPE_ADMIN, 12],
        ];
    }
}
