<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NickDeKruijk\Leap\Tests\Fixtures\SectionsModel;
use NickDeKruijk\Leap\Tests\TestCase;

class HasSectionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('sections_models', function (Blueprint $table): void {
            $table->id();
            $table->json('sections')->nullable();
            $table->timestamps();
        });
    }

    /**
     * The editor writes a translation set for every locale whatever the site's config,
     * and the seeders do the same.
     */
    private function model(array $sections): SectionsModel
    {
        return SectionsModel::create(['sections' => $sections]);
    }

    public function test_it_resolves_a_per_locale_field_to_the_current_locale(): void
    {
        config(['leap.locales' => ['nl' => 'Nederlands', 'en' => 'English']]);
        app()->setLocale('en');

        $model = $this->model([
            ['_name' => 'text', '_sort' => 1, 'body' => ['nl' => 'Hallo', 'en' => 'Hello']],
        ]);

        $this->assertSame('Hello', $model->sections()->first()['body']);
    }

    /**
     * The regression behind leap-template 0.10.4: a monolingual site (leap.locales null)
     * used to skip the collapsing entirely, so the raw ['nl' => …, 'en' => …] array
     * reached the view and blew up on htmlspecialchars().
     */
    public function test_it_resolves_a_per_locale_field_on_a_monolingual_site(): void
    {
        config(['leap.locales' => null]);
        app()->setLocale('nl');

        $model = $this->model([
            ['_name' => 'text', '_sort' => 1, 'body' => ['nl' => 'Hallo', 'en' => 'Hello']],
        ]);

        $this->assertSame('Hallo', $model->sections()->first()['body']);
    }

    public function test_it_falls_back_to_the_first_translation_when_the_locale_is_missing(): void
    {
        config(['leap.locales' => ['nl' => 'Nederlands', 'en' => 'English']]);
        app()->setLocale('en');

        $model = $this->model([
            ['_name' => 'text', '_sort' => 1, 'body' => ['nl' => 'Alleen Nederlands']],
        ]);

        $this->assertSame('Alleen Nederlands', $model->sections()->first()['body']);
    }

    /**
     * Dropping a language from leap.locales does not un-translate what is already stored.
     * Requiring every key to be a configured locale made such a value miss the test, so the
     * raw array reached the view and htmlspecialchars() refused it — a 500 on every page,
     * because sections feed the navigation too.
     */
    public function test_it_resolves_a_per_locale_field_that_still_holds_a_dropped_locale(): void
    {
        config(['leap.locales' => ['en' => 'English']]);
        app()->setLocale('en');

        $body = $this->model([
            ['_name' => 'text', '_sort' => 1, 'body' => ['en' => 'Hello', 'nl' => 'Hallo']],
        ])->sections()->first()['body'];

        $this->assertIsString($body);
        $this->assertSame('Hello', $body);
    }

    /**
     * The lower bound of that leniency: at least one key has to be a configured locale.
     * Without it there is nothing separating a translation set from a data array whose keys
     * happen to be two or three lowercase letters (['id' => …, 'url' => …]), so a value
     * holding only dropped locales is left as it is rather than guessed at.
     */
    public function test_it_leaves_a_field_alone_when_no_key_is_a_configured_locale(): void
    {
        config(['leap.locales' => ['en' => 'English']]);
        app()->setLocale('en');

        $body = $this->model([
            ['_name' => 'text', '_sort' => 1, 'body' => ['nl' => 'Hallo', 'de' => 'Hallo']],
        ])->sections()->first()['body'];

        $this->assertSame(['nl' => 'Hallo', 'de' => 'Hallo'], $body);
    }

    /**
     * An Attribute::json() value is not a translation set, even though it is associative.
     */
    public function test_it_leaves_a_data_array_alone_on_a_multilingual_site(): void
    {
        config(['leap.locales' => ['nl' => 'Nederlands', 'en' => 'English']]);

        $size = $this->model([
            ['_name' => 'text', '_sort' => 1, 'size' => ['width' => 100, 'height' => 50]],
        ])->sections()->first()['size'];

        $this->assertSame(['width' => 100, 'height' => 50], $size);
    }

    /**
     * Nor is one that happens to carry a locale-shaped key alongside its own, which is what
     * the editor already assumes (see SectionMonolingualTest::test_a_json_field_is_left_alone).
     */
    public function test_it_leaves_a_data_array_holding_a_locale_shaped_key_alone(): void
    {
        config(['leap.locales' => ['nl' => 'Nederlands', 'en' => 'English']]);
        app()->setLocale('nl');

        $layout = $this->model([
            ['_name' => 'text', '_sort' => 1, 'layout' => ['columns' => 3, 'nl' => 'not a translation']],
        ])->sections()->first()['layout'];

        $this->assertSame(['columns' => 3, 'nl' => 'not a translation'], $layout);
    }

    /**
     * A list value is not a translation set. On a monolingual site the only thing telling
     * the two apart is that a translation set has string keys.
     */
    public function test_it_leaves_a_plain_list_alone(): void
    {
        config(['leap.locales' => null]);

        $model = $this->model([
            ['_name' => 'text', '_sort' => 1, 'items' => ['one', 'two']],
        ]);

        $this->assertSame(['one', 'two'], $model->sections()->first()['items']);
    }

    public function test_it_sorts_sections_by_their_sort_key(): void
    {
        $model = $this->model([
            ['_name' => 'b', '_sort' => 2],
            ['_name' => 'a', '_sort' => 1],
        ]);

        $this->assertSame(['a', 'b'], $model->sections()->pluck('_name')->all());
    }

    /**
     * _first and _last mark the edges of a run of same-named sections, so a template can
     * open and close a wrapper around the run.
     */
    public function test_it_marks_the_first_and_last_of_a_run_of_same_named_sections(): void
    {
        $model = $this->model([
            ['_name' => 'card', '_sort' => 1],
            ['_name' => 'card', '_sort' => 2],
            ['_name' => 'text', '_sort' => 3],
        ]);

        $sections = $model->sections()->values();

        $this->assertTrue($sections[0]['_first'], 'The run opens on the first card.');
        $this->assertFalse($sections[0]['_last'], 'A card follows, so the first does not close the run.');
        $this->assertFalse($sections[1]['_first']);
        $this->assertTrue($sections[1]['_last'], 'The run closes on the last card.');
        $this->assertTrue($sections[2]['_first']);
        $this->assertTrue($sections[2]['_last']);
    }

    /**
     * A section switched off in the editor is gone before _first/_last are determined.
     * Filtering it out in the template instead used to drop the tag that opens or closes
     * the wrapper around a run — deactivating the last slide of a carousel left the
     * <section> open and the sections below it rendered inside the carousel.
     */
    public function test_it_drops_inactive_sections_before_marking_a_run(): void
    {
        $model = $this->model([
            ['_name' => 'card', '_sort' => 1, 'active' => true],
            ['_name' => 'card', '_sort' => 2, 'active' => false],
            ['_name' => 'text', '_sort' => 3, 'active' => true],
        ]);

        $sections = $model->sections()->values();

        $this->assertCount(2, $sections);
        $this->assertTrue($sections[0]['_first'], 'The single remaining card opens the run.');
        $this->assertTrue($sections[0]['_last'], 'And closes it, now that the inactive card is gone.');
    }

    public function test_it_keeps_a_section_without_an_active_key(): void
    {
        $model = $this->model([
            ['_name' => 'text', '_sort' => 1],
            ['_name' => 'text', '_sort' => 2, 'active' => null],
        ]);

        $this->assertCount(2, $model->sections());
    }

    public function test_it_returns_an_empty_collection_when_there_are_no_sections(): void
    {
        $this->assertTrue($this->model([])->sections()->isEmpty());
        $this->assertTrue(SectionsModel::create([])->sections()->isEmpty());
    }

    public function test_it_reads_a_differently_named_attribute(): void
    {
        Schema::table('sections_models', function (Blueprint $table): void {
            $table->json('blocks')->nullable();
        });

        $model = SectionsModel::create(['blocks' => [['_name' => 'text', '_sort' => 1]]]);

        $this->assertSame('text', $model->sections('blocks')->first()['_name']);
    }

    /**
     * A page asks for its sections more than once (body, chapter list, header): the media of
     * the sections are read once (BOATRENTALGUIDE-9, five reads on one article).
     */
    public function test_it_reads_the_media_once_per_page(): void
    {
        $model = $this->model([['_name' => 'text', '_sort' => 1]]);

        DB::enableQueryLog();
        $model->sections();
        $model->sections();
        $model->sections();
        $reads = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'mediables'));

        $this->assertCount(1, $reads);
    }

    public function test_it_makes_the_sections_again_for_another_locale_or_a_changed_column(): void
    {
        config(['leap.locales' => ['nl' => 'Nederlands', 'en' => 'English']]);
        app()->setLocale('en');
        $model = $this->model([['_name' => 'text', '_sort' => 1, 'body' => ['nl' => 'Hallo', 'en' => 'Hello']]]);

        $this->assertSame('Hello', $model->sections()->first()['body']);

        app()->setLocale('nl');
        $this->assertSame('Hallo', $model->sections()->first()['body']);

        $model->sections = [['_name' => 'text', '_sort' => 1, 'body' => ['nl' => 'Dag', 'en' => 'Bye']]];
        $this->assertSame('Dag', $model->sections()->first()['body']);
    }

    public function test_a_changed_section_does_not_reach_the_next_call(): void
    {
        $model = $this->model([['_name' => 'text', '_sort' => 1, 'body' => 'Hello']]);

        $model->sections()->first()['body'] = 'Changed';

        $this->assertSame('Hello', $model->sections()->first()['body']);
    }
}
