# Wasabi Object Storage

Capsule uses [Laravel's S3 filesystem](https://laravel.com/docs/12.x/filesystem#amazon-s3-compatible-filesystems) for Wasabi. You can use Wasabi as the primary destination or keep a replica there while continuing to use another disk.

## Configure the disk

Install the S3 adapter in your Laravel application.

```bash
composer require league/flysystem-aws-s3-v3 "^3.0"
```

Create a private bucket and a dedicated Wasabi access key. Restrict access to the backup bucket and prefix. Allow listing the prefix, uploading objects and reading them back. Capsule downloads each upload to check its size and SHA-256, so write-only credentials will fail verification. Cleanup and temporary chunk removal also need delete access. Check multipart upload permissions for large archives. See [Wasabi's bucket access policies](https://docs.wasabi.com/docs/how-do-i-restrict-bucket-access-with-resource-based-policies).

Add this entry inside the `disks` array in `config/filesystems.php`. Path-style requests follow [Wasabi's PHP SDK examples](https://docs.wasabi.com/docs/how-do-i-use-aws-sdk-for-php-with-wasabi).

```php
'wasabi' => [
    'driver' => 's3',
    'key' => env('WASABI_ACCESS_KEY_ID'),
    'secret' => env('WASABI_SECRET_ACCESS_KEY'),
    'region' => env('WASABI_DEFAULT_REGION'),
    'bucket' => env('WASABI_BUCKET'),
    'endpoint' => env('WASABI_ENDPOINT'),
    'use_path_style_endpoint' => true,
    'throw' => true,
],
```

The following example uses **London**. Match the region and HTTPS endpoint to your bucket using [Wasabi's regional service URLs](https://docs.wasabi.com/docs/service-urls-for-wasabis-storage-regions). Keep the bucket name and backup path out of the endpoint. Supply real credentials through your deployment's secret configuration and keep the backup password separately for recovery.

```dotenv
WASABI_ACCESS_KEY_ID=<wasabi-access-key-id>
WASABI_SECRET_ACCESS_KEY=<wasabi-secret-access-key>
WASABI_DEFAULT_REGION=eu-west-1
WASABI_ENDPOINT=https://s3.eu-west-1.wasabisys.com
WASABI_BUCKET=example-private-backups

CAPSULE_DEFAULT_DISK=wasabi
CAPSULE_BACKUP_PATH=production/backups
CAPSULE_ENCRYPT_BACKUPS=true
CAPSULE_BACKUP_PASSWORD=<generated-high-entropy-password>
```

If you cache Laravel configuration, rebuild the cache after updating these settings. Keep the secret configuration and cached files outside the backup sources.

## Back up and verify

Start with a staged backup if you have enough local space. Capsule uploads the completed archive and verifies the stored bytes. Use the backup ID reported by the first command in place of `42`.

```bash
php artisan capsule:backup --encrypt
php artisan capsule:verify --id=42
php artisan capsule:restore 42 --files-only --target=/private/restore-drill --dry-run
```

For a recovery drill, rerun the last command without `--dry-run` on an isolated host and check the restored files. Test database recovery separately against a disposable database. See the [restore guide](../README.md#restore).

For subsequent file backups, `php artisan capsule:backup --incremental --encrypt` uploads changes against a compatible full backup. Keep the original full archive available for the life of its incrementals. A bucket lifecycle rule that removes the base first can make retained incrementals unusable.

### Use Wasabi as a replica

To keep another disk as primary, set `CAPSULE_DEFAULT_DISK` to that disk's name and include Wasabi once in `config/capsule.php`.

```php
'default_disk' => env('CAPSULE_DEFAULT_DISK', 'local'),
'additional_disks' => ['wasabi'],
```

For seven days on S3 and 30 days on Wasabi, set `retention.disk_days` to `['s3' => 7, 'wasabi' => 30]`. When the primary copy expires, Capsule updates the catalog to use the remaining copy. See [retention per disk](../README.md#retention-per-disk) for the daily backup example and count protections.

Capsule writes the same object path to both disks and verifies each copy. A failed replica fails the backup. Catalog-based verification and restore use the recorded primary disk. To recover a full backup from Wasabi without the primary or catalog, supply its exact object path.

```bash
php artisan capsule:restore --disk=wasabi --path=production/backups/backup_example.zip \
    --files-only --target=/private/restore-drill --dry-run
```

For an incremental replica whose primary is unavailable, download the matching original full backup and pass its local path with `--base-archive`. The incremental's embedded base reference still names its original disk.

### Streaming and storage charges

With Wasabi as primary, `php artisan capsule:backup --no-local --encrypt` writes encrypted temporary chunks to Wasabi, reads them during assembly and deletes them after successful publication. The final `.capsule.enc` file requires [Capsule and the original secret for recovery](../README.md#decrypt--disaster-recovery). Streaming cannot be combined with `--incremental`.

Wasabi's [minimum storage duration](https://docs.wasabi.com/v1/docs/how-does-wasabis-minimum-storage-duration-policy-work) can apply to deleted objects. Standard pay-as-you-go accounts typically have a [90-day minimum](https://docs.wasabi.com/docs/if-i-delete-a-file-within-90-days-after-storing-it-how-is-that-handled-from-a-billing-and-file-recovery-perspective). Check your plan before using short retention periods or streaming temporary chunks. Locally staged backups avoid those temporary object charges. If the bucket uses versioning, [older versions and delete markers](https://docs.wasabi.com/docs/how-do-i-delete-old-object-versions) may remain after cleanup.

## Integration tests

Run these from the Capsule repository. The tests use Laravel, Flysystem and the AWS SDK to upload encrypted backups, verify downloaded checksums, restore files, resolve an incremental base, detect a changed object and recover a replica without the primary disk.

### Local S3 emulator

The CI job uses an isolated [Moto](https://docs.getmoto.org/en/latest/docs/server_mode.html) server bound to a random loopback port with dummy credentials. The runner creates an in-memory bucket and stops the server on exit. Python is only needed for the emulator. The ordinary `composer test` suite and Capsule itself do not use it.

```bash
composer install
venv=$(mktemp -d)
python3 -m venv "$venv"
"$venv/bin/python" -m pip install 'moto[server]==5.2.7'
"$venv/bin/python" tests/Integration/run-wasabi.py
```

This tests S3-compatible behavior. Only a live run can check your Wasabi endpoint, permissions and bucket policies.

### Live Wasabi test

**This test creates, replaces and deletes real objects and can incur charges.** Use an existing, disposable, private test bucket with versioning and Object Lock disabled. Set the following dedicated test variables in your shell or secret manager. The suite builds the HTTPS endpoint from the specified Wasabi region and requires test credentials separate from the application settings.

| Variable | Value |
| --- | --- |
| `CAPSULE_WASABI_TEST_REGION` | Bucket region, for example `eu-west-1` |
| `CAPSULE_WASABI_TEST_BUCKET` | Dedicated test bucket name |
| `CAPSULE_WASABI_TEST_ACCESS_KEY_ID` | Test access key ID |
| `CAPSULE_WASABI_TEST_SECRET_ACCESS_KEY` | Test secret access key |

Enable live access for this command only. Running this PHPUnit file directly without a mode skips the tests.

```bash
CAPSULE_WASABI_TEST_MODE=live php vendor/bin/phpunit tests/Integration/WasabiStorageTest.php
```

Each test uses a random prefix under `capsule-integration/` and disables automatic backup retention. Teardown deletes only objects in that test's prefix and checks that it is empty. After an interrupted run, inspect the test bucket for leftover objects. The tests never create or delete live buckets.
