<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
use NickDeKruijk\Leap\Tests\Fixtures\SectionListResource;
use NickDeKruijk\Leap\Tests\Fixtures\SectionsModel;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * syncMedia() wrote every attached file with its own insert, and looked up and deleted
 * per field, so saving a record with 19 photos ran 19 inserts and a copy of a long page
 * a delete and a lookup per section. It now runs one lookup, one delete and one insert
 * for the whole save, with the same rows: only media that exist, per field in the order
 * of $data, sorted from 0, with timestamps.
 */
class EditorSyncMediaTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('leap.default_modules', [
            Dashboard::class,
            ChoiceResource::class,
            SectionListResource::class,
            // A media field in a section links to the file manager
            FileManager::class,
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
        Schema::create('sections_models', function (Blueprint $table): void {
            $table->id();
            $table->json('title')->nullable();
            $table->json('sections')->nullable();
            $table->timestamps();
        });

        Storage::fake('public');

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
        Leap::context()->setModule(ChoiceResource::class)->setPermissions([
            ChoiceResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
            SectionListResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        ]);
    }

    private function media(string $name): Media
    {
        Storage::disk('public')->put($name, 'x');

        return Media::forFile($name, 'public');
    }

    private function attach(Model $model, string $attribute, Media $media, int $sort = 0): void
    {
        Mediable::create([
            'media_id' => $media->id,
            'mediable_type' => $model::class,
            'mediable_id' => $model->getKey(),
            'mediable_attribute' => $attribute,
            'sort' => $sort,
        ]);
    }

    /**
     * How many queries of the log start with $start.
     */
    private function queries(string $start): int
    {
        return count(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $query) => str_starts_with($query, $start),
        ));
    }

    private function inserts(): int
    {
        return $this->queries('insert into "'.config('leap.table_prefix').'mediables"');
    }

    private function deletes(): int
    {
        return $this->queries('delete from "'.config('leap.table_prefix').'mediables"');
    }

    private function lookups(): int
    {
        return $this->queries('select "id" from "'.config('leap.table_prefix').'media" where "id" in');
    }

    /**
     * @return list<array{media_id: int, sort: int}>
     */
    private function rows(Model $model, string $attribute): array
    {
        return Mediable::where('mediable_type', $model::class)
            ->where('mediable_id', $model->getKey())
            ->where('mediable_attribute', $attribute)
            ->orderBy('sort')
            ->get()
            ->map(fn (Mediable $row) => ['media_id' => (int) $row->media_id, 'sort' => (int) $row->sort])
            ->all();
    }

    public function test_a_save_attaches_the_media_of_every_field_in_one_insert(): void
    {
        [$a, $b, $c, $d, $e, $f] = array_map(fn ($name) => $this->media($name.'.jpg'), ['a', 'b', 'c', 'd', 'e', 'f']);
        $page = ChoiceModel::create(['title' => 'Over ons']);
        $this->attach($page, 'image', $a);
        // A field that is not part of this save keeps its media
        $this->attach($page, 'other', $f);

        $editor = Livewire::test(Editor::class)->call('openEditor', $page->id)->instance();
        $editor->data['image'] = [$c->id, 999999, $a->id, (string) $b->id];
        $editor->data['sections.0.image'] = [$f->id, $d->id, 999998, $e->id];
        $editor->mediaUpdated = ['image' => 'image', 'sections.0.image' => 'sections.0.image'];

        DB::enableQueryLog();
        $editor->syncMedia($page);
        DB::disableQueryLog();

        $this->assertSame(1, $this->lookups());
        $this->assertSame(1, $this->deletes());
        $this->assertSame(1, $this->inserts());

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
        $this->assertSame([['media_id' => $f->id, 'sort' => 0]], $this->rows($page, 'other'));

        // The old row of "image" went: three, three and the untouched one
        $this->assertSame(7, Mediable::where('mediable_id', $page->id)->count());
        $this->assertSame(0, Mediable::whereNull('created_at')->orWhereNull('updated_at')->count());
        $this->assertSame([], $editor->mediaUpdated);
    }

    public function test_an_empty_list_detaches_without_an_insert(): void
    {
        $media = $this->media('a.jpg');
        $page = ChoiceModel::create(['title' => 'Over ons']);
        $this->attach($page, 'image', $media);
        $this->attach($page, 'sections.0.image', $media);

        $editor = Livewire::test(Editor::class)->call('openEditor', $page->id)->instance();
        $editor->data['image'] = [];
        $editor->data['sections.0.image'] = [999999];
        $editor->mediaUpdated = ['image' => 'image', 'sections.0.image' => 'sections.0.image'];

        DB::enableQueryLog();
        $editor->syncMedia($page);
        DB::disableQueryLog();

        $this->assertSame(1, $this->deletes());
        $this->assertSame(0, $this->inserts());
        $this->assertSame(0, Mediable::where('mediable_id', $page->id)->count());
    }

    public function test_nothing_flagged_runs_no_query(): void
    {
        $page = ChoiceModel::create(['title' => 'Over ons']);
        $editor = Livewire::test(Editor::class)->call('openEditor', $page->id)->instance();

        DB::enableQueryLog();
        $editor->syncMedia($page);
        DB::disableQueryLog();

        $this->assertSame([], DB::getQueryLog());
    }

    /**
     * A copy flags every media field of every section, so this is where the queries per
     * field added up.
     */
    public function test_a_copy_attaches_the_media_of_all_its_sections_in_one_insert(): void
    {
        Leap::context()->setModule(SectionListResource::class);

        [$a, $b, $c, $d] = array_map(fn ($name) => $this->media($name.'.jpg'), ['a', 'b', 'c', 'd']);
        $page = SectionsModel::create([
            'title' => 'Over ons',
            'sections' => [
                ['_name' => 'image', 'caption' => 'Een'],
                ['_name' => 'text', 'body' => 'Tekst'],
                ['_name' => 'image', 'caption' => 'Twee'],
                ['_name' => 'image', 'caption' => 'Drie'],
            ],
        ]);
        $this->attach($page, 'sections.0.image', $b, 0);
        $this->attach($page, 'sections.0.image', $a, 1);
        $this->attach($page, 'sections.2.image', $c, 0);
        $this->attach($page, 'sections.3.image', $d, 0);
        $this->attach($page, 'sections.3.image', $a, 1);

        $editor = Livewire::test(Editor::class)->call('openEditor', $page->id);

        DB::enableQueryLog();
        $editor->call('clone');
        DB::disableQueryLog();

        $this->assertSame(1, $this->lookups());
        $this->assertSame(1, $this->deletes());
        $this->assertSame(1, $this->inserts());

        $copy = SectionsModel::whereKeyNot($page->id)->sole();
        $this->assertSame([['media_id' => $b->id, 'sort' => 0], ['media_id' => $a->id, 'sort' => 1]], $this->rows($copy, 'sections.0.image'));
        $this->assertSame([['media_id' => $c->id, 'sort' => 0]], $this->rows($copy, 'sections.2.image'));
        $this->assertSame([['media_id' => $d->id, 'sort' => 0], ['media_id' => $a->id, 'sort' => 1]], $this->rows($copy, 'sections.3.image'));

        // The original keeps its own
        $this->assertSame(5, Mediable::where('mediable_type', SectionsModel::class)->where('mediable_id', $page->id)->count());
    }
}
