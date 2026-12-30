<?php

use App\Models\FamilyTree;
use App\Models\FamilyTreeNode;
use App\Models\Marga;
use App\Models\MargaAccessRequest;
use App\Models\Person;
use App\Models\User;
use App\Services\FamilyTreeDescendantSyncService;
use App\Services\TaromboTreeService;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{0: FamilyTree, 1: Person, 2: Person}
 */
function summaryTree(User $owner): array
{
    $root = Person::factory()->create(['name' => 'Ompu Akar', 'gender' => 'L', 'bio' => 'Riwayat akar']);
    $child = Person::factory()->create(['name' => 'Anak Akar', 'gender' => 'L', 'father_id' => $root->id]);
    $tree = FamilyTree::create([
        'user_id' => $owner->id,
        'root_person_id' => $root->id,
        'name' => 'Silsilah Akar',
        'is_primary' => true,
    ]);
    $rootNode = FamilyTreeNode::create([
        'family_tree_id' => $tree->id,
        'person_id' => $root->id,
        'chain' => '1',
    ]);
    FamilyTreeNode::create([
        'family_tree_id' => $tree->id,
        'person_id' => $child->id,
        'father_node_id' => $rootNode->id,
        'birth_order' => 1,
        'chain' => '1-1',
    ]);

    return [$tree, $root, $child];
}

