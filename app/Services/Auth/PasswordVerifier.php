<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class PasswordVerifier
{
    private const LEGACY_PREFIX = '$legacy$';

    public function verify(
        User $user,
        string $password,
    ): bool {
        $hash = $user->getAuthPassword();

        if ($this->isLegacy($hash)) {
            return $this->verifyLegacy(
                $password,
                $hash,
            );
        }

        return Hash::check(
            $password,
            $hash,
        );
    }

    public function rehashIfNeeded(
        User $user,
        string $password,
    ): void {
        $hash = $user->getAuthPassword();

        if (
            ! $this->isLegacy($hash)
            && ! Hash::needsRehash($hash)
        ) {
            return;
        }

        /*
         * User::password has the "hashed" cast,
         * so assigning plaintext here produces
         * a new Argon2id hash.
         */
        $user->password = $password;

        $user->save();
    }

    private function isLegacy(
        string $hash,
    ): bool {
        return str_starts_with(
            $hash,
            self::LEGACY_PREFIX,
        );
    }

    private function verifyLegacy(
        string $password,
        string $storedHash,
    ): bool {
        $pepper = config(
            'legacy.ucms_pepper',
        );

        if (
            ! is_string($pepper)
            || $pepper === ''
        ) {
            throw new RuntimeException(
                'UCMS_PEPPER is not configured.',
            );
        }

        $expectedHash = substr(
            $storedHash,
            strlen(self::LEGACY_PREFIX),
        );

        $actualHash = md5(
            $pepper
            .md5($password)
            .md5($pepper)
            .$pepper,
        );

        return hash_equals(
            strtolower($expectedHash),
            strtolower($actualHash),
        );
    }
}
