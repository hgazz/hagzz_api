<?php

namespace App\Services;

use Tymon\JWTAuth\Blacklist;
use Tymon\JWTAuth\Payload;

/**
 * Also refuses the tokens listed in config/jwt.php. Those stay refused when the
 * cache is cleared or the server is rebuilt, unlike the ones ended by a logout.
 */
class TokenBlacklist extends Blacklist
{
    public function has(Payload $payload)
    {
        return in_array(hash('sha256', (string) $this->getKey($payload)), config('jwt.revoked', []), true)
            || parent::has($payload);
    }
}
