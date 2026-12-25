<?php

namespace App\Services\Auth;

use RuntimeException;

/** Google or Apple could not be reached, so the token could not be checked. */
class SocialKeysUnavailable extends RuntimeException
{
}
