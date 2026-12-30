<?php

namespace App\Services;

use App\Models\ContributionRequest;
use App\Models\FamilyTree;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who may open an account family tree page and which of its people they see.
 * The page and the per-person detail endpoint share these rules so a profile
 * never shows more than the tree it was opened from.
 */
class FamilyTreeViewerAccess
{
    public function canView(User $user, FamilyTree $familyTree): bool
    {
        return $user->can('view', $familyTree) || $this->approvedTreeMatchesUserMarga($familyTree, $user);
    }

    /**
     * Margas whose people the viewer sees, or null for every marga (staff and
     * contributors; contributors are narrowed by ContributorPersonScope).
     *
     * @return Collection<int, int>|null
     */
    public function margaScope(User $user): ?Collection
    {
        if ($user->isStaff() || $user->isContributor()) {
            return null;
        }

        return $user->accessibleMargaIds()
            ->merge($user->approvedMargaAccessIds())
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /**
     * Keep the rows this viewer may see. A row whose father is hidden becomes
     * a root, as rowsForFamilyTree() does for a father outside the marga scope.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public function visibleRows(User $user, array $rows): array
    {
        $scope = $this->margaScope($user);

        if ($scope !== null) {
            $visible = Person::query()
                ->whereIn('id', array_column($rows, 'id'))
                ->whereIn('marga_id', $scope)
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->flip();
            $rows = array_values(array_filter($rows, fn (array $row) => $visible->has($row['id'])));
            $rows = array_map(fn (array $row) => $row['parentId'] !== null && ! $visible->has($row['parentId'])
                ? array_replace($row, ['parentId' => null])
                : $row, $rows);
        }

        // Contributors see the people in their marga trees, including a managed
        // marga's identity person and descendants that carry the parent marga.
        if ($user->isContributor()) {
            $managedIds = array_flip(app(ContributorPersonScope::class)->managedIds(
                $user,
                Person::query()->whereIn('id', array_column($rows, 'id'))->get(['id', 'father_id', 'marga_id']),
            ));
            $rows = array_values(array_filter($rows, fn (array $row) => isset($managedIds[(int) $row['id']])));
        }

        return $rows;
    }

    private function approvedTreeMatchesUserMarga(FamilyTree $familyTree, User $user): bool
    {
        $accessibleMargaIds = $user->isContributor()
            ? $user->accessibleMargaIds()
            : $user->approvedMargaAccessIds();

        if ($accessibleMargaIds->isNotEmpty()
            && $familyTree->user()->whereIn('role', ['admin', 'subadmin'])->exists()
            && $familyTree->nodes()
                ->whereHas('person', fn ($query) => $query->whereIn('marga_id', $accessibleMargaIds))
                ->exists()) {
            return true;
        }

        $margaId = $familyTree->rootPerson()->value('marga_id');

        return $margaId !== null
            && ($user->isStaff() || $user->isContributor() || $user->approvedMargaAccessIds()->contains($margaId))
            && $familyTree->contributionRequests()
                ->where('status', ContributionRequest::STATUS_APPROVED)
                ->when(
                    ! $user->isStaff() && ! $user->isContributor(),
                    fn ($query) => $query->whereHas('matchedFather', fn ($father) => $father
                        ->whereIn('marga_id', $user->approvedMargaAccessIds())),
                )
                ->when(
                    $user->isContributor(),
                    fn ($query) => $query->whereHas('matchedFather', fn ($father) => $father
                        ->where('marga_id', $user->marga_id)),
                )
                ->exists()
            && $familyTree->nodes()
                ->whereHas('person', fn ($query) => $query->where('marga_id', $margaId))
                ->exists();
    }
}
