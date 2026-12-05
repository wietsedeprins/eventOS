<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Exceptions;

use RuntimeException;

final class InvalidWebhookSignature extends RuntimeException {}
