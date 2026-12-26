<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Test\Unit\Adminhtml;

use DOMDocument;
use DOMXPath;
use KramKit\CustomerSpecificPricing\Block\Adminhtml\Workbench;
use KramKit\CustomerSpecificPricing\Model\Agreement\InputValidator;
use KramKit\CustomerSpecificPricing\Model\Agreement\Renewal;
use KramKit\CustomerSpecificPricing\Model\AgreementManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;

class WorkbenchTemplateTest extends TestCase
{
    public function testMerchantInputsAndSimulationResultsAreEscaped(): void
    {
        $html = $this->render(true);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('name="price_value"', $html);
        self::assertStringContainsString('name="form_key"', $html);
        self::assertStringContainsString('CSV batches', $html);
        self::assertStringContainsString('Price list revision', $html);
        self::assertStringContainsString('Bulk renewals', $html);
        self::assertStringContainsString('CLI', $html);
    }

    public function testViewOnlyRoleCanSimulateWithoutMutationForms(): void
    {
        $html = $this->render(false);
        self::assertStringContainsString('name="store_id"', $html);
        self::assertStringNotContainsString('name="price_value"', $html);
        self::assertStringNotContainsString('kramkit-csp-revoke', $html);
        self::assertStringNotContainsString('CSV batches', $html);
        self::assertStringNotContainsString('Price list revision', $html);
        self::assertStringNotContainsString('Bulk renewals', $html);
        self::assertStringNotContainsString('Renew selected', $html);
        self::assertStringContainsString('Your role can view agreements.', $html);
    }

    public function testExternalAgreementIsReadOnlyAndExpiryFilterIsVisible(): void
    {
        $html = $this->render(true, ['external_source' => '<script>source</script>']);
        self::assertStringContainsString('Read only', $html);
        self::assertStringContainsString('Managed by &lt;script&gt;source&lt;/script&gt;', $html);
        self::assertStringContainsString('Active and ending within 30 days', $html);
        self::assertStringNotContainsString('Replace price</a>', $html);
        self::assertStringNotContainsString('Schedule renewal</a>', $html);
        self::assertStringNotContainsString('kramkit-csp-revoke', $html);
    }

