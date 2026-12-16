<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Dashboard;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Models\Media;
use NickDeKruijk\Leap\Models\Mediable;
use NickDeKruijk\Leap\Tests\Fixtures\ChoiceModel;
use NickDeKruijk\Leap\Tests\Fixtures\ChoiceResource;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * syncMedia() wrote every attached file with its own insert, so saving a record with 19
 * photos ran 19 queries. It now writes one insert per attribute, with the same rows: only
 * media that exist, in the order of $data, sorted from 0, with timestamps.
 */
class EditorSyncMediaTest extends TestCase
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

        Storage::fake('public');

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
        Leap::context()->setModule(ChoiceResource::class)->setPermissions([
            ChoiceResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        ]);
    }

    private function media(string $name): Media
    {
        Storage::disk('public')->put($name, 'x');

        return Media::forFile($name, 'public');
    }

    /**
     * @return list<string>
     */
    private function mediableInserts(): array
    {
        $table = config('leap.table_prefix').'mediables';

        return array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $query) => str_starts_with(strtolower($query), 'insert into "'.$table.'"'),
        ));
    }

    /**
     * @return list<array{media_id: int, sort: int}>
     */
    private function rows(ChoiceModel $page, string $attribute): array
    {
        return Mediable::where('mediable_type', ChoiceModel::class)
            ->where('mediable_id', $page->id)
            ->where('mediable_attribute', $attribute)
            ->orderBy('sort')
            ->get()
            ->map(fn (Mediable $row) => ['media_id' => (int) $row->media_id, 'sort' => (int) $row->sort])
            ->all();
    }

    public function test_media_are_attached_with_one_insert_per_attribute(): void
    {
        [$a, $b, $c, $d, $e, $f] = array_map(fn ($name) => $this->media($name.'.jpg'), ['a', 'b', 'c', 'd', 'e', 'f']);
        $page = ChoiceModel::create(['title' => 'Over ons']);
        Mediable::create([
            'media_id' => $a->id,
            'mediable_type' => ChoiceModel::class,
            'mediable_id' => $page->id,
            'mediable_attribute' => 'image',
            'sort' => 0,
        ]);

        $editor = Livewire::test(Editor::class)->call('openEditor', $page->id)->instance();
        $editor->data['image'] = [$c->id, 999999, $a->id, (string) $b->id];
        $editor->data['sections.0.image'] = [$f->id, $d->id, 999998, $e->id];
        $editor->mediaUpdated = ['image' => 'image', 'sections.0.image' => 'sections.0.image'];

        DB::enableQueryLog();
        $editor->syncMedia($page);
        DB::disableQueryLog();

        $this->assertCount(2, $this->mediableInserts());

        $this->assertSame([
            ['media_id' => $c->id, 'sort' => 0],
            ['media_id' => $a->id, 'sort' => 1],
            ['media_id' => $b->id, 'sort' => 2],
        ], $this->rows($page, 'image'));
        $this->assertSame([
            ['media_id' => $f->id, 'sort' => 0],
            ['media_id' => $d->id, 'sort' => 1],
            ['media_id' => $e->id, 'sort' => 2],
        ], $this->rows($page, 'sections.0.image'));

        // The old row went: six rows, not seven
        $this->assertSame(6, Mediable::where('mediable_id', $page->id)->count());
        $this->assertSame(0, Mediable::whereNull('created_at')->orWhereNull('updated_at')->count());
        $this->assertSame([], $editor->mediaUpdated);
    }

    public function test_an_empty_list_detaches_without_an_insert(): void
    {
        $media = $this->media('a.jpg');
        $page = ChoiceModel::create(['title' => 'Over ons']);
        foreach (['image', 'sections.0.image'] as $attribute) {
            Mediable::create([
                'media_id' => $media->id,
                'mediable_type' => ChoiceModel::class,
                'mediable_id' => $page->id,
                'mediable_attribute' => $attribute,
                'sort' => 0,
            ]);
        }

        $editor = Livewire::test(Editor::class)->call('openEditor', $page->id)->instance();
        $editor->data['image'] = [];
        $editor->data['sections.0.image'] = [999999];
        $editor->mediaUpdated = ['image' => 'image', 'sections.0.image' => 'sections.0.image'];

        DB::enableQueryLog();
        $editor->syncMedia($page);
        DB::disableQueryLog();

        $this->assertSame([], $this->mediableInserts());
        $this->assertSame(0, Mediable::where('mediable_id', $page->id)->count());
    }
}
