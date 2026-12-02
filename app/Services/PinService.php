<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * One-time PINs for registration, password reset and balance checks.
 *
 * The plain PIN is never stored. Only a hash is kept, in the cache, with an
 * expiry and a failed-attempt counter. Callers receive the plain PIN once,
 * from issue(), solely so it can be emailed to the user. It must never be
 * returned in an API response.
 */
class PinService
{
    public const PURPOSE_REGISTRATION = 'registration';
    public const PURPOSE_PASSWORD_RESET = 'password_reset';
    public const PURPOSE_BALANCE = 'balance';
    // Staff/contractor email code for viewing pending account uploads (NewAccountUpload)
    public const PURPOSE_STAFF_UPLOAD = 'staff_upload';

    /**
     * Stored in users.pin while an account awaits PIN activation. LoginController
     * treats a non-empty pin on an inactive user as "pending activation".
     */
    public const PENDING_MARKER = 'pending';

    private const TTL_MINUTES = 15;
    private const MAX_ATTEMPTS = 5;
    private const MAX_ISSUES_PER_HOUR = 5;

    /**
     * Generate a new PIN for the user, replacing any previous one for the same purpose.
     *
     * Returns the plain PIN for delivery by email, or null when the user has
     * requested too many PINs in the last hour.
     */
    public function issue(Model $user, string $purpose): ?string
    {
        $limiterKey = 'pin-issue:' . $this->subject($user, $purpose);

        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_ISSUES_PER_HOUR)) {
            return null;
        }
        RateLimiter::hit($limiterKey, 3600);

        $pin = (string) random_int(100000, 999999);

        $this->withLock($user, $purpose, function () use ($user, $purpose, $pin) {
            Cache::put($this->key($user, $purpose), [
                'hash' => Hash::make($pin),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::TTL_MINUTES)->getTimestamp(),
            ], now()->addMinutes(self::TTL_MINUTES));
        });

        return $pin;
    }

    /**
     * Check a PIN. A wrong PIN counts as a failed attempt; after MAX_ATTEMPTS
     * failures the PIN is destroyed and a new one must be requested.
     *
     * With $consume = true a correct PIN is destroyed, so it works only once.
     */
    public function verify(Model $user, string $purpose, $pin, bool $consume = true): bool
    {
        if (!is_scalar($pin) || (string) $pin === '') {
            return false;
        }

        return $this->withLock($user, $purpose, function () use ($user, $purpose, $pin, $consume) {
            $key = $this->key($user, $purpose);
            $entry = Cache::get($key);

            if (!is_array($entry) || $entry['expires_at'] <= now()->getTimestamp()) {
                Cache::forget($key);
                return false;
            }

            if (!Hash::check((string) $pin, $entry['hash'])) {
                $entry['attempts']++;

                if ($entry['attempts'] >= self::MAX_ATTEMPTS) {
                    Cache::forget($key);
                } else {
                    $remaining = max(1, $entry['expires_at'] - now()->getTimestamp());
                    Cache::put($key, $entry, $remaining);
                }

                return false;
            }

            if ($consume) {
                Cache::forget($key);
            }

            return true;
        });
    }

    /**
     * Invalidate any outstanding PIN for this user and purpose.
     */
    public function forget(Model $user, string $purpose): void
    {
        Cache::forget($this->key($user, $purpose));
    }

    private function key(Model $user, string $purpose): string
    {
        return 'pin:' . $this->subject($user, $purpose);
    }

    /**
     * Identifies whose PIN this is. Includes the model class because API
     * tokens can belong to a User or a CustomerAccount, whose ids overlap.
     */
    private function subject(Model $user, string $purpose): string
    {
        return $purpose . ':' . $user->getMorphClass() . ':' . $user->getKey();
    }

    /**
     * Serialise reads and writes for one user's PIN so that parallel guesses
     * cannot each see a stale attempt counter.
     */
    private function withLock(Model $user, string $purpose, callable $callback)
    {
        return Cache::lock('pin-lock:' . $this->subject($user, $purpose), 10)->block(5, $callback);
    }
}
