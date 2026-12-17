<?php

namespace Dgtlss\Capsule\Tests\Feature;

use Dgtlss\Capsule\Models\BackupLog;
use Dgtlss\Capsule\Services\RetentionService;
use Dgtlss\Capsule\Tests\TestCase;
use Illuminate\Support\Facades\Storage;

class RetentionReplicaTest extends TestCase
{
    protected function backup(): BackupLog
    {
        Storage::fake('replica');
        foreach (['capsule-test', 'replica'] as $disk) {
            Storage::disk($disk)->put('backups/old.zip', 'archive');
        }
        $log = BackupLog::create([
            'started_at' => now()->subDays(20), 'completed_at' => now()->subDays(20),
            'status' => 'success', 'file_path' => 'backups/old.zip', 'file_size' => 7,
            'metadata' => [
                'storage' => ['disk' => 'capsule-test', 'backup_path' => 'backups', 'additional_disks' => ['replica']],
                'retention' => ['days' => 1, 'count' => 0, 'min_keep' => 0],
            ],
        ]);
        $log->created_at = now()->subDays(20);
        $log->save();
        return $log;
    }

    public function test_primary_expires_first_and_scoped_cleanup_later_removes_the_promoted_replica(): void
    {
        $log = $this->backup();
        config(['capsule.retention.disk_days' => ['capsule-test' => 7, 'replica' => 30]]);
        $service = app(RetentionService::class);
        $options = ['scope' => RetentionService::currentScope(), 'storage' => true];
        $dry = $service->cleanup($options + ['dry_run' => true]);
        $this->assertSame(1, $dry['count']);
        Storage::disk('capsule-test')->assertExists('backups/old.zip');
        $this->assertSame('capsule-test', $log->fresh()->metadata['storage']['disk']);

        $this->assertSame($dry, $service->cleanup($options));
        Storage::disk('capsule-test')->assertMissing('backups/old.zip');
        Storage::disk('replica')->assertExists('backups/old.zip');
        $storage = $log->fresh()->metadata['storage'];
        $this->assertSame('replica', $storage['disk']);
        $this->assertSame([], $storage['additional_disks']);
        $this->assertSame(0, $service->cleanup($options)['count']);

        $this->artisan('capsule:download', ['id' => $log->id, '--path' => $this->testPath('downloads')])
            ->assertSuccessful();
        $this->assertSame('archive', file_get_contents($this->testPath('downloads/old.zip')));

        $this->travel(11)->days();
        $this->assertSame(1, $service->cleanup($options)['count']);
        $this->assertNull($log->fresh());
        Storage::disk('replica')->assertMissing('backups/old.zip');
    }

    public function test_saved_disk_days_can_expire_only_the_replica_and_days_option_overrides_them(): void
    {
        $log = $this->backup();
        $metadata = $log->metadata;
        $metadata['retention']['disk_days'] = ['capsule-test' => 30];
        $log->update(['metadata' => $metadata]);
        $service = app(RetentionService::class);
        $this->assertSame(1, $service->cleanup()['count']);
        Storage::disk('capsule-test')->assertExists('backups/old.zip');
        Storage::disk('replica')->assertMissing('backups/old.zip');
        $this->assertSame([], $log->fresh()->metadata['storage']['additional_disks']);

        $this->assertSame(1, $service->cleanup(['days' => 7])['count']);
        $this->assertNull($log->fresh());
    }

    public function test_cleanup_preserves_primary_when_retained_replica_is_missing(): void
    {
        $log = $this->backup();
        config(['capsule.retention.disk_days' => ['replica' => 30]]);
        Storage::disk('replica')->delete('backups/old.zip');
        $result = app(RetentionService::class)->cleanup();
        $this->assertCount(1, $result['errors']);
        $this->assertSame(0, $result['count']);
        Storage::disk('capsule-test')->assertExists('backups/old.zip');
        $this->assertSame('capsule-test', $log->fresh()->metadata['storage']['disk']);
    }

    public function test_retained_increment_protects_its_base_on_the_shorter_lived_disk(): void
    {
        $base = $this->backup();
        config(['capsule.retention.disk_days' => ['replica' => 30]]);
        BackupLog::create([
            'started_at' => now(), 'status' => 'success', 'file_path' => 'backups/child.zip',
            'metadata' => [
                'base_archive' => ['disk' => 'capsule-test', 'path' => 'backups/old.zip'],
                'retention' => ['days' => 7, 'count' => 0, 'min_keep' => 0],
            ],
        ]);
        $this->assertSame(0, app(RetentionService::class)->cleanup()['count']);
        Storage::disk('capsule-test')->assertExists('backups/old.zip');
        $this->assertSame('capsule-test', $base->fresh()->metadata['storage']['disk']);
    }

    public function test_retention_deletes_recorded_replicas_even_after_configuration_changes(): void
    {
        $log = $this->backup();
        config(['capsule.additional_disks' => []]);
        $result = app(RetentionService::class)->cleanup();
        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['count']);
        $this->assertNull($log->fresh());
        Storage::disk('capsule-test')->assertMissing('backups/old.zip');
        Storage::disk('replica')->assertMissing('backups/old.zip');
    }

    public function test_orphan_cleanup_preserves_a_retained_replica(): void
    {
        $log = $this->backup();
        $log->created_at = now();
        $log->save();
        $result = app(RetentionService::class)->cleanup(['storage' => true]);
        $this->assertSame([], $result['errors']);
        $this->assertSame(0, $result['count']);
        Storage::disk('replica')->assertExists('backups/old.zip');
    }

    public function test_replica_used_by_another_backup_is_preserved(): void
    {
        $old = $this->backup();
        $other = BackupLog::create([
            'started_at' => now(), 'status' => 'success', 'file_path' => 'backups/old.zip',
            'metadata' => ['storage' => ['disk' => 'replica', 'backup_path' => 'backups'], 'retention' => ['count' => 10]],
        ]);
        app(RetentionService::class)->cleanup();
        $this->assertNull($old->fresh());
        $this->assertNotNull($other->fresh());
        Storage::disk('replica')->assertExists('backups/old.zip');
    }
}
