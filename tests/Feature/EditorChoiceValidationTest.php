<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Dashboard;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Livewire\FileManager;
use NickDeKruijk\Leap\Models\Media;
use NickDeKruijk\Leap\Models\Mediable;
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
            FileManager::class => ['read' => true],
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

    /**
     * A section that was taken away leaves its key free, and the next section added in a
     * later request gets it. The stored _view under that key belongs to the section that
     * is gone.
     */
    public function test_a_new_section_on_a_freed_key_does_not_inherit_its_view(): void
    {
        $page = ChoiceModel::create(['title' => 'Over ons', 'sections' => [
            ['_name' => 'text', '_view' => 'sections.text', 'body' => 'Een', '_sort' => 0],
            ['_name' => 'gone', '_view' => 'sections.gone', 'body' => 'Twee', '_sort' => 1],
        ]]);

        $editor = Livewire::test(Editor::class)->call('openEditor', $page->id)
            ->call('removeSection', 'sections', '1');
        $editor->call('insertSection', 'sections', 'plain');
        $this->assertArrayHasKey(1, $editor->get('data.sections'), 'The new section took the freed key.');
        $editor->call('save');

        $sections = $page->fresh()->sections;
        $this->assertSame('plain', $sections[1]['_name']);
        $this->assertArrayNotHasKey('_view', $sections[1]);
    }

    public function test_a_copy_keeps_the_stored_view_of_a_section_without_one(): void
    {
        $page = ChoiceModel::create(['title' => 'Over ons', 'sections' => [
            ['_name' => 'gone', '_view' => 'sections.gone', 'body' => 'Een'],
        ]]);

        Livewire::test(Editor::class)->call('openEditor', $page->id)->call('clone');

        $copy = ChoiceModel::where('id', '!=', $page->id)->first();
        $this->assertSame('sections.gone', array_values($copy->sections)[0]['_view']);
    }

    /**
     * A media field of a section lives in $data under {field}.{index}.{name}, where the
     * choice rules do not reach. syncMedia() attaches only media that exist.
     */
    public function test_only_existing_media_are_attached(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('photo.jpg', 'x');
        $media = Media::forFile('photo.jpg', 'public');
        $page = ChoiceModel::create(['title' => 'Over ons']);

        $editor = Livewire::test(Editor::class)->call('openEditor', $page->id)->instance();
        $editor->data['sections.0.image'] = [999999, $media->id, ['x']];
        $editor->mediaUpdated = ['sections.0.image' => 'sections.0.image'];
        $editor->syncMedia($page);

        $this->assertSame([$media->id], Mediable::where('mediable_attribute', 'sections.0.image')->pluck('media_id')->map(fn ($id) => (int) $id)->all());
    }
}
