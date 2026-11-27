<?php

namespace App\Support;

use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Enforce Sanctum abilities on promotion routes.
 * Human login tokens default to ['*'] and pass all checks.
 */
final class PromotionTokenGate
{
    public const READ = 'promotion:read';

    public const APPLY = 'promotion:apply';

    public const PUBLISH = 'promotion:publish';

    public static function assertCan(Request $request, string $ability): void
    {
        $user = $request->user();
        if ($user === null) {
            abort(401);
        }

        $token = $user->currentAccessToken();
        if ($token === null) {
            // Session / cookie auth without a PAT: treat as full human access.
            return;
        }

        if ($token instanceof PersonalAccessToken) {
            $abilities = $token->abilities ?? [];
            if ($abilities === [] || in_array('*', $abilities, true)) {
                return;
            }
        }

        if (! $user->tokenCan($ability)) {
            abort(403, 'Token lacks required ability: '.$ability);
        }
    }

    public static function currentTokenId(Request $request): ?int
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            return (int) $token->id;
        }

        return null;
    }
}
