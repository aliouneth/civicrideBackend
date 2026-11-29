<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserInviteRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\SecurityAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class UserController extends Controller
{
    public function index(Request $request)
    {
        abort_if(! $request->user()->canDo('users.manage'), 403);

        // Eager load role (avoids N+1); cursor pagination (stable under inserts).
        $users = User::with('role')->orderBy('id')->cursorPaginate(25);

        return response()->json($users);
    }

    /** Active Support Team users, for the ride form's support-user picker. */
    public function supportTeamUsers(Request $request)
    {
        abort_if(! $request->user()->canDo('rides.create') && ! $request->user()->canDo('rides.review_submissions'), 403);

        $users = User::where('is_active', true)
            ->whereHas('role', fn ($query) => $query->where('name', 'support_team'))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'email']);

        return response()->json(['data' => $users]);
    }

    /**
     * Invite scheduler/admin/driver/support staff: creates the user with a
     * temporary password that is returned to the inviter (no email
     * infrastructure yet). The first login forces a password change.
     */
    public function invite(UserInviteRequest $request)
    {
        $data = $request->validated();

        $tenant = app('tenant');
        if (User::where('tenant_id', $tenant->id)->where('email', $data['email'])->exists()) {
            return response()->json(['message' => 'Email already invited in this agency.'], 422);
        }

        $role = Role::where('tenant_id', $tenant->id)->where('name', $data['role'])->firstOrFail();

        $temporaryPassword = Str::random(16);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'role_id' => $role->id,
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => $temporaryPassword,
            'must_change_password' => true,
        ]);

        if ($data['role'] === 'driver') {
            $user->driverProfile()->create(['license_number' => 'PENDING']);
        }

        // Audit trail; the temporary password is deliberately NOT recorded.
        SecurityAuditLogger::record('user.invited', $request, actor: $request->user(), subject: $user, context: ['role' => $data['role']]);

        return response()->json([
            'user' => $user->fresh('role'),
            'temporary_password' => $temporaryPassword,
        ], 201);
    }

    public function toggleActive(Request $request, User $user)
    {
        abort_if(! $request->user()->canDo('users.manage'), 403);

        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'You cannot disable your own account.'], 422);
        }

        $user->update(['is_active' => ! $user->is_active]);

        SecurityAuditLogger::record('user.status_changed', $request, actor: $request->user(), subject: $user, context: ['is_active' => $user->is_active]);

        return response()->json($user->fresh('role'));
    }
}
