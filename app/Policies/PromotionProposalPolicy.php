<?php

namespace App\Policies;

use App\Models\PromotionProposal;
use App\Models\User;
use App\Policies\Concerns\ChecksManagePermissions;

class PromotionProposalPolicy
{
    use ChecksManagePermissions;

    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function approve(User $user, PromotionProposal $proposal): bool
    {
        return $user->hasRole(['super_admin', 'admin'])
            || $this->hasPermission($user, 'manage promotion');
    }

    public function apply(User $user, PromotionProposal $proposal): bool
    {
        return $this->canManage($user);
    }

    private function canManage(User $user): bool
    {
        return $user->hasRole(['super_admin', 'admin', 'company', 'editor'])
            || $this->hasPermission($user, 'manage promotion')
            || $this->hasPermission($user, 'manage seo');
    }
}
