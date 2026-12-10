<?php

namespace App\Support;

use RuntimeException;

/**
 * Thrown inside the submission transaction when a second active application
 * for the same manager and tournament is detected, so it is rolled back.
 */
class DuplicateApplication extends RuntimeException
{
}
