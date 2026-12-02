<?php

namespace App\Models;

use Database\Factories\EmployeeChangeEventFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeChangeEvent extends Model
{
    /** @use HasFactory<EmployeeChangeEventFactory> */
    use HasFactory, HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'actor_user_id',
        'event_type',
        'changed_fields',
        'context',
        'created_at',
    ];

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changed_fields' => 'array',
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
