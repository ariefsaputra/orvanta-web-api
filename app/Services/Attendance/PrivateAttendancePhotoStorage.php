<?php

namespace App\Services\Attendance;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class PrivateAttendancePhotoStorage
{
    /**
     * @return array{
     *     contents: string,
     *     mime_type: string,
     *     source_size_bytes: int,
     *     size_bytes: int,
     *     sha256: string,
     *     source_sha256: string,
     *     width: int,
     *     height: int
     * }
     */
    public function prepare(UploadedFile $file, int $maximumBytes): array
    {
        $source = $file->getRealPath();
        $sourceSize = $file->getSize();
        $mime = $source === false ? false : (new \finfo(FILEINFO_MIME_TYPE))->file($source);
        $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];

        if ($source === false || $sourceSize === false || $sourceSize <= 0
            || $sourceSize > min($maximumBytes, 5242880)
            || ! in_array($mime, $allowedTypes, true)) {
            throw new AttendanceCommandException(
                'INVALID_SELFIE',
                422,
                'The selfie must be a supported image within the configured size limit.',
            );
        }

        $imageInfo = @getimagesize($source);
        if ($imageInfo === false || $imageInfo['mime'] !== $mime) {
            throw new AttendanceCommandException(
                'INVALID_SELFIE',
                422,
                'The uploaded selfie is not a valid supported image.',
            );
        }

        [$width, $height] = [$imageInfo[0], $imageInfo[1]];
        if ($width <= 0 || $height <= 0 || $width > 8000 || $height > 8000
            || $width * $height > 20000000) {
            throw new AttendanceCommandException(
                'INVALID_SELFIE',
                422,
                'The selfie dimensions exceed the supported image limits.',
            );
        }

        $contents = file_get_contents($source);
        $image = $contents === false ? false : @imagecreatefromstring($contents);
        if ($image === false) {
            throw new AttendanceCommandException(
                'INVALID_SELFIE',
                422,
                'The uploaded selfie could not be decoded.',
            );
        }

        ob_start();
        try {
            $written = match ($mime) {
                'image/jpeg' => imagejpeg($image, null, 88),
                'image/png' => imagepng($image, null, 6),
                'image/webp' => imagewebp($image, null, 88),
            };
            $sanitized = ob_get_contents();
        } finally {
            ob_end_clean();
            imagedestroy($image);
        }

        if (! $written || $sanitized === false) {
            throw new RuntimeException('Unable to re-encode the validated attendance image.');
        }

        $storedSize = strlen($sanitized);
        if ($storedSize <= 0 || $storedSize > min($maximumBytes, 5242880)) {
            throw new AttendanceCommandException(
                'INVALID_SELFIE',
                422,
                'The sanitized selfie exceeds the configured size limit.',
            );
        }

        return [
            'contents' => $sanitized,
            'mime_type' => $mime,
            'source_size_bytes' => $sourceSize,
            'size_bytes' => $storedSize,
            'sha256' => hash('sha256', $sanitized),
            'source_sha256' => hash('sha256', $contents),
            'width' => $width,
            'height' => $height,
        ];
    }

    public function newPath(array $photo, string $tenantId): string
    {
        $extension = match ($photo['mime_type']) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        };

        return "attendance/{$tenantId}/".Str::uuid().'.'.$extension;
    }

    public function store(array $photo, string $path): string
    {
        if (! Storage::disk('hr-private')->put($path, $photo['contents'])) {
            throw new RuntimeException('The private attendance image could not be stored.');
        }

        return $path;
    }

    public function delete(string $path): void
    {
        $disk = Storage::disk('hr-private');
        if (! $disk->delete($path) || $disk->exists($path)) {
            throw new RuntimeException('The private attendance image could not be deleted.');
        }
    }
}
