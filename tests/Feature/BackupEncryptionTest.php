<?php

namespace Dgtlss\Capsule\Tests\Feature;

use Dgtlss\Capsule\CapsuleServiceProvider;
use Dgtlss\Capsule\Events\BackupStarting;
use Dgtlss\Capsule\Facades\Capsule;
use Dgtlss\Capsule\Models\BackupLog;
use Dgtlss\Capsule\Security\EncryptedArchive;
use Dgtlss\Capsule\Services\BackupService;
use Dgtlss\Capsule\Services\ChunkedBackupService;
use Dgtlss\Capsule\Storage\StorageManager;
use Dgtlss\Capsule\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use ZipArchive;

class BackupEncryptionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->testPath('source'), 0700);
        file_put_contents($this->testPath('source/private.txt'), 'confidential content');
        config([
            'capsule.files.enabled' => true,
            'capsule.files.paths' => [$this->testPath('source')],
            'capsule.retention.cleanup_enabled' => false,
            'capsule.audit.enabled' => false,
            'capsule.security.encrypt_backups' => false,
            'capsule.security.encryption_driver' => null,
            'capsule.security.encryption_key' => null,
            'capsule.security.backup_password' => null,
        ]);
    }

    public function test_old_published_security_config_inherits_missing_driver_and_key_only(): void
    {
        $original = $_ENV;
        try {
            $_ENV['CAPSULE_ENCRYPTION_KEY'] = 'base64:' . base64_encode(random_bytes(32));
            $_ENV['CAPSULE_ENCRYPTION_DRIVER'] = 'capsule';
            config(['capsule.security' => ['encrypt_backups' => true, 'backup_password' => 'old']]);
            (new CapsuleServiceProvider($this->app))->register();
            $this->assertSame('old', config('capsule.security.backup_password'));
            $this->assertSame($_ENV['CAPSULE_ENCRYPTION_KEY'], config('capsule.security.encryption_key'));
            $this->assertSame('capsule', config('capsule.security.encryption_driver'));
            $this->assertStringEndsWith('.capsule.enc', $this->backup([])->file_path);
        } finally {
            $_ENV = $original;
        }
    }

    public function test_generated_key_file_is_private_and_never_overwritten(): void
    {
        $path = $this->testPath('secret');
        $this->assertSame(0, Artisan::call('capsule:key:generate', ['--output' => $path]));
        $key = trim(file_get_contents($path));
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertStringStartsWith('base64:', $key);
        $this->assertSame(32, strlen(base64_decode(substr($key, 7), true)));
        $this->assertStringNotContainsString($key, Artisan::output());
        $this->assertSame(1, Artisan::call('capsule:key:generate', ['--output' => $path]));
        $this->assertSame($key . "\n", file_get_contents($path));
        $this->assertSame(0, Artisan::call('capsule:key:generate', ['--show' => true]));
        $this->assertMatchesRegularExpression('/^base64:[A-Za-z0-9+\/]{43}=$/', trim(Artisan::output()));
        $this->assertNotSame($key, trim(Artisan::output()));
        $this->assertNull(config('capsule.security.encryption_key'));
    }

    public static function modes(): array
    {
        return ['local' => [false], 'streamed' => [true]];
    }

    #[DataProvider('modes')]
    public function test_generated_key_works_with_catalog_commands_and_standalone_recovery(bool $stream): void
    {
        $this->assertSame(0, Artisan::call('capsule:key:generate', ['--show' => true]));
        $key = trim(Artisan::output());
        config(['capsule.security.encryption_key' => $key, 'capsule.security.backup_password' => 'old password']);
        $backup = $this->backup(['--encryption' => 'capsule', '--no-local' => $stream], $json);
        $result = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(EncryptedArchive::FORMAT, $result['archive_format']);
        $this->assertTrue($result['requires_capsule']);
        $this->assertNull(config('capsule.security.encryption_driver'));
        $this->assertSame(EncryptedArchive::FORMAT, $backup->metadata['archive_format']);
        $this->assertTrue($backup->metadata['requires_capsule']);
        $this->assertStringEndsWith('.capsule.enc', $backup->file_path);
        $path = Storage::disk('capsule-test')->path($backup->file_path);
        $this->assertSame(hash_file('sha256', $path), $backup->metadata['archive_sha256']);
        $this->assertSame(filesize($path), $backup->file_size);
        $this->assertSame([$backup->file_path], Storage::disk('capsule-test')->allFiles());
        $this->assertStringNotContainsString($key, $json . $backup->toJson());
        foreach (['private.txt', 'manifest.json', 'confidential content', $key] as $private) {
            $this->assertStringNotContainsString($private, file_get_contents($path));
        }
        $this->checkCatalog($backup);
        $output = $this->testPath('standalone.zip');
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/capsule-decrypt', $path,
            '--password-stdin', '--output=' . $output], $this->testDirectory);
        $process->setInput($key . "\n");
        $this->assertSame(0, $process->run(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringNotContainsString($key, $process->getOutput() . $process->getErrorOutput());
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($output));
        $this->assertSame('confidential content', $zip->getFromName('files/root-0/private.txt'));
        $zip->close();

        config(['capsule.security.encryption_key' => 'base64:' . base64_encode(random_bytes(32))]);
        $target = $this->testPath('wrong-key');
        $this->assertSame(1, Artisan::call('capsule:restore', [
            '--archive' => $path, '--force' => true, '--target' => $target, '--format' => 'json',
        ]));
        $this->assertFileDoesNotExist($target . '/root-0/private.txt');
        $this->assertStringContainsString('authentication failed', Artisan::output());
    }

    #[DataProvider('modes')]
    public function test_nested_run_cannot_clear_the_active_backup_secret(bool $stream): void
    {
        $key = 'base64:' . base64_encode(random_bytes(32));
        config(['capsule.security.encryption_key' => $key]);
        $service = app($stream ? ChunkedBackupService::class : BackupService::class);
        $service->setEncryption(true);
        $nested = null;
        $debug = null;
        $this->app['events']->listen(BackupStarting::class, function () use ($service, &$nested, &$debug) {
            $debug = print_r($service, true);
            $nested = $service->run();
        });

        $this->assertTrue($service->run(), $service->getLastError() ?? '');
        $this->assertFalse($nested);
        $backup = BackupLog::successful()->sole();
        $this->assertStringEndsWith(EncryptedArchive::EXTENSION, $backup->file_path);
        $this->assertTrue(EncryptedArchive::isEncryptedFile(Storage::disk('capsule-test')->path($backup->file_path)));
        $this->assertFalse(str_contains($debug, $key), 'Debug output must omit backup secrets.');
        $this->checkCatalog($backup);
    }

    public function test_password_archives_remain_readable_after_enabling_key_encryption(): void
    {
        config(['capsule.security.backup_password' => 'old password']);
        $zip = $this->backup(['--encrypt' => true]);
        $legacy = $this->backup(['--encrypt' => true, '--no-local' => true]);
        $this->assertStringEndsWith('.zip', $zip->file_path);
        $this->assertStringEndsWith('.capsule.enc', $legacy->file_path);
        config([
            'capsule.security.encryption_driver' => 'capsule',
            'capsule.security.encryption_key' => 'base64:' . base64_encode(random_bytes(32)),
        ]);
        foreach ([$legacy, $zip, $this->backup(['--encryption' => 'zip'])] as $backup) {
            $this->checkCatalog($backup);
            $target = $this->testPath('restore-' . $backup->id);
            $this->assertSame(0, Artisan::call('capsule:restore', [
                'id' => $backup->id, '--force' => true, '--target' => $target, '--format' => 'json',
            ]), Artisan::output());
            $this->assertSame('confidential content', file_get_contents($target . '/root-0/private.txt'));
        }
    }

    public function test_incremental_base_requires_matching_format_and_secret(): void
    {
        config(['capsule.security.backup_password' => 'password']);
        $this->backup(['--encryption' => 'zip']);
        $options = ['--encryption' => 'capsule', '--incremental' => true];
        $first = $this->backup($options);
        $this->assertSame('full', $first->metadata['backup_type']);
        $this->checkCatalog($first);
        $this->assertSame($first->file_path, $this->backup($options)->metadata['base_archive']['path']);
        config(['capsule.security.encryption_key' => 'base64:' . base64_encode(random_bytes(32))]);
        $second = $this->backup($options);
        $this->assertSame('full', $second->metadata['backup_type']);
        $this->assertSame($second->file_path, $this->backup($options)->metadata['base_archive']['path']);
        config(['capsule.security.encryption_key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->assertSame('full', $this->backup($options)->metadata['backup_type']);
    }

    public function test_facade_choice_is_scoped_and_credentials_alone_do_not_enable_encryption(): void
    {
        config(['capsule.security.backup_password' => 'password']);
        $this->assertTrue(Capsule::backup(['encryption' => 'capsule']));
        $this->assertStringEndsWith('.capsule.enc', Capsule::latest()->file_path);
        $this->assertNull(config('capsule.security.encryption_driver'));
        $this->assertTrue(Capsule::backup());
        $this->assertNull(BackupLog::successful()->latest('id')->first()->metadata['encryption_password_hash']);
    }

    #[DataProvider('modes')]
    public function test_bad_keys_never_fall_back_to_password_or_plaintext(bool $stream): void
    {
        config(['capsule.security.backup_password' => 'valid password']);
        foreach (['', 'raw-secret', 'base64:' . base64_encode(random_bytes(31)), 'base64:' . str_repeat('A', 42) . 'B='] as $invalid) {
            config(['capsule.security.encryption_key' => $invalid]);
            $this->assertSame(1, Artisan::call('capsule:backup', [
                '--encrypt' => true, '--no-local' => $stream, '--format' => 'json',
            ]));
            $this->assertStringContainsString('CAPSULE_ENCRYPTION_KEY', Artisan::output());
            if ($invalid !== '') {
                $this->assertStringNotContainsString($invalid, Artisan::output());
            }
        }
        $this->assertSame([], Storage::disk('capsule-test')->allFiles());
    }

    public function test_invalid_or_missing_driver_cannot_silently_create_a_plaintext_backup(): void
    {
        $this->assertSame(1, Artisan::call('capsule:backup --encryption --format=json'));
        $this->assertStringContainsString('--encryption', Artisan::output());
        $this->assertSame([], Storage::disk('capsule-test')->allFiles());
    }

    public function test_unsupported_drivers_and_missing_zip_password_fail_closed(): void
    {
        config(['capsule.security.encryption_key' => 'base64:' . base64_encode(random_bytes(32))]);
        foreach ([['--encryption' => 'unknown'], ['--encryption' => 'zip'], ['--encryption' => 'zip', '--no-local' => true]] as $options) {
            $this->assertSame(1, Artisan::call('capsule:backup', $options + ['--format' => 'json']));
        }
        $this->assertSame([], Storage::disk('capsule-test')->allFiles());
    }

    public function test_failed_upload_removes_plaintext_and_ciphertext_staging(): void
    {
        config(['capsule.security.encrypt_backups' => true, 'capsule.security.encryption_driver' => 'capsule',
            'capsule.security.backup_password' => 'test']);
        $storage = new class extends StorageManager {
            public string $staging;
            public array $files;
            public function store(string $filePath): string
            {
                $this->staging = dirname($filePath);
                $this->files = glob($this->staging . '/*');
                throw new \RuntimeException('test upload failure');
            }
        };
        $service = new BackupService($this->app, $storage);
        $this->assertFalse($service->run());
        $this->assertSame('test upload failure', $service->getLastError());
        $this->assertCount(1, $storage->files);
        $this->assertStringEndsWith('.capsule.enc', $storage->files[0]);
        $this->assertDirectoryDoesNotExist($storage->staging);
    }

    private function backup(array $options, ?string &$json = null): BackupLog
    {
        $code = Artisan::call('capsule:backup', $options + ['--format' => 'json']);
        $json = Artisan::output();
        $this->assertSame(0, $code, $json);
        return BackupLog::successful()->latest('id')->firstOrFail();
    }

    private function checkCatalog(BackupLog $backup): void
    {
        foreach (['inspect' => 'id', 'verify' => '--id'] as $command => $argument) {
            $this->assertSame(0, Artisan::call('capsule:' . $command, [$argument => $backup->id, '--format' => 'json']), Artisan::output());
        }
    }
}
