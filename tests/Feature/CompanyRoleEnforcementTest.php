<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CompanyAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class CompanyRoleEnforcementTest extends TestCase
{
    public function test_role_rank_helpers(): void
    {
        $this->assertSame(1, CompanyAccess::RANK[CompanyAccess::VIEWER]);
        $this->assertTrue(CompanyAccess::RANK[CompanyAccess::ADMIN] > CompanyAccess::RANK[CompanyAccess::ACCOUNTANT]);
    }

    public function test_gates_are_registered(): void
    {
        $this->assertTrue(Gate::has('company.view'));
        $this->assertTrue(Gate::has('company.operate'));
        $this->assertTrue(Gate::has('company.admin'));
        $this->assertTrue(Gate::has('super.admin'));
    }

    public function test_viewer_denied_operate_and_admin_gates(): void
    {
        $user = new User([
            'is_super_admin' => false,
            'is_active' => true,
        ]);
        $user->id = 999001;

        // Without membership, all company gates fail.
        $this->assertFalse(CompanyAccess::atLeast($user, CompanyAccess::VIEWER, 1));
        $this->assertFalse(Gate::forUser($user)->allows('company.operate'));
        $this->assertFalse(Gate::forUser($user)->allows('company.admin'));
    }

    public function test_super_admin_bypasses_company_role_checks(): void
    {
        $user = new User([
            'is_super_admin' => true,
            'is_active' => true,
        ]);
        $user->id = 999002;

        $this->assertTrue(CompanyAccess::atLeast($user, CompanyAccess::ADMIN, 1));
        $this->assertTrue(Gate::forUser($user)->allows('company.operate'));
        $this->assertTrue(Gate::forUser($user)->allows('company.admin'));
        $this->assertTrue(Gate::forUser($user)->allows('super.admin'));
    }
}
