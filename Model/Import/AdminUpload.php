<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Import;

use Magento\Framework\Exception\LocalizedException;

class AdminUpload
{
    /** Use PHP's request-scoped upload without moving it to Magento's filesystem. */
    public function getPath(mixed $file): string
    {
        $error = is_array($file) ? ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new LocalizedException(__('The file exceeds the server upload limit. Use a smaller CSV file.'));
        }
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new LocalizedException(__('Choose a CSV file to upload.'));
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new LocalizedException(__('The file upload failed. Select the CSV file and try again.'));
        }

        $path = $file['tmp_name'] ?? null;
        if (!is_string($path) || str_contains($path, "\0") || !is_uploaded_file($path)) {
            throw new LocalizedException(__('The CSV file could not be verified as an upload.'));
        }
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            throw new LocalizedException(__('Upload a nonempty CSV file.'));
        }
        if ($size > CsvReader::MAX_BYTES) {
            throw new LocalizedException(__('The CSV file exceeds the 5 MiB limit.'));
        }
        return $path;
    }
}
