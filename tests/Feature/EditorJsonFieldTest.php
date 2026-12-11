<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Dashboard;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\Fixtures\JsonModel;
use NickDeKruijk\Leap\Tests\Fixtures\JsonResource;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A json() field holds an array, and the editor took every array for a translatable
 * value: it looked up the active locale in it, found nothing and showed an empty field.
 * The stored form was intact, but nobody could read it in the panel.
 */
class EditorJsonFieldTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('leap.default_modules', [Dashboard::class, JsonResource::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('json_models', function (Blueprint $table): void {
            $table->id();
            $table->string('notes')->nullable();
            $table->json('data');
        });

        $user = User::create([
            'name' => 'Test User',
            'email' => 'test'.uniqid().'@example.com',
            'password' => bcrypt('password'),
        ]);
        $user->roles()->attach(Role::find(1));
        $this->actingAs($user);

        Leap::context()->setModule(JsonResource::class);
        Leap::context()->setPermissions([
            JsonResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        ]);
    }

    /**
     * @return array<string, array{array<string, string>|null}>
     */
    public static function locales(): array
    {
        return [
            'one language' => [null],
            'two languages' => [['en' => 'English', 'nl' => 'Nederlands']],
        ];
    }

    /**
     * @param  array<string, string>|null  $locales
     */
    #[DataProvider('locales')]
    public function test_the_editor_shows_what_the_field_holds(?array $locales): void
    {
        config(['leap.locales' => $locales]);
        $record = JsonModel::create(['data' => ['company-name' => 'Acme Exports', 'days' => ['Monday', 'Tuesday']]]);

        $html = Livewire::test(Editor::class)->call('openEditor', $record->id)->html();

        // Only the text on the screen: the snapshot holds the data whether it is shown or not
        $this->assertStringContainsString(
            'Data Company name Acme Exports Days 0 Monday 1 Tuesday',
            trim(preg_replace('/\s+/', ' ', strip_tags($html))),
        );
    }

    public function test_what_a_visitor_typed_is_escaped(): void
    {
        $record = JsonModel::create(['data' => ['name' => '<b>Acme</b>']]);

        Livewire::test(Editor::class)
            ->call('openEditor', $record->id)
            ->assertSeeHtml('&lt;b&gt;Acme&lt;/b&gt;')
            ->assertDontSeeHtml('<b>Acme</b>');
    }

    public function test_saving_another_field_keeps_what_the_field_holds(): void
    {
        $data = ['company-name' => 'Acme Exports', 'days' => ['Monday', 'Tuesday'], 'remarks' => null];
        $record = JsonModel::create(['data' => $data]);

        Livewire::test(Editor::class)
            ->call('openEditor', $record->id)
            ->set('data.notes', 'Called back')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Called back', $record->fresh()->notes);
        $this->assertSame($data, $record->fresh()->data);
    }
}
