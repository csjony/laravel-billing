<?php

namespace App\Billing;

use RuntimeException;

/** A business rule was broken. The message is safe to show to API clients. */
class BillingException extends RuntimeException {}
