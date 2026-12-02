<?php

namespace App\Services\HrCore;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use App\Models\WorkLocation;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class EmployeeImportService
{
    private const REQUIRED_HEADERS = ['employee_number', 'first_name', 'last_name', 'join_date'];

    private const OPTIONAL_HEADERS = [
        'display_name', 'email', 'phone', 'birth_date', 'gender', 'address',
        'department_code', 'position_code', 'work_location_code', 'manager_employee_number',
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly EmployeeAssignmentService $assignmentService,
    ) {}

    public function template(): string
    {
        return "employee_number,first_name,last_name,join_date,display_name,email,phone,birth_date,gender,address,department_code,position_code,work_location_code,manager_employee_number\n";
    }

    /**
     * @return array{summary: array{rows_seen: int, valid_rows: int, invalid_rows: int, created: int}, errors: array<string, array<int, string>>}
     */
    public function import(UploadedFile $file, string $actorId): array
    {
        $rows = $this->readRows($file);
        $errors = [];
        if ($rows['error'] !== null) {
            $rowsSeen = $rows['line'] === 1 ? 0 : count($rows['records']) + 1;

            return $this->result($rowsSeen, 0, $rowsSeen === 0 ? 0 : 1, [$rows['line'] => [$rows['error']]]);
        }

        $records = $rows['records'];
        $numbersInFile = [];
        $emailsInFile = [];
        $valid = [];
        $tenantId = $this->tenantContext->current()->id;

        foreach ($records as $line => $record) {
            if (isset($record['__row_error'])) {
                $errors[$line][] = $record['__row_error'];

                continue;
            }
            $record['employee_number'] = strtoupper(trim((string) ($record['employee_number'] ?? '')));
            $record['email'] = isset($record['email']) && trim((string) $record['email']) !== ''
                ? strtolower(trim((string) $record['email']))
                : null;
            $record['department_code'] = $this->normalizeCode($record['department_code'] ?? null);
            $record['position_code'] = $this->normalizeCode($record['position_code'] ?? null);
            $record['work_location_code'] = $this->normalizeCode($record['work_location_code'] ?? null);
            $record['manager_employee_number'] = $this->normalizeCode($record['manager_employee_number'] ?? null);
            $record['gender'] = trim((string) ($record['gender'] ?? '')) ?: null;
            $record['join_date'] = trim((string) ($record['join_date'] ?? ''));
            $record['birth_date'] = trim((string) ($record['birth_date'] ?? '')) ?: null;

            $validator = Validator::make($record, [
                'employee_number' => ['required', 'string', 'max:50', 'regex:#^[A-Z0-9._/-]+$#'],
                'first_name' => ['required', 'string', 'max:255'],
                'last_name' => ['required', 'string', 'max:255'],
                'join_date' => ['required', 'date_format:Y-m-d'],
                'display_name' => ['nullable', 'string', 'max:255'],
                'email' => ['nullable', 'email', 'max:255'],
                'phone' => ['nullable', 'string', 'max:50'],
                'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'gender' => ['nullable', 'in:female,male,non_binary,prefer_not_to_say'],
                'address' => ['nullable', 'string', 'max:10000'],
            ]);
            if ($validator->fails()) {
                $errors[$line] = $validator->errors()->all();

                continue;
            }

            if (isset($numbersInFile[$record['employee_number']])) {
                $errors[$line][] = 'The employee number is duplicated in this file.';

                continue;
            }
            $numbersInFile[$record['employee_number']] = $line;
            if ($record['email'] !== null) {
                if (isset($emailsInFile[$record['email']])) {
                    $errors[$line][] = 'The email is duplicated in this file.';

                    continue;
                }
                $emailsInFile[$record['email']] = $line;
            }
            if (Employee::query()->withTrashed()->where('tenant_id', $tenantId)
                ->where('employee_number', $record['employee_number'])->exists()) {
                $errors[$line][] = 'The employee number is already in use for this tenant.';

                continue;
            }

            $record['department'] = $record['department_code'] === null ? null : Department::query()
                ->where('tenant_id', $tenantId)->where('is_active', true)
                ->where('code', $record['department_code'])->first();
            $record['position'] = $record['position_code'] === null ? null : Position::query()
                ->where('tenant_id', $tenantId)->where('is_active', true)
                ->where('code', $record['position_code'])->first();
            $record['work_location'] = $record['work_location_code'] === null ? null : WorkLocation::query()
                ->where('tenant_id', $tenantId)->where('is_active', true)
                ->where('code', $record['work_location_code'])->first();

            if ($record['department_code'] !== null && $record['department'] === null) {
                $errors[$line][] = 'The department code does not exist or is inactive.';
            }
            if ($record['position_code'] !== null && $record['position'] === null) {
                $errors[$line][] = 'The position code does not exist or is inactive.';
            }
            if ($record['work_location_code'] !== null && $record['work_location'] === null) {
                $errors[$line][] = 'The work location code does not exist or is inactive.';
            }
            if ($record['position']?->department_id !== null
                && $record['department']?->id !== $record['position']->department_id) {
                $errors[$line][] = 'The position does not belong to the selected department.';
            }

            if ($errors[$line] ?? false) {
                continue;
            }
            $valid[$line] = $record;
        }

        $this->validateManagers($valid, $tenantId, $errors);
        $seen = count($records);
        $invalid = count($errors);
        if ($errors !== []) {
            return $this->result($seen, $seen - $invalid, $invalid, $errors);
        }

        $created = DB::transaction(function () use ($valid, $tenantId, $actorId): int {
            $employeesByNumber = [];
            foreach ($valid as $line => $record) {
                $employee = Employee::query()->create([
                    'tenant_id' => $tenantId,
                    'employee_number' => $record['employee_number'],
                    'first_name' => trim($record['first_name']),
                    'last_name' => trim($record['last_name']),
                    'display_name' => $this->nullableValue($record['display_name'] ?? null),
                    'email' => $record['email'],
                    'phone' => $this->nullableValue($record['phone'] ?? null),
                    'birth_date' => $record['birth_date'],
                    'gender' => $record['gender'],
                    'address' => $this->nullableValue($record['address'] ?? null),
                    'join_date' => $record['join_date'],
                    'status' => 'active',
                ]);
                $employeesByNumber[$employee->employee_number] = $employee;
                $employee->changeEvents()->create([
                    'tenant_id' => $tenantId,
                    'actor_user_id' => $actorId,
                    'event_type' => 'employee_imported',
                    'changed_fields' => ['employee_number', 'first_name', 'last_name', 'join_date'],
                ]);
            }

            foreach ($valid as $record) {
                $employee = $employeesByNumber[$record['employee_number']];
                $managerNumber = $record['manager_employee_number'];
                $managerId = $managerNumber === null
                    ? null
                    : ($employeesByNumber[$managerNumber]->id
                        ?? Employee::query()->where('tenant_id', $tenantId)
                            ->where('employee_number', $managerNumber)->value('id'));

                if ($record['department'] || $record['position'] || $record['work_location'] || $managerId !== null) {
                    $this->assignmentService->create($employee->id, [
                        'department_id' => $record['department']?->id,
                        'position_id' => $record['position']?->id,
                        'work_location_id' => $record['work_location']?->id,
                        'manager_employee_id' => $managerId,
                        'effective_from' => $record['join_date'],
                    ], $actorId);
                }
            }

            return count($valid);
        });

        return $this->result($seen, count($valid), 0, [], $created);
    }

