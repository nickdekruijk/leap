<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\FileManager;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class FileManagerHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['leap.filemanager.allowed_extensions' => ['jpg', 'png', 'svg']]);
        Storage::fake('public');

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
        Leap::context()->setModule(FileManager::class)->setPermissions([
            FileManager::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        ]);
    }

    public function test_bytes_accepts_lowercase_size_suffixes(): void
    {
        $fm = Livewire::test(FileManager::class)->instance();

        $this->assertSame(20 * 1024 * 1024, $fm->bytes('20m'));
        $this->assertSame(20 * 1024 * 1024, $fm->bytes('20M'));
        $this->assertSame(1024, $fm->bytes('1k'));
        $this->assertSame(3 * 1024 ** 3, $fm->bytes('3g'));
        $this->assertSame(512, $fm->bytes('512'));
    }

    public function test_sanitize_svg_strips_active_content(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg">'
            .'<script>alert(1)</script>'
            .'<foreignObject><body onload="alert(2)"></body></foreignObject>'
            .'<rect width="10" height="10" onclick="alert(3)" fill="red"/>'
            .'<a href="javascript:alert(4)"><text>x</text></a>'
            .'</svg>';

        $clean = FileManager::sanitizeSvg($svg);

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('foreignObject', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('onload', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringContainsString('<rect width="10" height="10"', $clean);
        $this->assertStringContainsString('fill="red"', $clean);
    }

    public function test_uploaded_svg_is_stored_sanitized(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><circle r="5"/></svg>';

        $fm = Livewire::test(FileManager::class)->instance();
        $fm->uploads = ['x' => [
            'name' => 'logo.svg',
            'path' => '',
            'error' => false,
            'file' => UploadedFile::fake()->createWithContent('logo.svg', $svg),
        ]];

        $fm->uploadDone('x');

        Storage::disk('public')->assertExists('logo.svg');
        $stored = Storage::disk('public')->get('logo.svg');
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertStringContainsString('<circle r="5"', $stored);
    }

    public function test_delete_refuses_a_client_supplied_traversal_path(): void
    {
        // $selectedFiles is a public Livewire property, so a hostile client can put
        // a dot-segment in it; the server must refuse to act on it.
        Storage::disk('public')->put('secret.txt', 'keep me');
        Storage::disk('public')->makeDirectory('sub');

        $fm = Livewire::test(FileManager::class)->instance();
        $fm->openFolders = ['sub'];
        $fm->selectedFiles = [0 => '../secret.txt'];

        $fm->deleteFiles();

        Storage::disk('public')->assertExists('secret.txt');
    }

    public function test_delete_directory_refuses_traversal_in_open_folders(): void
    {
        Storage::disk('public')->makeDirectory('safe');

        $fm = Livewire::test(FileManager::class)->instance();
        $fm->openFolders = ['..'];

        $this->assertFalse($fm->deleteDirectory(1));
    }

    /**
     * The upload methods are called from the browser with an id and name it
     * picks, and $uploads is public, so a bot must not get a 500 from them.
     */
    public function test_upload_methods_ignore_an_id_or_name_they_cannot_use(): void
    {
        $fm = Livewire::test(FileManager::class);

        $fm->call('uploadStart', ['x'], 'a.png', 10)
            ->call('uploadStart', 'u1', ['x'], 10)
            ->call('uploadDone', ['x'])
            ->call('uploadFailed', ['x'])
            ->call('uploadFailed', 'missing')
            ->call('uploadClear', ['x'])
            ->call('uploadClear', 'missing')
            ->assertOk();

        $this->assertSame([], $fm->get('uploads'));
    }

    public function test_upload_failed_names_only_a_string_name(): void
    {
        $fm = Livewire::test(FileManager::class)->instance();
        $fm->uploads = ['u1' => ['name' => ['x']]];

        $fm->uploadFailed('u1');

        $this->assertSame(['u1'], array_keys($fm->uploads));
    }

    /**
     * The selection and the open folders are locked: every path the filemanager reads
     * or writes is built from them, and only the server changes them.
     */
    public function test_the_selection_and_open_folders_cannot_be_set_from_the_browser(): void
    {
        foreach (['selectedFiles' => ['../../etc/passwd'], 'openFolders' => [1 => '..']] as $property => $value) {
            try {
                Livewire::test(FileManager::class)->set($property, $value);
                $this->fail($property.' could be set from the browser.');
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * And the browser gets a 403 for trying, not an error page that lands in the error
     * tracker as a 500.
     */
    public function test_setting_a_locked_property_is_answered_with_a_403_that_is_not_reported(): void
    {
        $handler = app(ExceptionHandler::class);
        $e = new CannotUpdateLockedPropertyException('selectedFiles');

        $this->assertSame(403, $handler->render(request(), $e)->getStatusCode());

        // report() maps the exception before it asks whether to report it
        $mapped = (fn ($e) => $this->mapException($e))->call($handler, $e);
        $this->assertInstanceOf(AccessDeniedHttpException::class, $mapped);
        $this->assertFalse($handler->shouldReport($mapped));
    }

    public function test_selecting_a_file_the_listing_does_not_show_selects_nothing(): void
    {
        Storage::disk('public')->put('photo.jpg', 'x');
        Storage::disk('public')->put('.hidden.jpg', 'x');

        Livewire::test(FileManager::class)
            ->call('selectFile', urlencode('../../etc/passwd'), 0)
            ->call('selectFile', urlencode('.hidden.jpg'), 0)
            ->call('selectFile', urlencode('missing.jpg'), 0)
            ->call('selectFile', urlencode('photo.jpg'), 7)
            ->assertSet('selectedFiles', [])
            ->assertOk()
            ->call('selectFile', urlencode('photo.jpg'), 0)
            ->assertSet('selectedFiles', ['photo.jpg']);
    }

    public function test_opening_a_folder_the_listing_does_not_show_opens_nothing(): void
    {
        Storage::disk('public')->makeDirectory('sub');

        Livewire::test(FileManager::class)
            ->call('openDirectory', urlencode('..'), 1)
            ->call('openDirectory', urlencode('missing'), 1)
            ->call('openDirectory', urlencode('sub'), 5)
            ->assertSet('openFolders', [])
            ->assertOk()
            ->call('openDirectory', urlencode('sub'), 1)
            ->assertSet('openFolders', [1 => 'sub']);
    }

    /**
     * A selected file that someone deletes in another tab used to break the stats below
     * the preview: its size was read without asking whether it was still there.
     */
    public function test_a_selected_file_that_was_deleted_elsewhere_still_renders(): void
    {
        Storage::disk('public')->put('photo.jpg', 'x');

        $fm = Livewire::test(FileManager::class)->call('selectFile', urlencode('photo.jpg'), 0);
        Storage::disk('public')->delete('photo.jpg');

        $fm->call('$refresh')->assertOk();
    }

    /**
     * Each progress event sets uploads.{id}.progress on its own, so one that arrives
     * after a failed upload was cleared brings the row back with nothing else in it.
     */
    public function test_an_upload_row_without_its_name_is_left_out(): void
    {
        $fm = Livewire::test(FileManager::class)
            ->set('uploads', [5 => ['progress' => 40], 6 => 'x', 7 => ['name' => 'a.png', 'size' => 'groot', 'error' => true]])
            ->assertOk();

        $this->assertFalse($fm->instance()->uploading());
        $this->assertSame([7], array_keys($fm->instance()->uploadRows()));
    }

    public function test_an_upload_whose_file_is_not_an_upload_is_ignored(): void
    {
        Livewire::test(FileManager::class)
            ->call('uploadStart', 'u1', 'a.png', 10)
            ->set('uploads.u1.file', 3)
            ->call('uploadDone', 'u1')
            ->assertOk();

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * An upload uploadDone() can not use is marked as failed, so the panel stops
     * waiting for it: before, the row stayed at its progress and uploading() true.
     */
    public function test_an_upload_without_a_usable_file_is_marked_as_failed(): void
    {
        foreach ([3, null] as $file) {
            $fm = Livewire::test(FileManager::class)
                ->call('uploadStart', 'u1', 'a.png', 10)
                ->set('uploads.u1.file', $file)
                ->call('uploadDone', 'u1')
                ->assertDispatched('toast-error');

            $this->assertFalse($fm->instance()->uploading());
            $this->assertTrue($fm->instance()->uploadRows()['u1']['error']);
        }

        $fm = Livewire::test(FileManager::class)
            ->call('uploadStart', 'u1', 'a.png', 10)
            ->call('uploadFailed', 'u1');

        $this->assertFalse($fm->instance()->uploading());
    }

    /**
     * "map/naam.jpg" moves the file into a folder and opens that folder with the file
     * selected, also when the move made the folder. The folder was looked up after
     * its name had been cut off, so it never opened and the selection pointed at a
     * file that was no longer in the open folder.
     */
    public function test_renaming_into_a_folder_opens_it_with_the_file_selected(): void
    {
        Storage::disk('public')->put('photo.jpg', 'x');
        Storage::disk('public')->put('logo.jpg', 'x');
        Storage::disk('public')->makeDirectory('archief');

        foreach (['photo.jpg' => 'archief', 'logo.jpg' => 'nieuw'] as $file => $folder) {
            $fm = Livewire::test(FileManager::class)
                ->call('selectFile', urlencode($file), 0)
                ->set('newFileName', $folder.'/'.$file)
                ->call('renameSelectedFile')
                ->assertNotDispatched('toast-error');

            Storage::disk('public')->assertExists($folder.'/'.$file);
            Storage::disk('public')->assertMissing($file);
            $this->assertSame([1 => $folder], $fm->get('openFolders'));
            $this->assertSame([$file], $fm->get('selectedFiles'));
        }
    }

    /**
     * newFileName had no default: renaming before editFile() read a property that was
     * never set, and after editFile(true) closed the input it was null.
     */
    public function test_renaming_with_no_name_shows_a_message(): void
    {
        Storage::disk('public')->put('photo.jpg', 'x');

        Livewire::test(FileManager::class)
            ->call('renameSelectedFile')
            ->call('selectFile', urlencode('photo.jpg'), 0)
            ->call('editFile', true)
            ->call('renameSelectedFile')
            ->set('newFileName', '   ')
            ->call('renameSelectedFile')
            ->assertOk();

        Storage::disk('public')->assertExists('photo.jpg');
    }

    /**
     * With nothing selected the file to rename used to be the open folder itself.
     */
    public function test_renaming_with_nothing_selected_leaves_the_folder_alone(): void
    {
        Storage::disk('public')->put('sub/photo.jpg', 'x');

        Livewire::test(FileManager::class)
            ->call('openDirectory', urlencode('sub'), 1)
            ->set('newFileName', 'x.png')
            ->call('renameSelectedFile')
            ->assertOk();

        Storage::disk('public')->assertExists('sub/photo.jpg');
        Storage::disk('public')->assertMissing('sub/x.png');
    }

    public function test_alt_texts_are_not_generated_for_a_path_outside_the_listing(): void
    {
        $this->assertSame([], Livewire::test(FileManager::class)->instance()->generateAltTexts('../../etc/passwd'));
    }

    public function test_a_download_path_with_a_dot_segment_is_a_404(): void
    {
        Storage::disk('public')->put('.env', 'SECRET=1');
        $user = User::first();
        $user->roles()->attach(Role::find(1));
        Gate::before(fn () => true);

        $url = FileManager::downloadRoute('filemanager', 'placeholder');

        $this->actingAs($user)->get(str_replace('placeholder', '%2e%2e/%2e%2e/etc/passwd', $url))->assertNotFound();
        $this->actingAs($user)->get(str_replace('placeholder', '.env', $url))->assertNotFound();
    }
}
