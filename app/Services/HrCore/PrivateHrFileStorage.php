<?php

namespace App\Services\HrCore;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class PrivateHrFileStorage
{
    public function store(UploadedFile $file, string $directory): string
    {
        $extension = $file->guessExtension();

        if ($extension === null) {
            throw new RuntimeException('The uploaded file type could not be determined.');
        }

        $path = trim($directory, '/').'/'.Str::uuid().'.'.$extension;
        $storedPath = Storage::disk('hr-private')->putFileAs(
            trim($directory, '/'),
            $file,
            basename($path),
        );

        if ($storedPath === false) {
            throw new RuntimeException('The private file could not be stored.');
        }

        return $storedPath;
    }

    public function delete(string $path): void
    {
        if (! Storage::disk('hr-private')->delete($path)) {
            throw new RuntimeException('The private file could not be deleted.');
        }
    }
}
