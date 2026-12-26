<?php
declare(strict_types=1);

namespace KramKit\CustomerSpecificPricing\Model\Import;

/** A diagnostic that is safe to print without CSV values or internal details. */
class ImportException extends \RuntimeException
{
}
