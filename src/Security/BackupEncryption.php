<?php

declare(strict_types=1);

namespace Dgtlss\Capsule\Security;

use InvalidArgumentException;

final class BackupEncryption
{
    public const CAPSULE = 'capsule';
    public const ZIP = 'zip';

    /** Preserve the original format choice for password-only installations. */
    public static function driver(bool $streaming = false): string
    {
        $driver = config('capsule.security.encryption_driver');
        if ($driver === null) {
            return $streaming || config('capsule.security.encryption_key') !== null ? self::CAPSULE : self::ZIP;
        }
        if (!in_array($driver, [self::CAPSULE, self::ZIP], true)) {
            throw new InvalidArgumentException('Choose capsule or zip as the encryption driver.');
        }
        if ($streaming && $driver === self::ZIP) {
            throw new InvalidArgumentException('ZIP encryption requires local staging. Remove --no-local or select --encryption=capsule.');
        }

        return $driver;
    }

    public static function password(): ?string
    {
        $password = config('capsule.security.backup_password') ?? env('CAPSULE_BACKUP_PASSWORD');
        if ($password !== null && !is_string($password)) {
            throw new InvalidArgumentException('CAPSULE_BACKUP_PASSWORD must be a string.');
        }
        return $password;
    }

    /** Keep the complete printable secret as v1 Argon2id input, including its prefix. */
    public static function key(): ?string
    {
        $key = config('capsule.security.encryption_key');
        if ($key === null) {
            return null;
        }
        if (!is_string($key) || strlen($key) !== 51 || !str_starts_with($key, 'base64:')
            || ($bytes = base64_decode(substr($key, 7), true)) === false
            || strlen($bytes) !== 32 || 'base64:' . base64_encode($bytes) !== $key) {
            throw new InvalidArgumentException('CAPSULE_ENCRYPTION_KEY must be a base64: encoded 32-byte key from capsule:key:generate.');
        }

        return $key;
    }

    public static function secret(string $driver): string
    {
        if ($driver === self::CAPSULE) {
            $secret = self::key() ?? self::password();
            EncryptedArchive::validatePassword($secret);
            return $secret;
        }

        if ($driver !== self::ZIP) {
            throw new InvalidArgumentException('Unsupported encryption driver.');
        }
        $password = self::password();
        if ($password === null || $password === '') {
            throw new InvalidArgumentException('ZIP encryption requires a non-empty password in CAPSULE_BACKUP_PASSWORD.');
        }
        if (str_contains($password, "\0")) {
            throw new InvalidArgumentException('Backup encryption passwords cannot contain NUL bytes.');
        }

        return $password;
    }
}
