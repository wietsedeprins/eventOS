<?php

declare(strict_types=1);

namespace EventOS\Modules\Ledger;

use InvalidArgumentException;

final class UnbalancedEntry extends InvalidArgumentException {}