    /**
     * @param  array<int, array<string, mixed>>  $valid
     * @param  array<string, array<int, string>>  $errors
     */
    private function validateManagers(array $valid, string $tenantId, array &$errors): void
    {
        $validNumbers = array_fill_keys(array_map(
            fn (array $record): string => $record['employee_number'],
            $valid,
        ), true);
        $graph = [];
        $lineByNumber = [];
        $recordByNumber = [];
        foreach ($valid as $line => $record) {
            $lineByNumber[$record['employee_number']] = $line;
            $recordByNumber[$record['employee_number']] = $record;
        }

        foreach ($valid as $line => $record) {
            $managerNumber = $record['manager_employee_number'];
            if ($managerNumber === null) {
                continue;
            }
            if ($managerNumber === $record['employee_number']) {
                $errors[$line][] = 'An employee cannot report to themselves.';

                continue;
            }
            if (isset($validNumbers[$managerNumber])) {
                if ($recordByNumber[$managerNumber]['join_date'] > $record['join_date']) {
                    $errors[$line][] = 'The manager must have joined by the employee start date.';

                    continue;
                }
                $graph[$record['employee_number']] = $managerNumber;

                continue;
            }
            $manager = Employee::query()->where('tenant_id', $tenantId)
                ->where('employee_number', $managerNumber)->where('status', 'active')->first();
            if ($manager === null) {
                $errors[$line][] = 'The manager employee number does not exist or is inactive.';

                continue;
            }
            if ($manager->join_date->toDateString() > $record['join_date']) {
                $errors[$line][] = 'The manager must have joined by the employee start date.';

                continue;
            }
            if ($this->existingManagerChainContains($manager, $record['employee_number'], $tenantId, $record['join_date'])) {
                $errors[$line][] = 'The reporting hierarchy cannot contain a cycle.';
            }
        }

        $visited = [];
        $stack = [];
        $stackPositions = [];
        $visit = function (string $employeeNumber) use (&$visit, &$visited, &$stack, &$stackPositions, $graph, $lineByNumber, &$errors): void {
            if (isset($stackPositions[$employeeNumber])) {
                foreach (array_slice($stack, $stackPositions[$employeeNumber]) as $cycleNumber) {
                    $errors[$lineByNumber[$cycleNumber]][] = 'The reporting hierarchy cannot contain a cycle.';
                }

                return;
            }
            if (isset($visited[$employeeNumber])) {
                return;
            }

            $stackPositions[$employeeNumber] = count($stack);
            $stack[] = $employeeNumber;
            if (isset($graph[$employeeNumber])) {
                $visit($graph[$employeeNumber]);
            }
            array_pop($stack);
            unset($stackPositions[$employeeNumber]);
            $visited[$employeeNumber] = true;
        };
        foreach (array_keys($graph) as $employeeNumber) {
            $visit($employeeNumber);
        }
    }

