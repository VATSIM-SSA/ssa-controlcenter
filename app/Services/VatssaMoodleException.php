<?php

namespace App\Services;

use RuntimeException;

/**
 * VATSSA: any failure talking to Moodle. Callers record it and retry later.
 */
class VatssaMoodleException extends RuntimeException {}
