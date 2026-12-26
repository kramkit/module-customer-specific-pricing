<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Agreement;

use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewal;
use KramKit\CustomerSpecificPricing\Model\Agreement\BulkRenewalWorkflow;
use KramKit\CustomerSpecificPricing\Model\Agreement\Renewal;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\Session;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Session\Storage;
use PHPUnit\Framework\TestCase;

final class BulkRenewalWorkflowTest extends TestCase
{
    private const ACTOR_ID = 17;
    private const END = '2099-02-01 00:00:00';
    private const REVIEWS = [
        12 => ['changes' => ['price_type' => 'fixed', 'price_value' => '19.0000'], 'snapshot' => 'previous']
    ];
    private Session $session;
    private DataObject $user;
    private BulkRenewal $bulk;
    private Renewal $renewal;
    private BulkRenewalWorkflow $workflow;
    private array $permissions;

    protected function setUp(): void
    {
        $this->session = (new \ReflectionClass(Session::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($this->session, 'storage'))->setValue($this->session, new Storage());
        $this->user = new DataObject(['id' => self::ACTOR_ID]);
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($this->user);
        $this->bulk = $this->createMock(BulkRenewal::class);
        $this->renewal = $this->createMock(Renewal::class);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(fn ($resource) => $this->permissions[$resource] ?? false);
        $this->permissions = [
            BulkRenewalWorkflow::MANAGE_RESOURCE => true,
            BulkRenewalWorkflow::BULK_RESOURCE => true,
            BulkRenewalWorkflow::APPROVE_INCREASE_RESOURCE => false
        ];
        $this->workflow = new BulkRenewalWorkflow($this->bulk, $this->renewal, $auth, $this->session, $authorization);
    }

    public function testIncreaseRequiresPermissionAndSeparatelyAcknowledgedConfirmation(): void
    {
        $this->bulk->expects(self::once())->method('preview')->with('12', self::END, '+5')
            ->willReturn(['reviews' => self::REVIEWS, 'increases' => 1]);
        $this->renewal->expects(self::once())->method('scheduleMany')->with(self::REVIEWS, self::ACTOR_ID)
            ->willReturn([12 => 13]);

        $this->workflow->preview('12', self::END, '+5');
        $token = $this->workflow->getReview()['token'];
        $this->assertRejected(fn () => $this->workflow->apply($token, '1', '1'), 'cannot approve');
        $this->permissions[BulkRenewalWorkflow::APPROVE_INCREASE_RESOURCE] = true;
        $this->assertRejected(fn () => $this->workflow->apply($token, '', '1'), 'Confirm');
        $this->assertRejected(fn () => $this->workflow->apply($token, '1', '0'), 'Acknowledge');
        self::assertSame([12 => 13], $this->workflow->apply($token, '1', '1'));
        self::assertNull($this->workflow->getReview());
        self::assertSame([], $this->workflow->getDraft());
        $this->assertRejected(fn () => $this->workflow->apply($token, '1', '1'), 'Review');
    }

    public function testStaleWriteAttemptConsumesReviewAndPreservesEditableInput(): void
    {
        $this->bulk->expects(self::once())->method('preview')->willReturn(['reviews' => self::REVIEWS, 'increases' => 0]);
        $this->renewal->expects(self::once())->method('scheduleMany')->with(self::REVIEWS, self::ACTOR_ID)
            ->willThrowException(new LocalizedException(__('The agreement has changed.')));
        $this->workflow->preview('12', self::END, '');
        $token = $this->workflow->getReview()['token'];
        $this->assertRejected(fn () => $this->workflow->apply($token, '1', null), 'has changed');
        $this->assertRejected(fn () => $this->workflow->apply($token, '1', null), 'Review');
        self::assertSame('12', $this->workflow->getDraft()['agreement_ids']);
    }

    public function testStartingFromSelectedRowsDiscardsEarlierReviewAndCarriesOnlyIds(): void
    {
        $this->bulk->expects(self::once())->method('preview')->willReturn(['reviews' => self::REVIEWS, 'increases' => 1]);
        $this->bulk->expects(self::once())->method('validateAgreementIds')->with(['98', '12'])->willReturn([12, 98]);
        $this->renewal->expects(self::never())->method('scheduleMany');
        $this->permissions[BulkRenewalWorkflow::APPROVE_INCREASE_RESOURCE] = true;
        $this->workflow->preview('12', self::END, '+5');
        $token = $this->workflow->getReview()['token'];
        $this->workflow->startDraft(['98', '12']);

        self::assertSame(
            ['agreement_ids' => '12, 98', 'ends_at' => '', 'adjustment' => ''],
            $this->workflow->getDraft()
        );
        self::assertNull($this->workflow->getReview());
        $this->assertRejected(fn () => $this->workflow->apply($token, '1', '1'), 'Review');
    }

    public function testInvalidSelectionAlsoDiscardsEarlierReview(): void
    {
        $this->bulk->expects(self::once())->method('preview')->willReturn(['reviews' => self::REVIEWS, 'increases' => 0]);
        $this->bulk->expects(self::once())->method('validateAgreementIds')->with(null)
            ->willThrowException(new LocalizedException(__('Enter between 1 and 100 distinct agreement IDs.')));
        $this->renewal->expects(self::never())->method('scheduleMany');
        $this->workflow->preview('12', self::END, '');
        $this->assertRejected(fn () => $this->workflow->startDraft(null), 'Enter between 1 and 100');
        self::assertNull($this->workflow->getReview());
        self::assertSame([], $this->workflow->getDraft());
    }

    public function testApplyRejectsMissingPermissionsExpiredReviewAndChangedActor(): void
    {
        $this->bulk->expects(self::exactly(2))->method('preview')->willReturn(['reviews' => self::REVIEWS, 'increases' => 0]);
        $this->renewal->expects(self::never())->method('scheduleMany');
        $this->workflow->preview('12', self::END, '');
        $token = $this->workflow->getReview()['token'];
        foreach ([BulkRenewalWorkflow::MANAGE_RESOURCE, BulkRenewalWorkflow::BULK_RESOURCE] as $resource) {
            $this->permissions[$resource] = false;
            self::assertNull($this->workflow->getReview());
            $this->assertRejected(fn () => $this->workflow->apply($token, '1', '1'), 'cannot use mass renewal');
            $this->permissions[$resource] = true;
        }
        $this->user->setId(self::ACTOR_ID + 1);
        $this->assertRejected(fn () => $this->workflow->apply($token, '1', '1'), 'Review');

        $this->user->setId(self::ACTOR_ID);
        $this->workflow->preview('12', self::END, '');
        $token = $this->workflow->getReview()['token'];
        foreach ($this->session->getData() as $key => $value) {
            if (is_array($value) && ($value['token'] ?? null) === $token) {
                $this->session->setData($key, array_replace($value, ['expires_at' => time() - 1]));
            }
        }
        $this->assertRejected(fn () => $this->workflow->apply($token, '1', '1'), 'Review');
        self::assertNull($this->workflow->getReview());
    }

    private function assertRejected(callable $operation, string $message): void
    {
        try {
            $operation();
            self::fail('Expected the operation to be rejected.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }
}
