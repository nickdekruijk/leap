<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Redirects;
use NickDeKruijk\Leap\Models\Redirect;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * The import button only showed to those with create and update permission, but
 * import() itself checked nothing, and the column each value went into came from the
 * browser: any column of the model could be written, past the validation that only
 * knew the columns $allowImport names. Redirects allows import, so a role that could
 * only read it could add redirects.
 */
class ResourceImportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
    }

    private function allow(bool $write): void
    {
        Leap::context()->setModule(Redirects::class)->setPermissions([
            Redirects::class => ['read' => true, 'create' => $write, 'update' => $write, 'delete' => false],
        ]);
    }

    private function csv(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('redirects.csv', "path,destination,status\noud,/nieuw,301\n");
    }

    public function test_a_role_that_can_only_read_cannot_import(): void
    {
        $this->allow(write: false);

        Livewire::test(Redirects::class)
            ->call('import')
            ->assertForbidden();

        $this->assertSame(0, Redirect::count());
    }

    public function test_a_role_that_can_only_read_cannot_upload_a_file_to_import(): void
    {
        $this->allow(write: false);

        Livewire::test(Redirects::class)
            ->set('importCSV', $this->csv())
            ->assertForbidden();
    }

    public function test_the_rows_to_import_cannot_be_set_from_the_browser(): void
    {
        $this->allow(write: true);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(Redirects::class)->set('importData', [['evil', '/x']]);
    }

    public function test_a_column_the_dropdown_does_not_offer_is_not_written(): void
    {
        $this->allow(write: true);

        Livewire::test(Redirects::class)
            ->set('importCSV', $this->csv())
            ->set('importColumns.2', 'hits')
            ->call('import')
            ->assertOk();

        $redirect = Redirect::firstWhere('path', 'oud');
        $this->assertNotNull($redirect, 'The row is still imported.');
        $this->assertSame(0, (int) $redirect->hits);
    }

    public function test_an_import_still_works(): void
    {
        $this->allow(write: true);

        Livewire::test(Redirects::class)
            ->set('importCSV', $this->csv())
            ->call('import')
            ->assertOk();

        $this->assertSame('/nieuw', Redirect::firstWhere('path', 'oud')?->destination);
    }
}
