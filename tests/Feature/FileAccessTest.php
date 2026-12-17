<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Livewire\FileManager;
use NickDeKruijk\Leap\Models\Media;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\Fixtures\FileFieldsResource;
use NickDeKruijk\Leap\Tests\Fixtures\MediaModel;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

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

    public function test_on_a_private_disk_a_role_without_the_filemanager_only_gets_media(): void
    {
        config()->set('leap.filemanager.disk', 'local');
        Storage::fake('local')->put('photo.jpg', 'image');
        Storage::disk('local')->put('contract.pdf', 'secret');
        Media::forFile('photo.jpg');

        $this->actingAs($this->userWith([]));
        $this->get($this->url('photo.jpg'))->assertOk();
        $this->get($this->url('contract.pdf'))->assertNotFound();

        $this->actingAs($this->userWith([['_name' => FileManager::class, 'read' => true]]));
        $this->get($this->url('photo.jpg'))->assertOk();
        $this->get($this->url('contract.pdf'))->assertOk();
    }

    public function test_the_download_route_never_serves_a_backup(): void
    {
        config()->set('leap.filemanager.disk', 'local');
        Storage::fake('local')->put('backups/site.zip', 'database');
        Media::forFile('backups/site.zip');

        $this->actingAs($this->userWith([['_name' => 'all_modules', 'all_permissions' => true]]));
        $this->get($this->url('backups/site.zip'))->assertNotFound();
        $this->get($this->url('Backups/site.zip'))->assertNotFound();
        $this->get($this->url('/backups/site.zip'))->assertNotFound();
        $this->get($this->url('backups//site.zip'))->assertNotFound();
    }

    public function test_a_folder_called_backups_on_another_disk_is_an_ordinary_folder(): void
    {
        Storage::fake('public')->put('backups/photo.jpg', 'image');

        $this->actingAs($this->userWith([]))->get($this->url('backups/photo.jpg'))->assertOk();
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

    public function test_the_file_browser_does_not_open_without_the_filemanager(): void
    {
        $this->editorWith(filemanager: false);
        Livewire::test(FileFieldsResource::class)->call('fileBrowser', 'photo')->assertForbidden();

        $this->editorWith(filemanager: false);
        Livewire::test(FileFieldsResource::class)->call('tinymceBrowser')->assertForbidden();

        // Closing it is not opening it.
        $this->editorWith(filemanager: false);
        Livewire::test(FileFieldsResource::class)->call('fileBrowser')->assertOk()->assertSet('browse', false);
    }

    public function test_the_file_browser_opens_with_the_filemanager(): void
    {
        Storage::fake('public');
        $this->editorWith(filemanager: true);

        Livewire::test(FileFieldsResource::class)->call('fileBrowser', 'photo')->assertOk()->assertSet('browse.attribute', 'photo');
    }

    /**
     * Registered media may be fetched by every role, so registering a file by naming it
     * would be a way around the private disk.
     */
    public function test_a_file_can_not_be_registered_as_media_without_the_filemanager(): void
    {
        config()->set('leap.filemanager.disk', 'local');
        Storage::fake('local')->put('contract.pdf', 'secret');
        $this->editorWith(filemanager: false);
        $record = MediaModel::create(['title' => 'Test']);

        Livewire::test(Editor::class)->call('openEditor', $record->id)
            ->call('selectMediaFiles', 'photo', ['contract.pdf'])
            ->assertForbidden();
        Livewire::test(Editor::class)->call('openEditor', $record->id)
            ->call('selectBrowsedFiles', 'attachment', ['contract.pdf'])
            ->assertForbidden();

        $this->assertSame(0, Media::count());
    }
}
