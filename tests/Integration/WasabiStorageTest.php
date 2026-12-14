<?php

namespace Dgtlss\Capsule\Tests\Integration;

use Dgtlss\Capsule\Models\BackupLog;
use Dgtlss\Capsule\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/** Uses Laravel's real S3 disk. No bucket or application credentials are inferred. */
class WasabiStorageTest extends TestCase
{
    private string $prefix;
    private string $payload;

    protected function setUp(): void
    {
        parent::setUp();
        $disk = $this->testDisk();
        $this->prefix = 'capsule-integration/' . bin2hex(random_bytes(16));
        $this->payload = random_bytes(70001);
        mkdir($this->testPath('source'), 0700);
        file_put_contents($this->testPath('source/fixture.bin'), $this->payload);
        config([
            'filesystems.disks.wasabi' => $disk,
            'capsule.default_disk' => 'wasabi',
            'capsule.additional_disks' => [],
            'capsule.backup_path' => $this->prefix,
            'capsule.files.enabled' => true,
            'capsule.files.paths' => [$this->testPath('source')],
            'capsule.files.exclude_paths' => [],
            'capsule.chunked_backup.chunk_size' => 32768,
            'capsule.security.encryption_driver' => null,
            'capsule.security.encryption_key' => null,
            'capsule.security.backup_password' => bin2hex(random_bytes(32)),
            'capsule.retention.cleanup_enabled' => false,
            'capsule.audit.enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->prefix)) {
                $disk = Storage::disk('wasabi');
                foreach ($disk->allFiles($this->prefix) as $path) {
                    $this->assertStringStartsWith($this->prefix . '/', $path);
                    $this->assertTrue($disk->delete($path));
                }
                $this->assertSame([], $disk->allFiles($this->prefix));
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function backupModes(): array
    {
        return [
            'staged AES ZIP' => [false, '.zip'],
            'streamed Capsule archive' => [true, '.capsule.enc'],
        ];
    }

    #[DataProvider('backupModes')]
    public function test_backup_verify_and_restore_from_the_recorded_disk(bool $stream, string $extension): void
    {
        $backup = $this->backup($stream);
        $this->assertSame('wasabi', $backup->metadata['storage']['disk']);
        $this->assertStringEndsWith($extension, $backup->file_path);
        $this->assertStoredArchive($backup);

        // Verify/restore must use the recorded disk even after a configuration change.
        config(['capsule.default_disk' => 'capsule-test']);
        $this->runCommand('capsule:verify', ['--id' => $backup->id]);
        $this->restore(['id' => $backup->id]);
    }

    public function test_incremental_restore_fetches_the_original_base_from_wasabi(): void
    {
        $base = $this->backup(false);
        file_put_contents($this->testPath('source/added.txt'), 'incremental data');
        $this->runCommand('capsule:backup', ['--encrypt' => true, '--incremental' => true]);
        $delta = BackupLog::successful()->latest('id')->firstOrFail();
        $this->assertSame('incremental', $delta->metadata['backup_type']);
        $this->assertSame($base->file_path, $delta->metadata['base_archive']['path']);
        $this->restore(['id' => $delta->id]);
        $this->assertSame('incremental data', file_get_contents($this->testPath('restored/root-0/added.txt')));
    }

    public function test_verification_rejects_a_same_size_object_replacement(): void
    {
        $backup = $this->backup(false);
        $disk = Storage::disk('wasabi');
        $this->assertStringStartsWith($this->prefix . '/', $backup->file_path);
        $bytes = $disk->get($backup->file_path);
        $bytes[0] = $bytes[0] ^ "\x01";
        $this->assertTrue($disk->put($backup->file_path, $bytes));
        $this->assertSame(1, Artisan::call('capsule:verify', ['--id' => $backup->id, '--format' => 'json']));
        $result = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('checksum', $result[0]['error']);
    }

    public function test_verified_replica_can_restore_without_the_primary_disk(): void
    {
        config(['capsule.default_disk' => 'capsule-test', 'capsule.additional_disks' => ['wasabi']]);
        $backup = $this->backup(false);
        $this->assertSame(['wasabi'], $backup->metadata['storage']['additional_disks']);
        $this->assertStoredArchive($backup);
        $this->assertTrue(Storage::disk('capsule-test')->delete($backup->file_path));
        $this->restore(['--disk' => 'wasabi', '--path' => $backup->file_path]);
    }

    private function backup(bool $stream): BackupLog
    {
        $this->runCommand('capsule:backup', ['--encrypt' => true, '--no-local' => $stream]);
        return BackupLog::successful()->sole();
    }

    private function assertStoredArchive(BackupLog $backup): void
    {
        $disk = Storage::disk('wasabi');
        $this->assertStringStartsWith($this->prefix . '/', $backup->file_path);
        // Successful streaming must remove every temporary capture chunk.
        $this->assertSame([$backup->file_path], $disk->allFiles($this->prefix));
        $bytes = $disk->get($backup->file_path);
        $this->assertSame($backup->file_size, strlen($bytes));
        $this->assertSame($backup->metadata['archive_sha256'], hash('sha256', $bytes));
    }

    private function restore(array $source): void
    {
        $this->runCommand('capsule:restore', $source + [
            '--target' => $this->testPath('restored'), '--files-only' => true, '--force' => true,
        ]);
        $this->assertSame($this->payload, file_get_contents($this->testPath('restored/root-0/fixture.bin')));
    }

    private function runCommand(string $name, array $options): void
    {
        $code = Artisan::call($name, $options + ['--format' => 'json']);
        $this->assertSame(0, $code, Artisan::output());
    }

    private function testDisk(): array
    {
        $options = ['driver' => 's3', 'use_path_style_endpoint' => true, 'throw' => true];
        $mode = getenv('CAPSULE_WASABI_TEST_MODE');
        if ($mode === 'local') {
            $port = filter_var(getenv('CAPSULE_WASABI_TEST_PORT'), FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            $this->assertNotFalse($port, 'Use the local Wasabi test runner.');
            return $options + [
                'bucket' => 'capsule-test', 'region' => 'eu-west-1',
                'key' => 'test', 'secret' => 'test', 'endpoint' => "http://127.0.0.1:{$port}",
            ];
        }

        if ($mode !== 'live') {
            $this->markTestSkipped('Run tests/Integration/run-wasabi.py or explicitly enable live Wasabi tests.');
        }
        $region = $this->requiredSetting('REGION');
        $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/D', $region);
        return $options + [
            'bucket' => $this->requiredSetting('BUCKET'),
            'region' => $region,
            'key' => $this->requiredSetting('ACCESS_KEY_ID'),
            'secret' => $this->requiredSetting('SECRET_ACCESS_KEY'),
            'endpoint' => "https://s3.{$region}.wasabisys.com",
        ];
    }

    private function requiredSetting(string $name): string
    {
        $variable = 'CAPSULE_WASABI_TEST_' . $name;
        $value = getenv($variable);
        if ($value === false || trim($value) === '') {
            $this->fail("Live Wasabi tests require {$variable}.");
        }
        return $value;
    }
}