    private function existingManagerChainContains(Employee $manager, string $employeeNumber, string $tenantId, string $asOf): bool
    {
        $visited = [];
        $cursor = $manager;
        while ($cursor !== null) {
            if ($cursor->employee_number === $employeeNumber || isset($visited[$cursor->id])) {
                return true;
            }
            $visited[$cursor->id] = true;
            $managerId = $cursor->assignments()
                ->whereDate('effective_from', '<=', $asOf)
                ->where(fn ($query) => $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $asOf))
                ->value('manager_employee_id');
            $cursor = $managerId === null
                ? null
                : Employee::query()->withTrashed()->where('tenant_id', $tenantId)->find($managerId);
        }

        return false;
    }

    /**
     * @return array{records: array<int, array<string, string|null>>, error: ?string, line: int}
     */
    private function readRows(UploadedFile $file): array
    {
        $stream = fopen($file->getRealPath(), 'r');
        if ($stream === false) {
            throw new RuntimeException('The employee import file could not be read.');
        }

        try {
            $headers = fgetcsv($stream, null, ',', '"', '');
            if (! is_array($headers)) {
                return ['records' => [], 'error' => 'The CSV file is empty.', 'line' => 1];
            }
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
            $headers = array_map(fn ($header): string => trim((string) $header), $headers);
            if (count($headers) !== count(array_unique($headers))
                || array_diff(self::REQUIRED_HEADERS, $headers) !== []
                || array_diff($headers, [...self::REQUIRED_HEADERS, ...self::OPTIONAL_HEADERS]) !== []) {
                return ['records' => [], 'error' => 'The CSV header is invalid or contains unsupported columns.', 'line' => 1];
            }

            $records = [];
            $line = 1;
            while (($values = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $line++;
                if ($values === [null] || $values === []) {
                    continue;
                }
                if (count($records) >= 500) {
                    return ['records' => $records, 'error' => 'The CSV may contain no more than 500 data rows.', 'line' => $line];
                }
                if (count($values) !== count($headers)) {
                    $records[$line] = [];
                    $records[$line]['__row_error'] = 'The number of fields does not match the CSV header.';

                    continue;
                }
                $record = array_combine($headers, $values);
                $records[$line] = array_map(fn ($value): ?string => trim((string) $value) === '' ? null : trim((string) $value), $record);
            }

            return ['records' => $records, 'error' => null, 'line' => 1];
        } finally {
            fclose($stream);
        }
    }

    private function normalizeCode(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : strtoupper(trim($value));
    }

    private function nullableValue(mixed $value): ?string
    {
        return $value === null || trim((string) $value) === '' ? null : trim((string) $value);
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array{summary: array{rows_seen: int, valid_rows: int, invalid_rows: int, created: int}, errors: array<string, array<int, string>>}
     */
    private function result(int $seen, int $valid, int $invalid, array $errors, int $created = 0): array
    {
        return [
            'summary' => [
                'rows_seen' => $seen,
                'valid_rows' => $valid,
                'invalid_rows' => $invalid,
                'created' => $created,
            ],
            'errors' => $errors,
        ];
    }
}
