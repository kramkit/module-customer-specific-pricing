<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Controller\Adminhtml\Pricelist;

use KramKit\CustomerSpecificPricing\Model\PriceList\Manager;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

abstract class PostAction extends Action implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        protected readonly Manager $manager,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed(Index::ADMIN_RESOURCE) && parent::_isAllowed();
    }

    public function execute(): ResultInterface
    {
        $redirect = $this->resultRedirectFactory->create();
        $request = $this->getRequest();
        $formKey = $request->getPostValue('form_key');
        if (!$request->isPost() || !is_string($formKey) || $formKey !== $request->getParam('form_key')
            || !$this->_formKeyValidator->validate($request)
        ) {
            $this->messageManager->addErrorMessage(__('Invalid form key. Refresh the page and try again.'));
            return $redirect->setPath('*/*/index');
        }

        $actorId = (int) ($this->_auth->getUser()?->getId() ?? 0);
        if ($actorId <= 0) {
            $this->messageManager->addErrorMessage(__('Sign in to the Admin again before changing a price list.'));
            return $redirect->setPath('*/*/index');
        }

        try {
            return $redirect->setPath('*/*/index', ['list_id' => $this->save($actorId)]);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
            return $this->validationFailure($redirect);
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            $this->messageManager->addErrorMessage(__('Check price list history before trying the operation again.'));
            return $redirect->setPath('*/*/index', $this->getReturnParams());
        }
    }

    abstract protected function save(int $actorId): int;

    protected function validationFailure(Redirect $redirect): ResultInterface
    {
        return $redirect->setPath('*/*/index', $this->getReturnParams());
    }

    protected function getReturnParams(): array
    {
        return [];
    }

    protected function getField(string $name): string
    {
        $value = $this->getRequest()->getPostValue($name, '');
        if (!is_string($value)) {
            throw new LocalizedException(__('The price list form contains an invalid value.'));
        }
        return $value;
    }

    protected function getId(string $name, int $minimum = 1): int
    {
        $id = filter_var($this->getField($name), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum, 'max_range' => 4294967295]
        ]);
        if ($id === false) {
            throw new LocalizedException(__('The price list form contains an invalid ID.'));
        }
        return $id;
    }
}
