<?php

namespace App\Services\Attendance;

use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AttendancePhotoRecoveryService
{
    private bool $locked = false;

    public function __construct(private readonly PrivateAttendancePhotoStorage $photos) {}

    public function assertNoTransaction(): void
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new RuntimeException('Attendance selfie operations cannot run inside an existing database transaction.');
        }
        if (! in_array($connection->getDriverName(), ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Attendance selfie recovery requires MySQL or SQLite.');
        }
        if ($connection->getDriverName() === 'mysql'
            && (int) $connection->selectFromWriteConnection('SELECT @@autocommit AS enabled')[0]->enabled !== 1) {
            throw new RuntimeException('Attendance selfie operations require database autocommit.');
        }
    }

    public function withLock(callable $callback, bool $wait = true): mixed
    {
        $this->assertNoTransaction();
        if ($this->locked) {
            throw new RuntimeException('The attendance selfie lock is not reentrant.');
        }
        $host = config('filesystems.attendance_selfie_host');
        $disk = Storage::disk('hr-private');
        if (! is_string($host) || $host === '' || ! hash_equals($host, (string) gethostname())
            || config('filesystems.disks.hr-private.driver') !== 'local'
            || ! $disk instanceof LocalFilesystemAdapter) {
            throw new RuntimeException('Attendance selfie storage requires the configured single host and local private disk.');
        }

        $root = $disk->path('');
        File::ensureDirectoryExists($root, 0700, true);
        $handle = fopen($root.DIRECTORY_SEPARATOR.'.attendance-selfie.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the attendance selfie lock.');
        }

        try {
            $wouldBlock = 0;
            if (! flock($handle, LOCK_EX | ($wait ? 0 : LOCK_NB), $wouldBlock)) {
                if ($wait || $wouldBlock !== 1) {
                    throw new RuntimeException('Unable to acquire the attendance selfie lock.');
                }

                return null;
            }

            $this->locked = true;
            try {
                return $callback();
            } finally {
                $this->locked = false;
                if (! flock($handle, LOCK_UN)) {
                    Log::error('Unable to release the attendance selfie lock.');
                }
            }
        } finally {
            fclose($handle);
        }
    }

    public function createIntent(string $tenantId, string $path): string
    {
        $this->assertLocked();
        $this->assertNoTransaction();
        $this->assertPath($tenantId, $path);
        if (Storage::disk('hr-private')->exists($path)
            || DB::table('attendance_photos')->useWritePdo()->where('storage_path', $path)->exists()) {
            throw new RuntimeException('The attendance selfie path is already reserved.');
        }
        $id = (string) Str::uuid();
        DB::table('attendance_photo_cleanup_intents')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'storage_path' => $path,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        return $id;
    }

    public function lockIntent(string $tenantId, string $id): void
    {
        $this->assertLocked();
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('The attendance intent must be locked in the attendance transaction.');
        }
        DB::table('attendance_photo_cleanup_intents')
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->update(['updated_at' => now('UTC')]);
        if (DB::table('attendance_photo_cleanup_intents')
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->lockForUpdate()
            ->first(['id']) === null) {
            throw new RuntimeException('The attendance cleanup intent is unavailable.');
        }
    }

    public function reconcile(string $tenantId, string $id): void
    {
        $this->assertLocked();
        $this->assertNoTransaction();

        DB::transaction(function () use ($tenantId, $id): void {
            // The write also acquires SQLite's database write lock.
            DB::table('attendance_photo_cleanup_intents')
                ->where('tenant_id', $tenantId)
                ->where('id', $id)
                ->update(['updated_at' => now('UTC')]);
            $intent = DB::table('attendance_photo_cleanup_intents')
                ->where('tenant_id', $tenantId)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();
            if ($intent === null) {
                return;
            }

            $this->assertPath($tenantId, $intent->storage_path);

            $committedPhoto = DB::table('attendance_photos')
                ->where('storage_path', $intent->storage_path)
                ->lockForUpdate()
                ->first(['id']);
            if ($committedPhoto === null) {
                $this->photos->delete($intent->storage_path);
            }

            DB::table('attendance_photo_cleanup_intents')
                ->where('tenant_id', $tenantId)
                ->where('id', $id)
                ->delete();
        });
    }

    /** @return array{processed: int, failed: int, busy: bool} */
    public function recover(int $limit): array
    {
        $result = $this->withLock(function () use ($limit): array {
            $processed = 0;
            $failed = 0;
            $intents = DB::table('attendance_photo_cleanup_intents')
                ->orderBy('last_failed_at')
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit($limit)
                ->get(['id', 'tenant_id']);
            foreach ($intents as $intent) {
                try {
                    $this->reconcile($intent->tenant_id, $intent->id);
                    $processed++;
                } catch (Throwable $exception) {
                    $failed++;
                    $this->reportFailure($intent->tenant_id, $intent->id, $exception);
                }
            }

            return ['processed' => $processed, 'failed' => $failed, 'busy' => false];
        }, false);

        return $result ?? ['processed' => 0, 'failed' => 0, 'busy' => true];
    }

    public function reportFailure(string $tenantId, string $id, Throwable $exception): void
    {
        Log::error('Attendance photo reconciliation failed.', [
            'intent_id' => $id,
            'exception_type' => $exception::class,
        ]);
        try {
            $this->assertNoTransaction();
            DB::table('attendance_photo_cleanup_intents')->where('tenant_id', $tenantId)->where('id', $id)
                ->update([
                    'failed_attempts' => DB::raw('failed_attempts + 1'),
                    'last_failed_at' => now('UTC'),
                ]);
        } catch (Throwable $recordingException) {
            Log::error('Attendance photo reconciliation failure could not be recorded.', [
                'intent_id' => $id,
                'exception_type' => $recordingException::class,
            ]);
        }
    }

    private function assertLocked(): void
    {
        if (! $this->locked) {
            throw new RuntimeException('The attendance selfie lock is required.');
        }
    }

    private function assertPath(string $tenantId, string $path): void
    {
        $pattern = '/\Aattendance\/'.preg_quote($tenantId, '/').'\/[0-9a-f-]{36}\.(jpg|png|webp)\z/i';
        if (! preg_match($pattern, $path)) {
            throw new RuntimeException('Invalid attendance cleanup intent path.');
        }
    }
}
