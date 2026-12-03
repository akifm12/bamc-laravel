<?php

namespace App\Http\Controllers;

use App\Support\CompanyAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    private function assertCompanyAdmin(): void
    {
        abort_unless(CompanyAccess::canAdmin(), 403, 'Company admin required.');
    }

    private function assertSuperAdmin(): void
    {
        abort_unless(auth()->user()->is_super_admin, 403, 'Super admin only.');
    }

    private function currentCompanyId(): int
    {
        $companyId = (int) session('company_id');
        abort_unless($companyId > 0 || auth()->user()->is_super_admin, 403, 'No company selected.');
        return $companyId;
    }

    public function index()
    {
        $this->assertCompanyAdmin();
        $auth = auth()->user();
        $companyId = $this->currentCompanyId();

        if ($auth->is_super_admin) {
            $users = DB::table('users')->orderBy('created_at', 'desc')->get();
            $companies = DB::table('companies')->get();
            $userCompanies = DB::table('user_companies')
                ->join('companies', 'companies.id', '=', 'user_companies.company_id')
                ->select('user_companies.user_id', 'companies.name', 'user_companies.role')
                ->get()
                ->groupBy('user_id');
        } else {
            $users = DB::table('users')
                ->join('user_companies', 'users.id', '=', 'user_companies.user_id')
                ->where('user_companies.company_id', $companyId)
                ->select('users.*', 'user_companies.role as company_role')
                ->orderBy('users.created_at', 'desc')
                ->get();
            $companies = DB::table('companies')->where('id', $companyId)->get();
            $userCompanies = DB::table('user_companies')
                ->join('companies', 'companies.id', '=', 'user_companies.company_id')
                ->where('user_companies.company_id', $companyId)
                ->select('user_companies.user_id', 'companies.name', 'user_companies.role')
                ->get()
                ->groupBy('user_id');
        }

        return view('users.index', compact('users', 'companies', 'userCompanies'));
    }

    public function activate($id)
    {
        $this->assertCompanyAdmin();
        $this->assertCanManageUser((int) $id);
        DB::table('users')->where('id', $id)->update(['is_active' => true, 'updated_at' => now()]);
        return back()->with('success', 'User activated.');
    }

    public function deactivate($id)
    {
        $this->assertCompanyAdmin();
        $this->assertCanManageUser((int) $id);
        if ($id == auth()->id()) {
            return back()->with('error', 'Cannot deactivate yourself.');
        }
        DB::table('users')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()]);
        return back()->with('success', 'User deactivated.');
    }

    public function makeAdmin($id)
    {
        $this->assertSuperAdmin();
        DB::table('users')->where('id', $id)->update(['is_super_admin' => true, 'updated_at' => now()]);
        return back()->with('success', 'User promoted to super admin.');
    }

    public function destroy($id)
    {
        $this->assertSuperAdmin();
        if ($id == auth()->id()) {
            return back()->with('error', 'Cannot delete yourself.');
        }
        DB::table('user_companies')->where('user_id', $id)->delete();
        DB::table('password_reset_tokens')->where('user_id', $id)->delete();
        DB::table('users')->where('id', $id)->delete();
        return back()->with('success', 'User deleted.');
    }

    public function create()
    {
        $this->assertCompanyAdmin();
        $auth = auth()->user();
        $companyId = $this->currentCompanyId();
        $companies = $auth->is_super_admin
            ? DB::table('companies')->get()
            : DB::table('companies')->where('id', $companyId)->get();

        return view('users.create', compact('companies'));
    }

    public function store(Request $request)
    {
        $this->assertCompanyAdmin();
        $auth = auth()->user();
        $companyId = $this->currentCompanyId();

        $request->validate([
            'full_name' => 'required|string',
            'email'     => 'required|email|unique:users,email',
            'username'  => 'required|string|unique:users,username',
            'password'  => 'required|min:8|confirmed',
            'role'      => 'nullable|in:ADMIN,ACCOUNTANT,VIEWER',
        ]);

        $assignCompanyId = $auth->is_super_admin
            ? (int) ($request->company_id ?: $companyId)
            : $companyId;

        abort_unless($assignCompanyId > 0, 422, 'Company is required.');

        if (!$auth->is_super_admin) {
            abort_unless($assignCompanyId === $companyId, 403);
        }

        $hash = '$2y$' . substr(password_hash($request->password, PASSWORD_BCRYPT), 4);

        $userId = DB::table('users')->insertGetId([
            'full_name'       => $request->full_name,
            'email'           => $request->email,
            'username'        => $request->username,
            'hashed_password' => $hash,
            'is_active'       => true,
            'is_super_admin'  => $auth->is_super_admin && $request->has('is_super_admin'),
            'failed_logins'   => 0,
            'mfa_enabled'     => false,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        DB::table('user_companies')->insert([
            'user_id'    => $userId,
            'company_id' => $assignCompanyId,
            'role'       => strtoupper($request->role ?? 'VIEWER'),
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect('/users')->with('success', 'User created successfully.');
    }

    public function assignCompany(Request $request, $id)
    {
        $this->assertCompanyAdmin();
        $auth = auth()->user();
        $companyId = $this->currentCompanyId();
        $targetCompanyId = $auth->is_super_admin
            ? (int) $request->company_id
            : $companyId;

        abort_unless($targetCompanyId > 0, 422);
        if (!$auth->is_super_admin) {
            abort_unless($targetCompanyId === $companyId, 403);
        }

        $exists = DB::table('user_companies')
            ->where('user_id', $id)
            ->where('company_id', $targetCompanyId)
            ->exists();
        if (!$exists) {
            DB::table('user_companies')->insert([
                'user_id'    => $id,
                'company_id' => $targetCompanyId,
                'role'       => strtoupper($request->role ?? 'VIEWER'),
                'is_default' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        return back()->with('success', 'Company assigned.');
    }

    public function removeCompany($id, $companyId)
    {
        $this->assertCompanyAdmin();
        $auth = auth()->user();
        $sessionCompanyId = $this->currentCompanyId();
        if (!$auth->is_super_admin) {
            abort_unless((int) $companyId === $sessionCompanyId, 403);
            $this->assertCanManageUser((int) $id);
        }

        DB::table('user_companies')
            ->where('user_id', $id)
            ->where('company_id', $companyId)
            ->delete();
        return back()->with('success', 'Company removed.');
    }

    public function edit($id)
    {
        $this->assertCompanyAdmin();
        $this->assertCanManageUser((int) $id);

        $auth = auth()->user();
        $companyId = $this->currentCompanyId();
        $user = DB::table('users')->where('id', $id)->first();
        abort_unless($user, 404);

        $companies = $auth->is_super_admin
            ? DB::table('companies')->get()
            : DB::table('companies')->where('id', $companyId)->get();

        $assigned = DB::table('user_companies')
            ->where('user_id', $id)
            ->when(!$auth->is_super_admin, fn ($q) => $q->where('company_id', $companyId))
            ->pluck('company_id')
            ->toArray();

        $assignedRoles = DB::table('user_companies')
            ->where('user_id', $id)
            ->pluck('role', 'company_id')
            ->map(fn ($role) => strtoupper((string) $role))
            ->toArray();

        return view('users.edit', compact('user', 'companies', 'assigned', 'assignedRoles'));
    }

    public function update(Request $request, $id)
    {
        $this->assertCompanyAdmin();
        $this->assertCanManageUser((int) $id);

        $auth = auth()->user();
        $companyId = $this->currentCompanyId();

        $request->validate([
            'full_name' => 'required|string|max:255',
            'username'  => 'required|string|max:255|unique:users,username,' . $id,
            'email'     => 'required|email|max:255|unique:users,email,' . $id,
        ]);

        $update = [
            'full_name'  => $request->full_name,
            'username'   => $request->username,
            'email'      => $request->email,
            'is_active'  => $request->has('is_active'),
            'updated_at' => now(),
        ];

        if ($auth->is_super_admin) {
            $update['is_super_admin'] = $request->has('is_super_admin');
        }

        DB::table('users')->where('id', $id)->update($update);

        if ($request->filled('password')) {
            $request->validate(['password' => 'min:8|confirmed']);
            DB::table('users')->where('id', $id)->update([
                'hashed_password' => \Illuminate\Support\Facades\Hash::make($request->password),
                'updated_at'      => now(),
            ]);
        }

        if ($auth->is_super_admin) {
            DB::table('user_companies')->where('user_id', $id)->delete();
            if ($request->has('companies')) {
                foreach ($request->companies as $cid) {
                    DB::table('user_companies')->insert([
                        'user_id'    => $id,
                        'company_id' => $cid,
                        'role'       => strtoupper($request->input("role_{$cid}", 'VIEWER')),
                        'is_default' => false,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        } else {
            $role = strtoupper($request->input("role_{$companyId}", $request->input('role', 'VIEWER')));
            if (!in_array($role, [CompanyAccess::ADMIN, CompanyAccess::ACCOUNTANT, CompanyAccess::VIEWER], true)) {
                $role = CompanyAccess::VIEWER;
            }

            $exists = DB::table('user_companies')
                ->where('user_id', $id)
                ->where('company_id', $companyId)
                ->exists();

            if ($exists) {
                DB::table('user_companies')
                    ->where('user_id', $id)
                    ->where('company_id', $companyId)
                    ->update(['role' => $role, 'updated_at' => now()]);
            } else {
                DB::table('user_companies')->insert([
                    'user_id'    => $id,
                    'company_id' => $companyId,
                    'role'       => $role,
                    'is_default' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return redirect('/users')->with('success', 'User updated successfully.');
    }

    private function assertCanManageUser(int $userId): void
    {
        if (auth()->user()->is_super_admin) {
            return;
        }

        $companyId = $this->currentCompanyId();
        $linked = DB::table('user_companies')
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->exists();
        abort_unless($linked, 403, 'User is not a member of this company.');
    }
}
