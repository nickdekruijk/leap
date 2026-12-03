<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Dashboard;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Tests\Fixtures\ChoiceModel;
use NickDeKruijk\Leap\Tests\Fixtures\ChoiceResource;
use NickDeKruijk\Leap\Tests\Fixtures\FilterAuthor;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * The editor stored whatever the browser sent for a choice: "test" in a select of views,
 * a title in the integer parent column of a page. $data is a public property, so the
 * server has to check a choice is one of the choices. A value the record already holds
 * stays allowed, the parent of a treeview row is not written from the form at all (it
 * has no field there), and a section's _view comes from its definition.
 */
class EditorChoiceValidationTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('leap.default_modules', [
            Dashboard::class,
            ChoiceResource::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('filter_authors', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('choice_models', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('view')->nullable();
            $table->unsignedBigInteger('author_id')->nullable();
            $table->unsignedBigInteger('parent')->nullable();
            $table->json('sections')->nullable();
            $table->integer('sort')->default(0);
        });

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
        Leap::context()->setModule(ChoiceResource::class)->setPermissions([
            ChoiceResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        ]);
    }

    public function test_a_select_refuses_a_value_it_does_not_offer(): void
    {
        $page = ChoiceModel::create(['title' => 'Over ons', 'view' => 'page']);

        Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->set('data.view', 'test')
            ->call('save')
            ->assertHasErrors('data.view');

        $this->assertSame('page', $page->fresh()->view);
    }

    public function test_a_select_still_saves_a_value_it_offers(): void
    {
        $page = ChoiceModel::create(['title' => 'Over ons', 'view' => 'page']);

        Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->set('data.view', 'home')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('home', $page->fresh()->view);
    }

    public function test_a_value_the_record_already_holds_keeps_saving(): void
    {
        // A view since dropped from values(): the record has to stay saveable.
        $page = ChoiceModel::create(['title' => 'Over ons', 'view' => 'legacy']);

        Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->set('data.title', 'Over ons en meer')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Over ons en meer', $page->fresh()->title);
        $this->assertSame('legacy', $page->fresh()->view);
    }

    public function test_a_foreign_key_refuses_an_id_that_does_not_exist(): void
    {
        $author = FilterAuthor::create(['name' => 'Anna']);
        $page = ChoiceModel::create(['title' => 'Over ons']);

        Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->set('data.author_id', 999)
            ->call('save')
            ->assertHasErrors('data.author_id');

        Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->set('data.author_id', $author->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($author->id, (int) $page->fresh()->author_id);
    }

    public function test_the_parent_of_a_treeview_row_is_not_written_from_the_form(): void
    {
        $portal = ChoiceModel::create(['title' => 'Portaal']);
        $page = ChoiceModel::create(['title' => 'Over ons', 'parent' => $portal->id]);

        Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->set('data.parent', 'Portaal')
            ->set('data.title', 'Over ons en meer')
            ->call('save');

        Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->set('data.parent', $page->id)
            ->call('save');

        $this->assertSame($portal->id, (int) $page->fresh()->parent);
        $this->assertSame('Over ons en meer', $page->fresh()->title);
    }

    public function test_a_copy_of_a_subpage_stays_under_the_same_parent(): void
    {
        $portal = ChoiceModel::create(['title' => 'Portaal']);
        $page = ChoiceModel::create(['title' => 'Over ons', 'parent' => $portal->id]);

        Livewire::test(Editor::class)->call('openEditor', $page->id)->call('clone');

        $copy = ChoiceModel::where('id', '!=', $page->id)->where('id', '!=', $portal->id)->first();
        $this->assertNotNull($copy);
        $this->assertSame($portal->id, (int) $copy->parent);
    }

    public function test_a_section_view_comes_from_its_definition(): void
    {
        $page = ChoiceModel::create(['title' => 'Over ons', 'sections' => [
            ['_name' => 'text', '_view' => 'sections.text', 'body' => 'Een'],
            ['_name' => 'plain', 'body' => 'Twee'],
            ['_name' => 'gone', '_view' => 'sections.gone', 'body' => 'Drie'],
        ]]);

        Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->set('data.sections.0._view', 'leap::livewire.login')
            ->set('data.sections.1._view', 'leap::livewire.login')
            ->set('data.sections.2._view', 'leap::livewire.login')
            ->set('data.title', 'Over ons en meer')
            ->call('save');

        $sections = array_values($page->fresh()->sections);
        $this->assertSame('sections.text', $sections[0]['_view'], 'A section with a view gets the one it defines.');
        $this->assertArrayNotHasKey('_view', $sections[1], 'A section without a view gets none.');
        $this->assertSame('sections.gone', $sections[2]['_view'], 'A section whose kind was removed keeps what was stored.');
        $this->assertSame('Drie', $sections[2]['body'], 'Its content is kept.');
    }

    public function test_the_media_helpers_ignore_a_field_the_form_does_not_have(): void
    {
        $page = ChoiceModel::create(['title' => 'Over ons']);

        Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->call('unselectMedia', 'nope', 0)
            ->call('unselectFile', 'nope', 0)
            ->call('sortData', 'nope', 0, 1)
            ->call('selectBrowsedFiles', 'nope', ['x.jpg'])
            ->call('selectMediaFiles', 'nope', ['x.jpg'])
            ->call('selectMediaFiles', 'title', ['../../etc/passwd'])
            ->assertOk();
    }
}
