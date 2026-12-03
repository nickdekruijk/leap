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
use NickDeKruijk\Leap\Livewire\Redirects;
use NickDeKruijk\Leap\Tests\Fixtures\StaticGetModel;
use NickDeKruijk\Leap\Tests\Fixtures\StaticGetResource;
use NickDeKruijk\Leap\Tests\Fixtures\TreeIndexResource;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every public method of a panel component is an endpoint: the browser can call it
 * whether or not the view shows the button for it. A role that may only read a module
 * gets a 403 from each method that writes, so a new method that forgets its
 * validatePermission() shows up here. sortableDone() and import() were two that did.
 */
class ReadOnlyRoleTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('leap.default_modules', [
            Dashboard::class,
            StaticGetResource::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('static_get', function (Blueprint $table): void {
            $table->id();
            $table->string('key');
            $table->text('value')->nullable();
            $table->string('secret')->nullable();
        });
        Schema::create('tree_index', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent')->nullable();
            $table->string('title');
            $table->integer('sort')->default(0);
        });
        Storage::fake('public');

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
    }

    private function readOnly(string $module): void
    {
        Leap::context()->setModule($module)->setPermissions([
            $module => ['read' => true, 'create' => false, 'update' => false, 'delete' => false],
        ]);
    }

    /**
     * @return array<string, array{0: class-string, 1: string, 2: array<int, mixed>}>
     */
    public static function writingMethods(): array
    {
        return [
            'resource sortableDone' => [TreeIndexResource::class, 'sortableDone', [0, 1, 1]],
            'resource import' => [Redirects::class, 'import', []],
            'resource handleImportCSV' => [Redirects::class, 'handleImportCSV', []],
            'filemanager uploadStart' => [FileManager::class, 'uploadStart', ['u1', 'a.png', 10]],
            'filemanager uploadDone' => [FileManager::class, 'uploadDone', ['u1']],
            'filemanager createDirectory' => [FileManager::class, 'createDirectory', [0, 'map']],
            'filemanager deleteFiles' => [FileManager::class, 'deleteFiles', []],
            'filemanager deleteDirectory' => [FileManager::class, 'deleteDirectory', [1]],
            'filemanager renameSelectedFile' => [FileManager::class, 'renameSelectedFile', []],
            'filemanager saveFocusPoint' => [FileManager::class, 'saveFocusPoint', [50, 50]],
            'filemanager clearFocusPoint' => [FileManager::class, 'clearFocusPoint', []],
            'filemanager saveAltTexts' => [FileManager::class, 'saveAltTexts', [['nl' => 'x']]],
            'filemanager generateAltTexts' => [FileManager::class, 'generateAltTexts', ['a.png']],
            'filemanager cropImage' => [FileManager::class, 'cropImage', [0, 0, 50, 50, false, null]],
            'filemanager generateImage' => [FileManager::class, 'generateImage', ['een fiets', 'square']],
            'filemanager useGeneratedImage' => [FileManager::class, 'useGeneratedImage', ['token']],
        ];
    }

    /**
     * @param  class-string  $component
     * @param  array<int, mixed>  $arguments
     */
    #[DataProvider('writingMethods')]
    public function test_a_role_that_can_only_read_gets_a_403(string $component, string $method, array $arguments): void
    {
        $this->readOnly($component);

        Livewire::test($component)->call($method, ...$arguments)->assertForbidden();
    }

    /**
     * @return array<string, array{0: string, 1: array<int, mixed>}>
     */
    public static function writingEditorMethods(): array
    {
        return [
            'editor save' => ['save', []],
            'editor clone' => ['clone', []],
            'editor delete' => ['delete', []],
            'editor translateField' => ['translateField', ['data.value', 'nl']],
            'editor translateAll' => ['translateAll', ['nl', true]],
            'editor generateImage' => ['generateImage', ['een fiets', 'square']],
        ];
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    #[DataProvider('writingEditorMethods')]
    public function test_a_role_that_can_only_read_gets_a_403_from_the_editor(string $method, array $arguments): void
    {
        $record = StaticGetModel::create(['key' => 'a', 'value' => 'one']);
        $this->readOnly(StaticGetResource::class);

        Livewire::test(Editor::class)
            ->call('openEditor', $record->id)
            ->call($method, ...$arguments)
            ->assertForbidden();

        $this->assertSame('one', $record->fresh()->value);
    }
}
