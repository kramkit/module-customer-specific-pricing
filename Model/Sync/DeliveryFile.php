<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Sync;

use Magento\Framework\Exception\LocalizedException;

class DeliveryFile
{
    private const LIMIT = 2097152;

    public function read(string $path): array
    {
        if ($path === '' || str_contains($path, "\0") || preg_match('/\A[a-zA-Z][a-zA-Z0-9+.-]*:/', $path)
            || !stream_is_local($path) || !is_file($path) || !is_readable($path)
        ) {
            throw new LocalizedException(__('Choose a readable local JSON Lines file.'));
        }
        $content = @file_get_contents($path, false, null, 0, self::LIMIT + 1);
        if ($content === false || $content === '' || strlen($content) > self::LIMIT) {
            throw new LocalizedException(__('Choose a nonempty delivery of up to 2 MiB.'));
        }
        $lines = explode("\n", str_ends_with($content, "\n") ? substr($content, 0, -1) : $content, 1001);
        if (count($lines) > 1000) {
            throw new LocalizedException(__('Split the delivery into files of up to 1000 events.'));
        }
        $events = [];
        foreach ($lines as $i => $line) {
            try {
                $event = json_decode($line, true, 4, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException) {
                $event = null;
            }
            if (!is_array($event) || array_is_list($event)) {
                throw new LocalizedException(__('Line %1 must contain one JSON object.', $i + 1));
            }
            $events[] = $event;
        }
        return $events;
    }
}