test('the account tree sends light summary rows', function () {
    $owner = User::factory()->asAdmin()->create();
    [, $root, $child] = summaryTree($owner);
    User::factory()->create(['current_person_id' => $child->id]);

    $this->actingAs($owner)
        ->get(route('tarombo.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('people', 2)
            ->where('people', fn ($people) => collect($people)->every(
                fn (array $row) => $row['summary'] === true
                    && ! array_key_exists('bio', $row)
                    && ! array_key_exists('mothers', $row)
                    && ! array_key_exists('claimedAccounts', $row),
            ))
            ->where('people', function ($people) use ($root, $child) {
                $rows = collect($people)->keyBy('id');

                return $rows[(string) $root->id]['hasChildren'] === true
                    && $rows[(string) $child->id]['hasChildren'] === false
                    && $rows[(string) $child->id]['parentId'] === (string) $root->id
                    && $rows[(string) $child->id]['isClaimed'] === true
                    && $rows[(string) $root->id]['isClaimed'] === false;
            }));
});

test('summary rows match the full rows on every field the tree draws', function () {
    $owner = User::factory()->asAdmin()->create();
    [$tree] = summaryTree($owner);
    $this->actingAs($owner);
    $service = app(TaromboTreeService::class);

    $full = collect($service->rowsForFamilyTree($tree))->keyBy('id');
    $summary = collect($service->summaryRowsForFamilyTree($tree))->keyBy('id');

    expect($summary->keys()->all())->toBe($full->keys()->all());

    foreach ($summary as $id => $row) {
        foreach (['treeNodeId', 'name', 'marga', 'parentId', 'birthOrder', 'chain', 'pending', 'gender', 'canEdit'] as $field) {
            expect($row[$field])->toBe($full[$id][$field]);
        }

        expect($row['hasChildren'])->toBe($full[$id]['childrenNames'] !== []);
    }
});

test('the profile detail endpoint returns the full row of one person', function () {
    $owner = User::factory()->asAdmin()->create();
    [$tree, $root, $child] = summaryTree($owner);

    $this->actingAs($owner)
        ->getJson(route('tarombo.family-trees.people.show', [$tree, $root]))
        ->assertOk()
        ->assertJsonPath('person.id', (string) $root->id)
        ->assertJsonPath('person.bio', 'Riwayat akar')
        ->assertJsonCount(1, 'person.childrenNames');

    $this->actingAs($owner)
        ->getJson(route('tarombo.family-trees.people.show', [$tree, $child]))
        ->assertOk()
        ->assertJsonPath('person.parentId', (string) $root->id)
        ->assertJsonPath('person.fatherName', $root->name);
});

test('the profile detail endpoint refuses other accounts and people outside the tree', function () {
    $owner = User::factory()->create(['role' => 'user']);
    [$tree, $root] = summaryTree($owner);
    $outsider = Person::factory()->create();

    $this->actingAs(User::factory()->create(['role' => 'user']))
        ->getJson(route('tarombo.family-trees.people.show', [$tree, $root]))
        ->assertForbidden();

    $this->actingAs($owner)
        ->getJson(route('tarombo.family-trees.people.show', [$tree, $outsider]))
        ->assertNotFound();
});

test('cached summary rows refresh as soon as the tree data changes', function () {
    $owner = User::factory()->asAdmin()->create();
    [$tree, $root, $child] = summaryTree($owner);
    $this->actingAs($owner);
    $service = app(TaromboTreeService::class);
    $name = fn (array $rows, Person $person) => collect($rows)->firstWhere('id', (string) $person->id)['name'] ?? null;

    expect($name($service->cachedSummaryRowsForFamilyTree($tree), $root))->toBe('Ompu Akar');

    // A bulk query skips model events; the cache must still notice it.
    $this->travel(1)->seconds();
    Person::query()->whereKey($root->id)->update(['name' => 'Ompu Baru']);

    expect($name($service->cachedSummaryRowsForFamilyTree($tree), $root))->toBe('Ompu Baru');

    // Removing a node from the tree drops the person on the next read.
    FamilyTreeNode::query()->where('person_id', $child->id)->delete();

    expect($name($service->cachedSummaryRowsForFamilyTree($tree->fresh()), $child))->toBeNull();
});

/**
 * The summary cache key of a tree: equal values mean the cached rows are reused.
 */
function summaryFingerprintOf(FamilyTree $tree): string
{
    return (fn () => $this->summaryFingerprint($tree))->call(app(TaromboTreeService::class));
}

test('a descendant synced into the tree without model events shows at once', function () {
    $owner = User::factory()->asAdmin()->create();
    [$tree, , $child] = summaryTree($owner);
    $this->actingAs($owner);
    $service = app(TaromboTreeService::class);

    expect($service->cachedSummaryRowsForFamilyTree($tree))->toHaveCount(2);

    // The descendant sync inserts nodes with insertOrIgnore, which fires no event.
    $grandchild = Person::factory()->create(['name' => 'Cucu Akar', 'gender' => 'L', 'father_id' => $child->id, 'birth_order' => 1]);
    app(FamilyTreeDescendantSyncService::class)->syncTreesForPerson($grandchild);

    expect(collect($service->cachedSummaryRowsForFamilyTree($tree->fresh()))->pluck('name'))
        ->toContain('Cucu Akar');
});

test('a wife linked to a tree member shows at once', function () {
    $owner = User::factory()->asAdmin()->create();
    [$tree, $root] = summaryTree($owner);
    $this->actingAs($owner);
    $service = app(TaromboTreeService::class);
    $spouses = fn () => collect(collect($service->cachedSummaryRowsForFamilyTree($tree))
        ->firstWhere('id', (string) $root->id)['spouses'])->pluck('name')->all();

    expect($spouses())->toBe([]);

    $wife = Person::factory()->create(['name' => 'Boru Istri', 'gender' => 'P']);
    $root->wives()->attach($wife->id, ['position' => 1]);

    expect($spouses())->toBe(['Boru Istri']);

    // The wife is not a node of the tree, yet renaming her still refreshes it.
    $this->travel(1)->seconds();
    Person::query()->whereKey($wife->id)->update(['name' => 'Boru Istri Baru']);

    expect($spouses())->toBe(['Boru Istri Baru']);
});

test('a tree member bulk-updated by a contribution refreshes the tree', function () {
    $owner = User::factory()->asAdmin()->create();
    [$tree, , $child] = summaryTree($owner);
    $before = summaryFingerprintOf($tree);

    $this->travel(1)->seconds();
    Person::query()->whereIn('id', [$child->id])->update(['pending_father' => true]);

    expect(summaryFingerprintOf($tree))->not->toBe($before);
});

test('an edit outside the tree keeps its cached rows', function () {
    $owner = User::factory()->asAdmin()->create();
    [$tree] = summaryTree($owner);
    [$otherTree, $otherRoot] = summaryTree($owner);
    // Reuse a marga: a new marga row changes every tree's key on purpose.
    $marga = ['marga_id' => $otherRoot->marga_id];
    $outsider = Person::factory()->create(['name' => 'Orang Lain', ...$marga]);
    $before = summaryFingerprintOf($tree);

    $this->travel(1)->seconds();
    Person::query()->whereKey($outsider->id)->update(['name' => 'Orang Lain Baru']);
    $otherRoot->update(['name' => 'Akar Pohon Lain']);
    $otherRoot->wives()->attach(Person::factory()->create(['gender' => 'P', ...$marga])->id, ['position' => 1]);
    Person::factory()->create(['father_id' => $otherRoot->id, ...$marga]);
    FamilyTreeNode::create(['family_tree_id' => $otherTree->id, 'person_id' => $outsider->id, 'chain' => '2']);

    expect(summaryFingerprintOf($tree))->toBe($before);
});

test('the family tree page draws light rows that load their detail from the tree', function () {
    $owner = User::factory()->asAdmin()->create();
    [$tree, $root] = summaryTree($owner);

    $this->actingAs($owner)
        ->get(route('family-trees.show', $tree))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('people/silsilah')
            ->has('people', 2)
            ->where('people', fn ($people) => collect($people)->every(
                fn (array $row) => $row['summary'] === true
                    && $row['detailTreeId'] === $tree->id
                    && ! array_key_exists('bio', $row),
            )));

    $this->actingAs($owner)
        ->getJson(route('tarombo.family-trees.people.show', [$tree, $root]))
        ->assertOk()
        ->assertJsonPath('person.bio', 'Riwayat akar');
});

