<?php

namespace App\Http\Middleware;

use App\Support\CompanyAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCompanyRole
{
    /**
     * Require at least the given company role for the session company.
     * Usage: middleware('company.role:ACCOUNTANT')
     */
    public function handle(Request $request, Closure $next, string $minRole = CompanyAccess::VIEWER): Response
    {
        $user = $request->user();

        if (!$user) {
            abort(403, 'Authentication required.');
        }

        // Super admins bypass company membership checks.
        if ($user->is_super_admin) {
            return $next($request);
        }

        $companyId = (int) session('company_id');
        if (!$companyId) {
            abort(403, 'No company selected.');
        }

        if (!CompanyAccess::atLeast($user, $minRole, $companyId)) {
            abort(403, 'You do not have permission to perform this action for the current company.');
        }

        return $next($request);
    }
}
