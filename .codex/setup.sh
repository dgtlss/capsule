#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

# Codex cloud uses a Debian/Ubuntu-based Linux environment.
if [[ "$(id -u)" == 0 ]]; then
    elevate=()
else
    elevate=(sudo)
fi

"${elevate[@]}" apt-get update
if ! command -v php >/dev/null 2>&1; then
    "${elevate[@]}" env DEBIAN_FRONTEND=noninteractive apt-get install -y php-cli
fi

php_version="$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')"
"${elevate[@]}" env DEBIAN_FRONTEND=noninteractive apt-get install -y \
    ca-certificates git unzip composer sqlite3 default-mysql-client postgresql-client \
    "php${php_version}-common" \
    "php${php_version}-curl" "php${php_version}-mbstring" "php${php_version}-xml" \
    "php${php_version}-sqlite3" "php${php_version}-zip" \
    "php${php_version}-mysql" "php${php_version}-pgsql"

php -r '
    if (PHP_VERSION_ID < 80200) {
        fwrite(STDERR, "Capsule requires PHP 8.2 or newer (8.3 for Laravel 13).\n");
        exit(1);
    }
    foreach (["curl", "dom", "mbstring", "pdo_sqlite", "sqlite3", "sodium", "zlib", "zip"] as $extension) {
        if (!extension_loaded($extension)) {
            fwrite(STDERR, "Missing PHP extension: {$extension}\n");
            exit(1);
        }
    }
    if (!defined("SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13") ||
        !function_exists("sodium_crypto_pwhash") ||
        !function_exists("sodium_crypto_secretstream_xchacha20poly1305_init_push")) {
        fwrite(STDERR, "Capsule requires sodium Argon2id13 and secretstream support.\n");
        exit(1);
    }
    if (!ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true) ||
        !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, false)) {
        fwrite(STDERR, "Capsule requires AES-256 encryption and decryption support in libzip.\n");
        exit(1);
    }
'

bash .codex/maintenance.sh
printf 'Capsule dependencies are ready. Run composer test to test.\n'
