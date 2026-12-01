<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserProfileResource;
use App\Models\User;
use App\Services\ActivityLogs\ActivityLogService;
use App\Services\Auth\LoginActivityService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    private const LOGIN_FAILED_MESSAGE = 'Login failed. Please correct the highlighted fields.';

    private const INACTIVE_ACCOUNT_MESSAGE = 'This account is inactive or disabled. Please contact your administrator for assistance.';

    public function __construct(
        private readonly LoginActivityService $activity,
        private readonly ActivityLogService $activityLog,
    ) {}

    /**
     * POST /api/v1/auth/login
     *
     * Authenticates the user, starts the web session (Sanctum SPA) and returns
     * the authenticated user's profile. Credential failures now return a
     * structured `errors` object so the SPA can mark only the field at fault.
     * A blocked account is still reported separately, and only after the
     * supplied password and selected role have both been verified. No password,
     * hash, role list, or other sensitive account data is ever exposed.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->only('email', 'password', 'role');
        $email = strtolower($credentials['email']);
        $selectedRole = Role::normalizeForLogin($credentials['role'] ?? null);

        $user = User::query()->with('role')->where('email', $email)->first();

        if (! $user) {
            $this->activity->recordFailed($email, $request);

            return ApiResponse::error(
                self::LOGIN_FAILED_MESSAGE,
                ['email' => ['Email address not found.']],
                JsonResponse::HTTP_UNAUTHORIZED,
            );
        }

        if (! Hash::check($credentials['password'], $user->password)) {
            $this->activity->recordFailed($email, $request);

            return ApiResponse::error(
                self::LOGIN_FAILED_MESSAGE,
                ['password' => ['Incorrect password. Please try again.']],
                JsonResponse::HTTP_UNAUTHORIZED,
            );
        }

        $actualRole = $user->roleName();
        if ($selectedRole === null || $actualRole !== $selectedRole) {
            $this->activity->recordFailed($email, $request);

            return ApiResponse::error(
                self::LOGIN_FAILED_MESSAGE,
                ['role' => ['Your account does not have this role.']],
                JsonResponse::HTTP_UNAUTHORIZED,
            );
        }

        if (! $user->canAuthenticate()) {
            $this->activity->recordFailed($email, $request);

            return ApiResponse::error(
                self::INACTIVE_ACCOUNT_MESSAGE,
                status: JsonResponse::HTTP_FORBIDDEN,
            );
        }

        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        } else {
            Auth::guard('web')->login($user);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $this->activity->recordLogin($user, $request);
        $this->activityLog->login($user);

        return ApiResponse::success('Login successful', new UserProfileResource($user));
    }

    /**
     * POST /api/v1/auth/logout
     *
     * Invalidates the current authenticated session.
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user) {
            $this->activity->recordLogout($user);
            $this->activityLog->logout($user);
        }

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $session = $request->session();
            $session->invalidate();
            $session->regenerateToken();
        }

        return ApiResponse::success('Logout successful');
    }

    /**
     * GET /api/v1/auth/me
     *
     * Returns the currently authenticated user's profile (id, name, email,
     * status, role and permissions).
     */
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success('Authenticated user', new UserProfileResource($request->user()));
    }
}
