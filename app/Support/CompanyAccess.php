<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class CompanyAccess
{
    public const VIEWER = 'VIEWER';
    public const ACCOUNTANT = 'ACCOUNTANT';
    public const ADMIN = 'ADMIN';

    public const RANK = [
        self::VIEWER => 1,
        self::ACCOUNTANT => 2,
        self::ADMIN => 3,
    ];

    /**
     * Resolve the user's role for the active (or given) company.
     * Super admins map to ADMIN (highest company role) for gate checks;
     * privileged voids still use is_super_admin directly.
     */
    public static function roleFor(?User $user, ?int $companyId = null): ?string
    {
        if (!$user) {
            return null;
        }

        if ($user->is_super_admin) {
            return self::ADMIN;
        }

        $companyId = $companyId ?? (int) session('company_id');
        if (!$companyId) {
            return null;
        }

        $role = DB::table('user_companies')
            ->where('user_id', $user->id)
            ->where('company_id', $companyId)
            ->value('role');

        if (!$role) {
            return null;
        }

        $role = strtoupper(trim((string) $role));

        return array_key_exists($role, self::RANK) ? $role : null;
    }

    public static function atLeast(?User $user, string $minRole, ?int $companyId = null): bool
    {
        if ($user?->is_super_admin) {
            return true;
        }

        $minRole = strtoupper(trim($minRole));
        $role = self::roleFor($user, $companyId);

        if (!$role || !isset(self::RANK[$role], self::RANK[$minRole])) {
            return false;
        }

        return self::RANK[$role] >= self::RANK[$minRole];
    }

    public static function isViewer(?User $user = null, ?int $companyId = null): bool
    {
        return self::atLeast($user ?? auth()->user(), self::VIEWER, $companyId);
    }

    public static function canOperate(?User $user = null, ?int $companyId = null): bool
    {
        return self::atLeast($user ?? auth()->user(), self::ACCOUNTANT, $companyId);
    }

    public static function canAdmin(?User $user = null, ?int $companyId = null): bool
    {
        return self::atLeast($user ?? auth()->user(), self::ADMIN, $companyId);
    }
}
