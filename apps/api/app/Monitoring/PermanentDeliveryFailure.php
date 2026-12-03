<?php

namespace App\Monitoring;

use RuntimeException;

/** A failure retrying cannot fix (e.g. the receiver rejected the request with 4xx). */
class PermanentDeliveryFailure extends RuntimeException {}
