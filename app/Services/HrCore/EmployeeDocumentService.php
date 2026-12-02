<?php

namespace App\Services\HrCore;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeDocumentService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PrivateHrFileStorage $fileStorage,
    ) {}

    /**
     * @return Collection<int, EmployeeDocument>
     */
    public function documents(string $employeeId): Collection
    {
        return $this->employee($employeeId)->documents()->whereNull('archived_at')->get();
    }

    public function document(string $employeeId, string $documentId): EmployeeDocument
    {
        return $this->employee($employeeId)->documents()
            ->whereNull('archived_at')
            ->findOrFail($documentId);
    }

    public function upload(string $employeeId, array $attributes, UploadedFile $file, ?string $actorId): EmployeeDocument
    {
        $employee = $this->employee($employeeId);
        $path = $this->fileStorage->store($file, 'tenants/'.$employee->tenant_id.'/employees/'.$employee->id.'/documents');

        try {
            return DB::transaction(function () use ($employee, $attributes, $file, $actorId, $path): EmployeeDocument {
                $document = new EmployeeDocument;
                $document->id = (string) Str::uuid();
                $document->tenant_id = $employee->tenant_id;
                $document->employee_id = $employee->id;
                $document->uploaded_by_user_id = $actorId;
                $document->document_type = $attributes['document_type'];
                $document->title = $attributes['title'];
                $originalFilename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                $document->original_filename = Str::limit(
                    preg_replace('/[\x00-\x1F\x7F]/u', '', $originalFilename) ?? '',
                    255,
                    '',
                );
                $document->storage_path = $path;
                $document->mime_type = $file->getMimeType() ?? 'application/octet-stream';
                $document->size_bytes = $file->getSize();
                $document->save();

                return $document;
            });
        } catch (\Throwable $exception) {
            $this->fileStorage->delete($path);
            throw $exception;
        }
    }

    public function archive(string $employeeId, string $documentId): void
    {
        $document = $this->document($employeeId, $documentId);
        $document->archived_at = now();
        $document->save();
    }

    public function download(string $employeeId, string $documentId): StreamedResponse
    {
        $document = $this->document($employeeId, $documentId);
        if (! Storage::disk('hr-private')->exists($document->storage_path)) {
            abort(404, 'The employee document is not available.');
        }

        return Storage::disk('hr-private')->download(
            $document->storage_path,
            $document->original_filename,
            [
                'Content-Type' => $document->mime_type,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ],
        );
    }

    private function employee(string $id): Employee
    {
        return Employee::query()->where('tenant_id', $this->tenantContext->current()->id)->findOrFail($id);
    }
}
