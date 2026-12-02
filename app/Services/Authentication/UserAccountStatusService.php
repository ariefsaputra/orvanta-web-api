<?php

namespace App\Services\Authentication;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class UserAccountStatusService
{
    public function disable(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $account = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $account->account_status = User::ACCOUNT_STATUS_DISABLED;
            $account->save();
            $account->tokens()->delete();
        });
    }

    public function reactivate(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $account = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $account->account_status = User::ACCOUNT_STATUS_ACTIVE;
            $account->save();
        });
    }
}
