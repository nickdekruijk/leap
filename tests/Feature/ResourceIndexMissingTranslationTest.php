<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\Fixtures\Article;
use NickDeKruijk\Leap\Tests\Fixtures\ArticleResource;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * A record written in another language than the panel's had an empty row in the index and
 * no name in the messages, so its own author could not find it back.
 */
class ResourceIndexMissingTranslationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['leap.locales' => ['en' => 'English', 'nl' => 'Nederlands', 'de' => 'Deutsch']]);
        app()->setLocale('en');

        Schema::create('articles', function (Blueprint $table): void {
            $table->id();
            $table->boolean('active')->default(true);
            $table->text('title')->nullable();
            $table->text('slug')->nullable();
            $table->timestamps();
        });

        $user = User::create([
            'name' => 'Test User',
            'email' => 'test'.uniqid().'@example.com',
            'password' => bcrypt('password'),
        ]);
        $user->roles()->attach(Role::find(1));
        Gate::before(fn () => true);
        $this->actingAs($user);
    }

    private function index(): Testable
    {
        return Livewire::test(ArticleResource::class);
    }

    public function test_a_missing_title_is_shown_in_the_language_it_has(): void
    {
        Article::create(['title' => ['nl' => 'Elektrisch varen', 'de' => 'Elektroboot'], 'slug' => ['nl' => 'elektrisch-varen']]);

        $this->index()
            ->assertSee('Elektrisch varen')
            ->assertDontSee('Elektroboot')
            ->assertSeeHtmlInOrder(['Elektrisch varen', 'title="Nederlands"', 'NL']);
    }

    public function test_a_title_in_the_language_of_the_panel_has_no_label(): void
    {
        Article::create(['title' => ['en' => 'Electric boating', 'nl' => 'Elektrisch varen'], 'slug' => ['en' => 'electric-boating']]);

        $this->index()
            ->assertSee('Electric boating')
            ->assertDontSee('Elektrisch varen')
            ->assertDontSeeHtml('title="Nederlands"');
    }

    public function test_an_empty_title_counts_as_missing(): void
    {
        Article::create(['title' => ['en' => '', 'nl' => 'Elektrisch varen'], 'slug' => ['nl' => 'elektrisch-varen']]);

        $this->index()->assertSee('Elektrisch varen')->assertSeeHtml('title="Nederlands"');
    }

    public function test_a_title_without_any_text_stays_empty(): void
    {
        Article::create(['title' => ['en' => ''], 'slug' => ['en' => 'untitled']]);

        $this->index()->assertOk()->assertDontSeeHtml('leap-index-locale');
    }

    public function test_the_message_after_deleting_names_the_record(): void
    {
        $article = Article::create(['title' => ['nl' => 'Elektrisch varen'], 'slug' => ['nl' => 'elektrisch-varen']]);

        Leap::context()->setModule(ArticleResource::class);
        Leap::context()->setPermissions([ArticleResource::class => ['read' => true, 'delete' => true]]);

        Livewire::test(Editor::class)
            ->call('openEditor', $article->id)
            ->call('delete')
            ->assertDispatched('toast', 'Elektrisch varen ('.$article->id.') '.__('leap::resource.deleted'));
    }
}
