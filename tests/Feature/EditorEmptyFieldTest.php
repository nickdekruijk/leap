<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Dashboard;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\Fixtures\PreviewableModel;
use NickDeKruijk\Leap\Tests\Fixtures\PreviewableResource;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * An empty field that was already empty is not a change.
 *
 * The editor turns an empty input into null. For a translatable column that still holds
 * NULL, spatie/laravel-translatable stores that null as {"en":null}, which differs from
 * NULL in the database: opening a record that was seeded or imported and saving it
 * without touching anything reported the field as updated, wrote the row and moved
 * updated_at. Empty to empty is now left alone, so the database keeps what it had.
 */
class EditorEmptyFieldTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('leap.default_modules', [
            Dashboard::class,
            PreviewableResource::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('previewable_models', function (Blueprint $table): void {
            $table->id();
            $table->json('title')->nullable();
            $table->text('body')->nullable();
            $table->boolean('active')->default(true);
            $table->dateTime('published_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        $user = User::create([
            'name' => 'Test User',
            'email' => 'test'.uniqid().'@example.com',
            'password' => bcrypt('password'),
        ]);
        $user->roles()->attach(Role::find(1));
        $this->actingAs($user);

        Leap::context()->setModule(PreviewableResource::class);
        Leap::context()->setPermissions([
            PreviewableResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        ]);
    }

    /**
     * A row as a seeder or an import leaves it: columns the panel never wrote are NULL.
     */
    private function seeded(array $columns = []): int
    {
        return DB::table('previewable_models')->insertGetId($columns + [
            'title' => null,
            'body' => 'Saved body',
            'active' => true,
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => '2026-01-01 10:00:00',
        ]);
    }

    private function raw(int $id): object
    {
        return DB::table('previewable_models')->where('id', $id)->first();
    }

    public function test_saving_an_untouched_record_with_an_empty_translatable_column_changes_nothing(): void
    {
        $id = $this->seeded();

        Livewire::test(Editor::class)
            ->call('openEditor', $id)
            ->call('save')
            ->assertDispatched('toast-alert', __('leap::resource.no_changes'))
            ->assertNotDispatched('toast');

        $row = $this->raw($id);
        $this->assertNull($row->title);
        $this->assertSame('2026-01-01 10:00:00', $row->updated_at);
    }

    /**
     * An empty string is as empty as NULL: the column keeps the one it had rather than
     * being rewritten to the other.
     */
    public function test_an_empty_string_column_is_left_as_it_is(): void
    {
        $id = $this->seeded(['body' => '']);

        Livewire::test(Editor::class)
            ->call('openEditor', $id)
            ->call('save')
            ->assertDispatched('toast-alert', __('leap::resource.no_changes'));

        $row = $this->raw($id);
        $this->assertSame('', $row->body);
        $this->assertSame('2026-01-01 10:00:00', $row->updated_at);
    }

    /**
     * Only empty to empty is skipped: emptying a filled field still clears it.
     */
    public function test_emptying_a_filled_field_still_clears_it(): void
    {
        $id = $this->seeded();

        Livewire::test(Editor::class)
            ->call('openEditor', $id)
            ->set('data.body', '')
            ->call('save')
            ->assertDispatched('toast');

        $this->assertNull($this->raw($id)->body);
    }

    /**
     * A real change elsewhere in the record saves that change, and the empty column
     * beside it stays NULL instead of picking up {"en":null} along the way.
     */
    public function test_a_real_change_leaves_the_empty_column_alone(): void
    {
        $id = $this->seeded();

        Livewire::test(Editor::class)
            ->call('openEditor', $id)
            ->set('data.body', 'Rewritten')
            ->call('save');

        $row = $this->raw($id);
        $this->assertSame('Rewritten', $row->body);
        $this->assertNull($row->title);
    }

    /**
     * Filling the empty translatable column is still a change, stored as a translation.
     */
    public function test_filling_the_empty_translatable_column_stores_it(): void
    {
        $id = $this->seeded();

        Livewire::test(Editor::class)
            ->call('openEditor', $id)
            ->set('data.title', 'Over ons')
            ->call('save');

        $this->assertSame('Over ons', PreviewableModel::find($id)->title);
    }

    /**
     * A new record is not affected: an empty field is still written as NULL, so the
     * insert does not fall back to a database default the form never showed.
     */
    public function test_a_new_record_still_writes_its_empty_fields(): void
    {
        Livewire::test(Editor::class)
            ->call('openEditor', -1)
            ->set('data.title', 'Nieuw')
            ->call('save');

        $record = PreviewableModel::latest('id')->first();
        $this->assertSame('Nieuw', $record->title);
        $this->assertNull($record->body);
    }
}
