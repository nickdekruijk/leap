<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Tests\Fixtures\CountingAttributesResource;
use NickDeKruijk\Leap\Tests\Fixtures\RequiredTitleResource;
use NickDeKruijk\Leap\Tests\Fixtures\TreeIndexModel;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * A resource's attributes() is built once per request. Rendering the index asked for
 * it some fifty times, so a resource that fills a select with Tag::all() in there ran
 * that query fifty times on every click in the panel.
 */
class ResourceAttributesCacheTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('leap.locales', ['en' => 'English', 'nl' => 'Nederlands']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tree_index', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent')->nullable();
            $table->string('title');
            $table->integer('sort')->default(0);
        });

        Schema::create('articles', function (Blueprint $table): void {
            $table->id();
            $table->boolean('active')->default(true);
            $table->text('title')->nullable();
            $table->text('slug')->nullable();
            $table->text('html_title')->nullable();
            $table->timestamps();
        });

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));

        CountingAttributesResource::$calls = 0;
    }

    public function test_the_index_builds_the_attributes_once_per_request(): void
    {
        Leap::context()->setModule(CountingAttributesResource::class)->setPermissions([
            CountingAttributesResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        ]);

        $about = TreeIndexModel::create(['title' => 'About', 'sort' => 0]);
        TreeIndexModel::create(['title' => 'Team', 'parent' => $about->id, 'sort' => 0]);
        TreeIndexModel::create(['title' => 'Contact', 'sort' => 1]);

        $component = Livewire::test(CountingAttributesResource::class)->assertSee('Contact');

        $this->assertSame(1, CountingAttributesResource::$calls);

        // The next request starts over, so the list is never older than the request.
        $component->set('search', 'Contact')->assertSee('Contact')->assertDontSee('About');

        $this->assertSame(2, CountingAttributesResource::$calls);
    }

    public function test_the_editor_builds_the_attributes_of_its_module_once(): void
    {
        Leap::context()->setModule(CountingAttributesResource::class);

        $editor = new Editor;
        $editor->attributes();
        $editor->rules();
        $editor->validationAttributes();
        $editor->attributes();

        $this->assertSame(1, CountingAttributesResource::$calls);
    }

    public function test_switching_the_language_rebinds_the_shared_attributes(): void
    {
        Leap::context()->setModule(RequiredTitleResource::class);

        $editor = new Editor;

        $this->assertSame('data.title.en', $editor->attributes()->firstWhere('name', 'title')->dataName);

        $editor->activeLocale = 'nl';

        $title = $editor->attributes()->firstWhere('name', 'title');
        $this->assertSame('data.title.nl', $title->dataName);
        $this->assertSame('nl', $title->currentLocale);
    }
}
