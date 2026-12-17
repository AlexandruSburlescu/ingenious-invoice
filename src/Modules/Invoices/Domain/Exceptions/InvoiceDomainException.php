<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use DomainException;

/**
 * Base type for every rule violation raised by the Invoices domain,
 * so callers can catch "the domain said no" in one place.
 */
abstract class InvoiceDomainException extends DomainException {}
