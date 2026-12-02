<?php

namespace App\Services\HrCore;

use App\Models\Employee;
use App\Models\EmploymentContract;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmploymentContractService
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    /**
     * @return Collection<int, EmploymentContract>
     */
    public function contracts(string $employeeId): Collection
    {
        return $this->employee($employeeId)->contracts()->get();
    }

    public function contract(string $employeeId, string $contractId): EmploymentContract
    {
        return $this->employee($employeeId)->contracts()->findOrFail($contractId);
    }

    public function create(string $employeeId, array $attributes, ?string $actorId = null): EmploymentContract
    {
        return DB::transaction(function () use ($employeeId, $attributes, $actorId): EmploymentContract {
            $employee = $this->employee($employeeId, true);
            if (in_array($employee->status, ['resigned', 'terminated'], true)) {
                throw ValidationException::withMessages(['employee' => 'A contract cannot be added to a resigned or terminated employee.']);
            }
            $this->validateUniqueNumber($attributes['contract_number']);
            $this->validateNoOverlap($employee, $attributes);

            $contract = $employee->contracts()->create([
                'tenant_id' => $employee->tenant_id,
                ...$attributes,
                'status' => $attributes['status'] ?? 'active',
            ]);
            $employee->changeEvents()->create([
                'tenant_id' => $employee->tenant_id,
                'actor_user_id' => $actorId,
                'event_type' => 'contract_created',
                'changed_fields' => array_keys($attributes),
                'context' => ['contract_id' => $contract->id, 'status' => $contract->status],
            ]);

            return $contract;
        });
    }

    public function update(string $employeeId, string $contractId, array $attributes, ?string $actorId = null): EmploymentContract
    {
        return DB::transaction(function () use ($employeeId, $contractId, $attributes, $actorId): EmploymentContract {
            $employee = $this->employee($employeeId, true);
            $contract = $employee->contracts()->lockForUpdate()->findOrFail($contractId);
            if (isset($attributes['contract_number'])) {
                $this->validateUniqueNumber($attributes['contract_number'], $contract->id);
            }
            $effective = array_merge($contract->only([
                'contract_number', 'contract_type', 'start_date', 'end_date', 'status', 'notes',
            ]), $attributes);

            if (in_array($contract->status, ['completed', 'terminated'], true)
                && ($effective['status'] ?? $contract->status) !== $contract->status) {
                throw ValidationException::withMessages(['status' => 'A completed or terminated contract cannot be reactivated.']);
            }
            $this->validateNoOverlap($employee, $effective, $contract->id);
            $oldStatus = $contract->status;
            $contract->fill($attributes);
            $changedFields = array_keys($contract->getDirty());
            $contract->save();
            if ($changedFields !== []) {
                $employee->changeEvents()->create([
                    'tenant_id' => $employee->tenant_id,
                    'actor_user_id' => $actorId,
                    'event_type' => 'contract_updated',
                    'changed_fields' => $changedFields,
                    'context' => array_key_exists('status', $attributes)
                        ? ['contract_id' => $contract->id, 'from_status' => $oldStatus, 'to_status' => $contract->status]
                        : ['contract_id' => $contract->id],
                ]);
            }

            return $contract->fresh();
        });
    }

    private function validateNoOverlap(Employee $employee, array $attributes, ?string $exceptId = null): void
    {
        $start = Carbon::parse($attributes['start_date'])->toDateString();
        $end = isset($attributes['end_date']) && $attributes['end_date'] !== null
            ? Carbon::parse($attributes['end_date'])->toDateString()
            : null;
        if ($end !== null && $end < $start) {
            throw ValidationException::withMessages(['end_date' => 'The contract end date must be on or after its start date.']);
        }
        $query = $employee->contracts()
            ->whereDate('start_date', '<=', $end ?? '9999-12-31')
            ->where(fn ($builder) => $builder->whereNull('end_date')->orWhereDate('end_date', '>=', $start));

        if ($exceptId !== null) {
            $query->whereKeyNot($exceptId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['start_date' => 'The contract dates overlap another contract for this employee.']);
        }
    }

    private function validateUniqueNumber(string $number, ?string $exceptId = null): void
    {
        $query = EmploymentContract::query()
            ->where('tenant_id', $this->tenantContext->current()->id)
            ->where('contract_number', $number);
        if ($exceptId !== null) {
            $query->whereKeyNot($exceptId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['contract_number' => 'This contract number is already in use for the tenant.']);
        }
    }

    private function employee(string $id, bool $lock = false): Employee
    {
        $query = Employee::query()->where('tenant_id', $this->tenantContext->current()->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }
}
