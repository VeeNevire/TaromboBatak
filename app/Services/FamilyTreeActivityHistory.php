<?php

namespace App\Services;

use App\Models\FamilyTreeActivity;
use App\Models\FamilyTreeShare;
use App\Models\Person;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use stdClass;

class FamilyTreeActivityHistory
{
    private const ACCOUNT_CREATED_ACTION = 'account_created';

    private const ACCOUNT_CREATED_DESCRIPTION = 'Akun dibuat.';

    /** @return Builder<FamilyTreeActivity> */
    private function visibleActivities(User $user): Builder
    {
        return FamilyTreeActivity::query()
            ->when(! $user->isStaff(), fn ($query) => $query->where(fn ($access) => $access
                ->where('owner_id', $user->id)
                ->orWhere('actor_id', $user->id)
                ->orWhereHas('familyTree.shares', fn ($shares) => $shares
                    ->whereBelongsTo($user, 'recipient')
                    ->where('status', FamilyTreeShare::STATUS_ACCEPTED))));
    }

    /** @return Collection<int, User> */
    public function accounts(User $user): Collection
    {
        return User::query()
            ->when(! $user->isStaff(), fn ($query) => $query->where(fn ($accounts) => $accounts
                ->whereKey($user->id)
                ->orWhereIn('id', $this->visibleActivities($user)->select('actor_id'))))
            ->orderBy('name')->get(['id', 'name']);
    }

    /**
     * Account creation comes from the original timestamp, so existing accounts
     * have a starting point without inventing missing historical activity.
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginate(User $user, array $filters): LengthAwarePaginator
    {
        $search = trim($filters['search'] ?? '');
        $pattern = '%'.$search.'%';
        $date = ! empty($filters['date'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', $filters['date'], 'Asia/Jakarta')
            : null;
        $actorsNamed = fn () => User::query()->select('id')->where('name', 'like', $pattern);

        // Each source is filtered, counted and ordered on its own table so the
        // database can use its indexes. Wrapping a union in a subquery copied
        // every activity into a temporary table twice per page (count, sort).
        $treeLogs = $this->visibleActivities($user)
            ->when(! empty($filters['account_id']), fn ($query) => $query->where('actor_id', $filters['account_id']))
            ->when($search !== '', fn ($query) => $query->where(fn ($matches) => $matches
                ->where('tree_name', 'like', $pattern)
                ->orWhere('member_name', 'like', $pattern)
                ->orWhere('father_name', 'like', $pattern)
                ->orWhere('description', 'like', $pattern)
                ->orWhere('action', 'like', $pattern)
                ->orWhereIn('actor_id', $actorsNamed())));
        $accounts = User::query()
            ->when(! $user->isStaff(), fn ($query) => $query->whereKey($user->id))
            ->when(! empty($filters['account_id']), fn ($query) => $query->whereKey($filters['account_id']))
            ->when($search !== '', fn ($query) => $query->where(fn ($matches) => $matches
                ->whereRaw('? like ?', [self::ACCOUNT_CREATED_DESCRIPTION, $pattern])
                ->orWhereRaw('? like ?', [self::ACCOUNT_CREATED_ACTION, $pattern])
                ->orWhereIn('id', $actorsNamed())));

        if ($date !== null) {
            foreach ([$treeLogs, $accounts] as $query) {
                $query->where('created_at', '>=', $date->utc())
                    ->where('created_at', '<', $date->addDay()->utc());
            }
        }

        $direction = ($filters['order'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';
        $perPage = 25;
        $currentPage = Paginator::resolveCurrentPage();
        // Enough rows of each source to fill this page after merging them.
        $take = $currentPage * $perPage;
        $total = (clone $treeLogs)->count() + (clone $accounts)->count();

        $entries = $treeLogs
            ->orderBy('created_at', $direction)->orderBy('id', $direction)->limit($take)
            ->toBase()
            ->get(['id', 'actor_id', 'family_tree_id', 'tree_name', 'member_name', 'father_name', 'action', 'description', 'created_at'])
            ->map(fn (stdClass $row) => (object) [...(array) $row, 'source' => 'tree'])
            ->concat($accounts
                ->orderBy('created_at', $direction)->orderBy('id', $direction)->limit($take)
                ->toBase()
                ->get(['id', 'created_at'])
                ->map(fn (stdClass $row) => (object) [
                    'id' => $row->id,
                    'actor_id' => $row->id,
                    'family_tree_id' => null,
                    'tree_name' => null,
                    'member_name' => null,
                    'father_name' => null,
                    'action' => self::ACCOUNT_CREATED_ACTION,
                    'description' => self::ACCOUNT_CREATED_DESCRIPTION,
                    'created_at' => $row->created_at,
                    'source' => 'account',
                ]))
            // Same order as before: time, then source, then id.
            ->sort(function (stdClass $a, stdClass $b) use ($direction): int {
                $byTime = strcmp((string) $a->created_at, (string) $b->created_at) * ($direction === 'asc' ? 1 : -1);

                return $byTime ?: (strcmp($a->source, $b->source) ?: ($a->id <=> $b->id) * ($direction === 'asc' ? 1 : -1));
            })
            ->slice(($currentPage - 1) * $perPage, $perPage)
            ->values();

        $page = (new LengthAwarePaginator($entries, $total, $perPage, $currentPage, [
            'path' => Paginator::resolveCurrentPath(),
        ]))->withQueryString();
        $rows = collect($page->items());
        $actors = User::query()->whereIn('id', $rows->pluck('actor_id')->filter())->pluck('name', 'id');
        $legacyFathers = $this->legacyFatherNames($rows);

        return $page->through(fn ($activity) => [
            'id' => $activity->source.'-'.$activity->id,
            'tree_name' => $activity->tree_name,
            'father_name' => $activity->father_name
                ?? $legacyFathers->get($activity->family_tree_id.'|'.$activity->member_name),
            'member_name' => $activity->member_name,
            'action' => $activity->action,
            'description' => $activity->description,
            'actor' => $actors->get($activity->actor_id, 'Sistem'),
            'created_at' => $activity->created_at
                ? CarbonImmutable::parse($activity->created_at, 'UTC')->setTimezone('Asia/Jakarta')->translatedFormat('d M Y, H:i').' WIB'
                : null,
        ]);
    }

    /**
     * Logs written before father_name existed only know the member's name.
     * Recover the father from the member with that name in the same tree,
     * skipping names that are ambiguous inside the tree.
     *
     * @param  Collection<int, stdClass>  $rows
     * @return Collection<string, string>
     */
    private function legacyFatherNames(Collection $rows): Collection
    {
        $missing = $rows->filter(fn ($row) => $row->father_name === null && $row->family_tree_id && $row->member_name);

        if ($missing->isEmpty()) {
            return collect();
        }

        return Person::query()
            ->join('family_tree_person', 'family_tree_person.person_id', '=', 'people.id')
            ->whereIn('family_tree_person.family_tree_id', $missing->pluck('family_tree_id')->unique())
            ->whereIn('people.name', $missing->pluck('member_name')->unique())
            ->with('father:id,name')
            ->get(['people.id', 'people.name', 'people.father_id', 'people.pending_father', 'family_tree_person.family_tree_id'])
            ->groupBy(fn (Person $person) => $person->family_tree_id.'|'.$person->name)
            ->filter(fn (Collection $matches) => $matches->count() === 1)
            ->map(fn (Collection $matches) => $matches->first()->pending_father ? null : $matches->first()->father?->name)
            ->filter();
    }
}