    public function testViewOnlyRoleCanUseOwnershipStatusAndExpiryFilters(): void
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($this->render(false), LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);
        $status = "//select[@name='agreement_status']";
        foreach (['current', 'scheduled', 'expired', 'revoked', 'expires_7', 'expires_30', 'expires_90'] as $value) {
            self::assertSame(1, $xpath->query($status . "//option[@value='$value']")->length);
        }
        self::assertSame(1, $xpath->query($status . "//option[@value='expires_30' and @selected]")->length);
        self::assertSame(1, $xpath->query("//select[@name='agreement_ownership']/option[@value='manual']")->length);
        self::assertSame(1, $xpath->query("//select[@name='agreement_ownership']/option[@value='external' and @selected]")->length);
        self::assertSame(1, $xpath->query("//a[@href='/admin/*/*/index' and text()='Reset filters']")->length);
    }

    public function testRenewalReviewShowsTermsEscapesReferenceAndRequiresAcknowledgement(): void
    {
        $html = $this->render(true, ['ends_at' => '2099-01-01 00:00:00'], true);
        self::assertStringContainsString('Previous terms', $html);
        self::assertStringContainsString('Renewal terms', $html);
        self::assertStringContainsString('USD 12.5 fixed', $html);
        self::assertStringContainsString('10% off regular price', $html);
        self::assertStringContainsString('2099-01-01 00:00:00', $html);
        self::assertStringContainsString('name="review_token" value="reviewed-terms-token"', $html);
        self::assertStringContainsString('name="confirm" value="1" required', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    public function testBulkRenewalUsesAnIndependentFormAndSelectsOnlyEligibleRows(): void
    {
        $html = $this->render(true, ['ends_at' => '2099-01-01 00:00:00'], additionalRows: [
            ['agreement_id' => 2, 'revoked_at' => '2026-01-01 00:00:00'],
            ['agreement_id' => 3, 'external_source' => 'erp'],
            ['agreement_id' => 4, 'current_successor_id' => 100],
            ['agreement_id' => 5, 'price_list_id' => 42],
            ['agreement_id' => 6, 'ends_at' => '2026-01-01 00:00:00']
        ]);
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);
        $formId = 'csp-workbench-renew-selected';
        $form = "//form[@id='$formId' and @method='post' and @action='/admin/customerpricing/bulk/start']";
        $checkbox = "//input[@type='checkbox' and @form='$formId' and @name='agreement_ids[]']";
        self::assertSame(1, $xpath->query($form)->length);
        self::assertSame(1, $xpath->query($form . "/button[@type='submit' and text()='Renew selected']")->length);
        self::assertSame(1, $xpath->query($form . "/input[@name='form_key' and @value='form-key']")->length);
        self::assertSame(1, $xpath->query($checkbox)->length);
        self::assertSame(1, $xpath->query($checkbox . "[@value='1']/parent::td[not(preceding-sibling::td)]")->length);
        self::assertSame(0, $xpath->query($checkbox . '/ancestor::form')->length);
    }

    public function testAgreementManagerNeedsBulkPermissionToSelectRows(): void
    {
        $html = $this->render(true, ['ends_at' => '2099-01-01 00:00:00'], canManageBulk: false);
        self::assertStringContainsString('Schedule renewal</a>', $html);
        self::assertStringNotContainsString('Renew selected', $html);
        self::assertStringNotContainsString('name="agreement_ids[]"', $html);
    }

    private function render(
        bool $canManage,
        array $rowChanges = [],
        bool $showRenewal = false,
        ?bool $canManageBulk = null,
        array $additionalRows = []
    ): string {
        $block = $this->getMockBuilder(Workbench::class)->disableOriginalConstructor()->onlyMethods([
            'canManage', 'canManageBulk', 'canViewLists', 'getFilters', 'getRows', 'getWebsites', 'getSimulation', 'getStoreViews',
            'getUrl', 'getFormKey', 'getPageNumber', 'hasNextPage', 'getPageSize', 'hasLoadFailed',
            'hasInvalidFilters', 'getFormValue', 'getWebsiteLabel', 'getReplacementAgreement', 'hasReplacementRequested',
            'getRenewalAgreement', 'hasRenewalRequested', 'getRenewalReview', 'isRenewalReviewRequested',
            'getRenewalPriceEstimate'
        ])->getMock();
        $block->expects(self::atLeastOnce())->method('canManage')->willReturn($canManage);
        $block->method('canManageBulk')->willReturn($canManageBulk ?? $canManage);
        $block->method('canViewLists')->willReturn($canManage);
        $untrusted = '"><script>alert(1)</script>';
        $block->method('getFilters')->willReturn([
            'agreement_id' => '', 'website_id' => '', 'customer_id' => '', 'sku' => $untrusted, 'expires_within' => '30',
            'agreement_status' => '', 'agreement_ownership' => 'external'
        ]);
        $row = $rowChanges + [
            'agreement_id' => 1, 'website_id' => 1, 'customer_id' => 17, 'product_id' => 42,
            'sku' => $untrusted, 'reference' => $untrusted, 'currency_code' => 'USD',
            'min_qty' => '1.0000', 'price_type' => 'fixed', 'price_value' => '12.5000',
            'starts_at' => null, 'ends_at' => null, 'created_at' => '2026-01-01 12:00:00',
            'created_by' => 0, 'revoked_at' => null, 'revoked_by' => null
        ];
        $block->method('getRows')->willReturn([$row, ...array_map(static fn (array $changes) => $changes + $row, $additionalRows)]);
        $block->method('getWebsites')->willReturn([1 => ['id' => 1, 'name' => $untrusted, 'currency' => 'USD']]);
        $block->method('getWebsiteLabel')->willReturn($untrusted);
        $block->method('getStoreViews')->willReturn([['id' => 1, 'label' => $untrusted]]);
        $block->method('getSimulation')->willReturn([
            'input' => ['customer_id' => '17', 'sku' => $untrusted, 'qty' => '1', 'store_id' => '1'],
            'result' => ['enabled' => false, 'currency' => 'USD', 'regular' => 20.0, 'native' => 18.0,
                'price_list_id' => 42, 'price' => 12.5, 'agreement_id' => 1, 'candidates' => [1 => ['status' => 'selected', 'amount' => 12.5]]]
        ]);
        $block->method('getUrl')->willReturnCallback(static fn (string $route) => '/admin/' . $route);
        $block->method('getFormKey')->willReturn('form-key');
        $block->method('getPageNumber')->willReturn(1);
        $block->method('hasNextPage')->willReturn(false);
        $block->method('getPageSize')->willReturn(25);
        $block->method('hasLoadFailed')->willReturn(false);
        $block->method('hasInvalidFilters')->willReturn(false);
        $block->method('getFormValue')->willReturn($untrusted);
        $block->method('getReplacementAgreement')->willReturn(null);
        $block->method('hasReplacementRequested')->willReturn(false);
        $block->method('getRenewalAgreement')->willReturn($showRenewal ? $row : null);
        $block->method('hasRenewalRequested')->willReturn($showRenewal);
        $renewal = new Renewal(
            $this->createStub(ResourceConnection::class),
            $this->createStub(AgreementManager::class),
            new InputValidator()
        );
        (new \ReflectionProperty(Workbench::class, 'renewal'))->setValue($block, $renewal);
        $block->method('isRenewalReviewRequested')->willReturn($showRenewal);
        $block->method('getRenewalReview')->willReturn([
            'token' => 'reviewed-terms-token',
            'terms' => [
                'price_type' => 'percent', 'price_value' => '10.0000', 'currency_code' => 'USD',
                'starts_at' => '2099-01-01 00:00:00', 'ends_at' => null, 'reference' => $untrusted
            ]
        ]);
        $block->method('getRenewalPriceEstimate')->willReturn(null);

        $escaper = new Escaper();
        $inline = $this->createStub(InlineInterface::class);
        $inline->method('isAllowed')->willReturn(false);
        (new \ReflectionProperty($escaper, 'translateInline'))->setValue($escaper, $inline);
        (new \ReflectionProperty($escaper, 'escaper'))->setValue($escaper, new ZendEscaper());
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/adminhtml/templates/workbench.phtml';
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
