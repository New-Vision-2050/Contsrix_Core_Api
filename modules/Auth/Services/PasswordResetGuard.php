<?php

declare(strict_types=1);

namespace Modules\Auth\Services;

use Carbon\Carbon;
use Modules\Auth\Enums\TokenAbility;
use Modules\Auth\Repositories\VerficationDataRepository;
use Modules\User\Models\User;
use Throwable;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\Token;

/**
 * Decides if a token proves that its holder may set a new password for this user.
 *
 * Three flows end in POST /auths/reset-password:
 *  1. Forgot password: the token from validate-reset-password-otp (can_reset_password).
 *  2. Change password while signed in, one-step login: the client signs in again with the current
 *     password and sends the access token it just got.
 *  3. Change password while signed in, login with more steps: the same, but the first step returns
 *     the token of the second step.
 */
class PasswordResetGuard
{
    private const FRESH_LOGIN_SECONDS = 300;

    public function __construct(private VerficationDataRepository $verficationDataRepository) {}

    public function allows(?string $token, User $user): bool
    {
        if (blank($token)) {
            return false;
        }

        return $this->allowsVerificationToken($token, $user) || $this->allowsFreshLogin($token, $user);
    }

    private function allowsVerificationToken(string $token, User $user): bool
    {
        $verification = $this->verficationDataRepository->findOneBy(['token' => $token]);

        if (! $verification
            || (string) $verification->user_id !== (string) $user->id
            || Carbon::parse($verification->expires_at)->isPast()) {
            return false;
        }

        $data = $verification->data ?? [];
        $otpConfirmed = (int) ($data['can_reset_password'] ?? 0) === 1;

        // Order 1 is handed out by get-login-ways to anyone; order 2 and up means a step was passed.
        $loginStepPassed = (int) ($data['order'] ?? 0) >= 2
            && (string) auth('api')->id() === (string) $user->id;

        if (! $otpConfirmed && ! $loginStepPassed) {
            return false;
        }

        $verification->delete();

        return true;
    }

    private function allowsFreshLogin(string $token, User $user): bool
    {
        if (substr_count($token, '.') !== 2) {
            return false;
        }

        try {
            // The manager checks the signature, the expiry and the blacklist. The claims are read from
            // the token itself: the payload factory keeps claims of earlier tokens of the same worker.
            JWTAuth::manager()->decode(new Token($token));
            $claims = JWTAuth::manager()->getJWTProvider()->decode($token);
        } catch (Throwable) {
            return false;
        }

        return ($claims['token_ability'] ?? null) === TokenAbility::ACCESS_API->value
            && (string) ($claims['sub'] ?? '') === (string) $user->id
            && (int) ($claims['auth_time'] ?? 0) >= time() - self::FRESH_LOGIN_SECONDS;
    }
}
