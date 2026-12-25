<?php

namespace App\Services\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

/** Checks that an ID token was really issued by Google or Apple for this app. */
class SocialTokenVerifier
{
    /**
     * @return array{subject: string, email: ?string, name: ?string}
     *
     * @throws UnexpectedValueException when the token cannot be trusted
     */
    public function verify(string $provider, string $token, ?string $nonce = null): array
    {
        $settings = config("services.social.$provider");
        // An unreadable token makes the library throw several kinds of exception.
        try {
            $claims = JWT::decode($token, $this->keys($provider, $settings['keys'], $token));
        } catch (SocialKeysUnavailable $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new UnexpectedValueException('Invalid token: ' . $e->getMessage(), 0, $e);
        }

        if (! in_array($claims->iss ?? null, $settings['issuers'], true)) {
            throw new UnexpectedValueException('Unknown issuer');
        }
        if (! is_string($claims->aud ?? null) || ! in_array($claims->aud, $settings['client_ids'], true)) {
            throw new UnexpectedValueException('Token was issued for another app');
        }
        if (! isset($claims->exp) || ! is_string($claims->sub ?? null) || $claims->sub === '') {
            throw new UnexpectedValueException('Token is incomplete');
        }
        if ($settings['nonce'] && ($nonce === null || ! hash_equals(hash('sha256', $nonce), (string) ($claims->nonce ?? '')))) {
            throw new UnexpectedValueException('Token was requested by another device');
        }

        return [
            'subject' => $claims->sub,
            'email' => $claims->email ?? null,
            'name' => $claims->name ?? null,
        ];
    }

    private function keys(string $provider, string $url, string $token): array
    {
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token)[0]));
        $cacheKey = "social-keys-$provider";
        $keys = Cache::get($cacheKey);

        // Providers replace their keys from time to time; an unknown one is
        // looked up again, at most once a minute.
        $known = $keys && in_array($header->kid ?? null, array_column($keys['keys'], 'kid'), true);
        if (! $known && (! $keys || Cache::add("$cacheKey-refreshed", true, 60))) {
            try {
                $keys = Http::timeout(8)->get($url)->throw()->json();
            } catch (\Throwable $e) {
                throw new SocialKeysUnavailable($e->getMessage(), 0, $e);
            }
            Cache::put($cacheKey, $keys, now()->addHours(6));
        }

        return JWK::parseKeySet($keys, 'RS256');
    }
}
