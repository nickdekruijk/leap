<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Tests\Fixtures\TreeIndexModel;
use NickDeKruijk\Leap\Tests\Fixtures\TreeIndexResource;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * Dragging a row in the index calls sortableDone() from the browser. It only checked
 * read access, so a role that could only read a module could reorder it and hang its
 * pages under another parent, and nothing stopped a page from being put under itself
 * or under one of its own children, which cut that branch off from the root.
 */
class ResourceSortableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tree_index', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent')->nullable();
            $table->string('title');
            $table->integer('sort')->default(0);
        });

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
    }

    private function allow(bool $update): void
    {
        Leap::context()->setModule(TreeIndexResource::class)->setPermissions([
            TreeIndexResource::class => ['read' => true, 'create' => false, 'update' => $update, 'delete' => false],
        ]);
    }

    /**
     * @return array<string, TreeIndexModel>
     */
    private function seedTree(): array
    {
        $home = TreeIndexModel::create(['title' => 'Home', 'sort' => 0]);
        $about = TreeIndexModel::create(['title' => 'About', 'sort' => 1]);
        $team = TreeIndexModel::create(['title' => 'Team', 'parent' => $about->id, 'sort' => 0]);
        $founders = TreeIndexModel::create(['title' => 'Founders', 'parent' => $team->id, 'sort' => 0]);

        return compact('home', 'about', 'team', 'founders');
    }

    public function test_a_role_that_can_only_read_cannot_move_rows(): void
    {
        $this->allow(update: false);
        ['home' => $home, 'about' => $about] = $this->seedTree();

        Livewire::test(TreeIndexResource::class)
            ->call('sortableDone', $home->id, $about->id, 0)
            ->assertForbidden();

        $this->assertNull($about->fresh()->parent);
    }

    public function test_a_row_cannot_be_moved_under_itself(): void
    {
        $this->allow(update: true);
        ['about' => $about] = $this->seedTree();

        Livewire::test(TreeIndexResource::class)
            ->call('sortableDone', $about->id, $about->id, 0)
            ->assertOk();

        $this->assertNull($about->fresh()->parent);
    }

    public function test_a_row_cannot_be_moved_under_one_of_its_own_children(): void
    {
        $this->allow(update: true);
        ['about' => $about, 'founders' => $founders] = $this->seedTree();

        Livewire::test(TreeIndexResource::class)
            ->call('sortableDone', $founders->id, $about->id, 0)
            ->assertOk();

        $this->assertNull($about->fresh()->parent);
    }

    public function test_a_row_still_moves_under_another_parent(): void
    {
        $this->allow(update: true);
        ['home' => $home, 'team' => $team] = $this->seedTree();

        Livewire::test(TreeIndexResource::class)
            ->call('sortableDone', $home->id, $team->id, 0)
            ->assertOk();

        $this->assertSame($home->id, (int) $team->fresh()->parent);
    }
}
