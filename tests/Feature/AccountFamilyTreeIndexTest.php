<?php

use App\Models\FamilyTree;
use App\Models\FamilyTreeNode;
use App\Models\Person;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('admins can open the account family tree directory', function () {
    $admin = User::factory()->asAdmin()->create();
    $root = Person::factory()->create(['name' => 'Ompu Silaban']);
    $tree = FamilyTree::create([
        'user_id' => $admin->id,
        'root_person_id' => $root->id,
        'name' => 'Keluarga Jaya Silaban',
    ]);

    $this->actingAs($admin)
        ->get(route('family-trees.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('family-trees/index')
            ->has('shareableAccounts')
            ->has('pendingTreeShares')
            ->has('familyTrees', 1)
            ->where('familyTrees.0.id', $tree->id)
            ->where('familyTrees.0.name', 'Keluarga Jaya Silaban'));
});

test('the directory is limited to admins', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('family-trees.index'))
        ->assertForbidden();

    $this->actingAs(User::factory()->asSubAdmin()->create())
        ->get(route('family-trees.index'))
        ->assertForbidden();

    auth()->forgetGuards();

    $this->get(route('family-trees.index'))->assertRedirect(route('login'));
});

test('the directory names each tree after the top ancestor above its root', function () {
    $admin = User::factory()->asAdmin()->create();
    $ancestor = Person::factory()->create(['name' => 'Ompu Tertua', 'gender' => 'L']);
    $root = Person::factory()->create(['name' => 'Akar Pilihan', 'gender' => 'L', 'father_id' => $ancestor->id]);
    $child = Person::factory()->create(['name' => 'Anak', 'gender' => 'L', 'father_id' => $root->id]);
    $tree = FamilyTree::create(['user_id' => $admin->id, 'root_person_id' => $root->id, 'name' => 'Pohon']);
    $ancestorNode = FamilyTreeNode::create(['family_tree_id' => $tree->id, 'person_id' => $ancestor->id, 'chain' => '1']);
    $rootNode = FamilyTreeNode::create(['family_tree_id' => $tree->id, 'person_id' => $root->id, 'father_node_id' => $ancestorNode->id, 'birth_order' => 1, 'chain' => '1-1']);
    FamilyTreeNode::create(['family_tree_id' => $tree->id, 'person_id' => $child->id, 'father_node_id' => $rootNode->id, 'birth_order' => 1, 'chain' => '1-1-1']);
    $other = FamilyTree::create(['user_id' => $admin->id, 'root_person_id' => $child->id, 'name' => 'Pohon Tanpa Node']);

    $this->actingAs($admin)
        ->get(route('family-trees.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('familyTrees', 2)
            ->where('familyTrees', function ($trees) use ($tree, $other, $child) {
                $byId = collect($trees)->keyBy('id');

                return $byId[$tree->id]['root_name'] === 'Ompu Tertua'
                    && $byId[$tree->id]['member_person_ids'] === [$tree->root_person_id]
                    && $byId[$other->id]['root_name'] === $child->name;
            }));
});
