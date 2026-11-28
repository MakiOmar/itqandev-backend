<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CurrentUserResource;
use App\Models\BlogPost;
use App\Services\ActivityLogService;
use App\Support\CacheKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            abort(401);
        }

        return response()->json([
            'user' => (new CurrentUserResource($user))->resolve(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            abort(401);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('users')->ignore($user->id)],
        ]);

        $previousPublicName = $user->publicAuthorName();
        if (array_key_exists('display_name', $data)) {
            $trimmed = trim((string) ($data['display_name'] ?? ''));
            $data['display_name'] = $trimmed === '' ? null : $trimmed;
        }

        $user->update($data);
        if ($user->publicAuthorName() !== $previousPublicName) {
            CacheKey::bump(BlogPost::class);
        }
        ActivityLogService::record('profile.updated', $user, [], $request);

        return response()->json([
            'success' => true,
            'user' => (new CurrentUserResource($user->fresh()))->resolve(),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            abort(401);
        }

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => [__('The provided password does not match your current password.')],
            ]);
        }

        $user->update([
            'password' => Hash::make($data['password']),
        ]);

        ActivityLogService::record('profile.password_changed', $user, [], $request);

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully.',
        ]);
    }
}
