<?php

namespace App\Billing;

use RuntimeException;

/** The payment provider didn't answer, so what happened to the request isn't known. Returned as 503. */
class ProviderUnavailable extends RuntimeException {}
