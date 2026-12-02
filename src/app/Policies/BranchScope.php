<?php

declare(strict_types=1);

namespace App\Policies;

final class BranchScope
{
    /**
     * @param array<int, string> $allowedBranchIds
     */
    public function canAccessBranch(string $targetBranchId, bool $hasAllBranchesPermission, array $allowedBranchIds): bool
    {
        if ($hasAllBranchesPermission) {
            return true;
        }

        return in_array($targetBranchId, $allowedBranchIds, true);
    }
}
