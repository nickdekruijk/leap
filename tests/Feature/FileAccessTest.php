<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Livewire\FileManager;
use NickDeKruijk\Leap\Models\Log;
use NickDeKruijk\Leap\Models\Media;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\Fixtures\FileFieldsResource;
use NickDeKruijk\Leap\Tests\Fixtures\MediaModel;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What a role gets to see of the files. Everyone gets the previews of the records they
 * may open; choosing, browsing and anything else on a private disk takes rights on the
 * filemanager.
 */
class FileAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('media_models', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->text('attachment')->nullable();
            $table->text('body')->nullable();
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $permissions
     */
    private function userWith(array $permissions): User
    {
        $user = User::create(['name' => 'Editor', 'email' => 'editor'.uniqid().'@example.com', 'password' => 'x']);
        $user->roles()->attach(Role::create(['name' => 'Editor', 'permissions' => $permissions]));

        return $user;
    }

    private function editorWith(bool $filemanager): void
    {
        $this->actingAs($this->userWith([]));
        Leap::context()->setModule(FileFieldsResource::class);
        Leap::context()->setPermissions([
            FileFieldsResource::class => ['read' => true, 'create' => true, 'update' => true],
            FileManager::class => ['read' => $filemanager],
        ]);
    }

    private function url(string $file): string
    {
        return FileManager::downloadRoute('filemanager', $file);
    }

    public function test_on_a_public_disk_every_role_gets_a_preview(): void
    {
        Storage::fake('public')->put('photo.jpg', 'image');

        $this->actingAs($this->userWith([]))->get($this->url('photo.jpg'))->assertOk();
    }

    /**
     * Every upload is registered as media and an editor can attach media by its id, so
     * neither makes a file on a private disk one that every role may have.
     */
    public function test_a_private_disk_takes_rights_on_the_filemanager_also_for_media(): void
    {
        config()->set('leap.filemanager.disk', 'local');
        Storage::fake('local')->put('photo.jpg', 'image');
        Storage::disk('local')->put('contract.pdf', 'secret');
        MediaModel::create(['title' => 'Test'])->media()->attach(Media::forFile('photo.jpg')->id, ['mediable_attribute' => 'photo']);

        $this->actingAs($this->userWith([]));
        $this->get($this->url('photo.jpg'))->assertNotFound();
        $this->get($this->url('contract.pdf'))->assertNotFound();

        $this->actingAs($this->userWith([['_name' => FileManager::class, 'read' => true]]));
        $this->get($this->url('photo.jpg'))->assertOk();
        $this->get($this->url('contract.pdf'))->assertOk();
    }

    /**
     * The disk reads a backslash as a slash, so \.env is a hidden name in disguise.
     */
    public function test_a_path_with_a_backslash_is_a_404(): void
    {
        Storage::fake('public')->put('.env', 'SECRET=1');
        Storage::disk('public')->put('map/photo.jpg', 'image');

        $this->actingAs($this->userWith([['_name' => 'all_modules', 'all_permissions' => true]]));
        $this->get($this->url('%5C.env'))->assertNotFound();
        $this->get($this->url('map%5Cphoto.jpg'))->assertNotFound();
        $this->get($this->url('map/photo.jpg'))->assertOk();
    }

    /**
     * The backup module keeps its archives out of here, so the name means nothing.
     */
    public function test_a_folder_called_backups_is_an_ordinary_folder(): void
    {
        config()->set('leap.filemanager.disk', 'local');
        Storage::fake('local')->put('backups/photo.jpg', 'image');

        $this->actingAs($this->userWith([['_name' => FileManager::class, 'read' => true]]));
        $this->get($this->url('backups/photo.jpg'))->assertOk();
    }

    public function test_a_refused_download_is_logged(): void
    {
        config()->set('leap.logging.enabled', true);
        config()->set('leap.filemanager.disk', 'local');
        Storage::fake('local')->put('contract.pdf', 'secret');

        $this->actingAs($this->userWith([]))->get($this->url('contract.pdf'))->assertNotFound();

        $log = Log::where('action', 'unauthorized')->sole();
        $this->assertSame(FileManager::class, $log->module);
        $this->assertStringContainsString('contract.pdf', $log->context['requestUri']);
    }

    /**
     * @return array<string, array{class-string, string, array<int, mixed>}>
     */
    public static function choosingFiles(): array
    {
        return [
            'open for a field' => [FileFieldsResource::class, 'fileBrowser', ['photo']],
            'open for the editor' => [FileFieldsResource::class, 'tinymceBrowser', []],
            'receive media' => [Editor::class, 'selectMediaFiles', ['photo', ['photo.jpg']]],
            'receive files' => [Editor::class, 'selectBrowsedFiles', ['attachment', ['photo.jpg']]],
        ];
    }

    /**
     * @param  class-string  $component
     * @param  array<int, mixed>  $arguments
     */
    #[DataProvider('choosingFiles')]
    public function test_choosing_a_file_without_the_filemanager_is_refused_and_logged(string $component, string $method, array $arguments): void
    {
        Storage::fake('public')->put('photo.jpg', 'image');
        $this->editorWith(filemanager: false);
        $test = Livewire::test($component);
        if ($component === Editor::class) {
            $test->call('openEditor', MediaModel::create(['title' => 'Test'])->id);
        }
        config()->set('leap.logging.enabled', true);

        $test->call($method, ...$arguments)->assertForbidden();

        $log = Log::where('action', 'unauthorized')->sole();
        $this->assertSame(FileManager::class, $log->context['on']);
        $this->assertSame(0, Media::count());
    }

    public function test_the_buttons_to_choose_a_file_are_there_with_the_filemanager(): void
    {
        $this->editorWith(filemanager: true);
        $record = MediaModel::create(['title' => 'Test']);

        $html = html_entity_decode(Livewire::test(Editor::class)->call('openEditor', $record->id)->html(), ENT_QUOTES);

        $this->assertStringContainsString("fileBrowser('photo'", $html);
        $this->assertStringContainsString("fileBrowser('attachment'", $html);
        $this->assertStringContainsString('...(true ? {', $html);
    }

    public function test_the_buttons_to_choose_a_file_are_gone_without_the_filemanager(): void
    {
        $this->editorWith(filemanager: false);
        $record = MediaModel::create(['title' => 'Test']);

        $html = html_entity_decode(Livewire::test(Editor::class)->call('openEditor', $record->id)->html(), ENT_QUOTES);

        $this->assertStringNotContainsString('fileBrowser(', $html);
        $this->assertStringContainsString('...(false ? {', $html);
    }

    public function test_the_file_browser_can_always_be_closed(): void
    {
        $this->editorWith(filemanager: false);

        Livewire::test(FileFieldsResource::class)->call('fileBrowser')->assertOk()->assertSet('browse', false);
    }

    public function test_the_file_browser_opens_with_the_filemanager(): void
    {
        Storage::fake('public');
        $this->editorWith(filemanager: true);

        Livewire::test(FileFieldsResource::class)->call('fileBrowser', 'photo')->assertOk()->assertSet('browse.attribute', 'photo');
    }
}
