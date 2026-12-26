<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\QuickOrder;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;

class Submission
{
    private const MAX_VISIBLE_ROWS = 20;

    public function __construct(private readonly FormKey $formKey)
    {
    }

    public function hasValidFormKey(Http $request): bool
    {
        $key = $request->getPostValue('form_key');
        return is_string($key) && $key !== '' && hash_equals($this->formKey->getFormKey(), $key);
    }

    public function sheet(Http $request): string
    {
        $sheet = $request->getPostValue('sheet');
        $rows = $request->getPostValue('rows');
        $upload = $request->getFiles('upload');
        if (is_array($upload) && ($upload['error'] ?? null) === UPLOAD_ERR_NO_FILE
            && ($upload['name'] ?? '') === '' && ($upload['tmp_name'] ?? '') === '' && ($upload['size'] ?? 0) === 0
        ) {
            $upload = null;
        }

        $hasSheet = $sheet !== null && $sheet !== '';
        if (($sheet !== null && !is_string($sheet)) || $request->getPostValue('upload') !== null
            || (int)$hasSheet + (int)($rows !== null) + (int)($upload !== null) !== 1
        ) {
            throw new LocalizedException(__('Choose one source for your quick order.'));
        }

        if ($hasSheet) {
            return $sheet;
        }
        return $upload !== null ? $this->readUpload($upload) : $this->encodeRows($rows);
    }

    public function token(Http $request): ?string
    {
        $token = $request->getPostValue('token');
        return is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token) === 1 ? $token : null;
    }

    private function readUpload(mixed $file): string
    {
        $error = is_array($file) ? ($file['error'] ?? null) : null;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new LocalizedException(__('The file exceeds the server upload limit. Choose a smaller file.'));
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new LocalizedException(__('The file upload failed. Select a CSV or TSV file and try again.'));
        }

        $name = $file['name'] ?? null;
        if (!is_string($name) || preg_match('/\.(?:csv|tsv)\z/i', $name) !== 1) {
            throw new LocalizedException(__('Choose a file with a .csv or .tsv extension.'));
        }
        $path = $file['tmp_name'] ?? null;
        if (!is_string($path) || str_contains($path, "\0") || !is_uploaded_file($path)) {
            throw new LocalizedException(__('The uploaded file could not be verified. Select the file and try again.'));
        }

        $sheet = @file_get_contents($path, false, null, 0, Sheet::MAX_BYTES + 1);
        if ($sheet === false || $sheet === '') {
            throw new LocalizedException(__('Upload a nonempty CSV or TSV file.'));
        }
        if (strlen($sheet) > Sheet::MAX_BYTES) {
            throw new LocalizedException(__('The file exceeds the 32 KiB quick order limit.'));
        }
        return $sheet;
    }

    private function encodeRows(mixed $rows): string
    {
        if (!is_array($rows) || !array_is_list($rows) || $rows === [] || count($rows) > self::MAX_VISIBLE_ROWS) {
            throw new LocalizedException(__('Submit no more than 20 product rows at a time.'));
        }

        $lines = [];
        $bytes = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || array_diff_key($row, ['sku' => true, 'qty' => true, 'parent_sku' => true])) {
                throw new LocalizedException(__('One or more quick order rows are invalid.'));
            }
            $sku = $row['sku'] ?? null;
            $quantity = $row['qty'] ?? null;
            $parentSku = array_key_exists('parent_sku', $row) ? $row['parent_sku'] : '';
            if (!is_string($sku) || $sku === '' || !is_string($quantity) || !is_string($parentSku)
                || strlen($sku) + strlen($quantity) + strlen($parentSku) > Sheet::MAX_BYTES
                || preg_match('/\p{Cc}/u', $sku) !== 0 || preg_match('/\p{Cc}/u', $quantity) !== 0
                || preg_match('/\p{Cc}/u', $parentSku) !== 0
            ) {
                throw new LocalizedException(__('One or more quick order rows are invalid.'));
            }
            if ($quantity === '') {
                continue;
            }
            // Require a number even for a product whose exact SKU is "sku".
            if (!Sheet::validQuantity($quantity)) {
                throw new LocalizedException(__('Enter a positive quantity with up to four decimal places.'));
            }
            $bytes += strlen($sku) + strlen($quantity) + strlen($parentSku);
            if ($bytes > Sheet::MAX_BYTES) {
                throw new LocalizedException(__('The product rows exceed the 32 KiB quick order limit.'));
            }
            $lines[] = ['sku' => $sku, 'qty' => $quantity, 'parent_sku' => $parentSku];
        }
        if ($lines === []) {
            throw new LocalizedException(__('Enter a quantity for at least one product.'));
        }
        $sheet = Sheet::render($lines);
        if (strlen($sheet) > Sheet::MAX_BYTES) {
            throw new LocalizedException(__('The product rows exceed the 32 KiB quick order limit.'));
        }
        return $sheet;
    }
}