test('a marga viewer sees only their margas in the tree and in its profiles', function () {
    $owner = User::factory()->asAdmin()->create();
    $shown = Marga::factory()->create();
    $hidden = Marga::factory()->create();
    $root = Person::factory()->create(['name' => 'Akar', 'gender' => 'L', 'marga_id' => $shown->id]);
    $son = Person::factory()->create(['name' => 'Anak Lain Marga', 'gender' => 'L', 'father_id' => $root->id, 'marga_id' => $hidden->id]);
    $grandson = Person::factory()->create(['name' => 'Cucu', 'gender' => 'L', 'father_id' => $son->id, 'marga_id' => $shown->id]);
    $tree = FamilyTree::create(['user_id' => $owner->id, 'root_person_id' => $root->id, 'name' => 'Pohon Admin']);
    $rootNode = FamilyTreeNode::create(['family_tree_id' => $tree->id, 'person_id' => $root->id, 'chain' => '1']);
    $sonNode = FamilyTreeNode::create(['family_tree_id' => $tree->id, 'person_id' => $son->id, 'father_node_id' => $rootNode->id, 'birth_order' => 1, 'chain' => '1-1']);
    FamilyTreeNode::create(['family_tree_id' => $tree->id, 'person_id' => $grandson->id, 'father_node_id' => $sonNode->id, 'birth_order' => 1, 'chain' => '1-1-1']);

    $viewer = User::factory()->withMarga(Marga::factory()->create()->id)->create();
    MargaAccessRequest::create(['requester_id' => $viewer->id, 'marga_id' => $shown->id, 'status' => MargaAccessRequest::STATUS_APPROVED]);

    $this->actingAs($viewer)
        ->get(route('family-trees.show', $tree))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('people', function ($people) use ($root, $grandson) {
                $rows = collect($people)->keyBy('id');

                // The hidden father leaves his son as a root, as before.
                return $rows->keys()->map(fn ($id) => (int) $id)->sort()->values()->all() === collect([$root->id, $grandson->id])->sort()->values()->all()
                    && $rows[$grandson->id]['parentId'] === null;
            }));

    $this->actingAs($viewer)
        ->getJson(route('tarombo.family-trees.people.show', [$tree, $grandson]))
        ->assertOk()
        ->assertJsonPath('person.name', 'Cucu');

    $this->actingAs($viewer)
        ->getJson(route('tarombo.family-trees.people.show', [$tree, $son]))
        ->assertNotFound();

    $this->actingAs(User::factory()->withMarga($hidden->id)->create())
        ->getJson(route('tarombo.family-trees.people.show', [$tree, $root]))
        ->assertForbidden();
});

test('an alternative version loads as light rows that know their own tree', function () {
    $owner = User::factory()->asAdmin()->create();
    [$source, $root] = summaryTree($owner);
    $alternative = FamilyTree::create(['user_id' => $owner->id, 'root_person_id' => $root->id, 'based_on_id' => $source->id, 'name' => 'Versi Lain']);

    $this->actingAs($owner)
        ->getJson(route('tarombo.alternative-trees.show', $alternative))
        ->assertOk()
        ->assertJsonCount(2, 'people')
        ->assertJsonPath('people.0.summary', true)
        ->assertJsonPath('people.0.detailTreeId', $alternative->id)
        ->assertJsonMissingPath('people.0.bio');
});
