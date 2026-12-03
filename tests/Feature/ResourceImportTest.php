<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Redirects;
use NickDeKruijk\Leap\Models\Redirect;
use NickDeKruijk\Leap\Tests\Fixtures\FilterModel;
use NickDeKruijk\Leap\Tests\Fixtures\FilterTag;
use NickDeKruijk\Leap\Tests\Fixtures\PivotImportResource;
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

    /**
     * The tags every imported row gets are ticked in the browser: only those the field
     * offers are attached.
     */
    public function test_an_import_only_attaches_related_records_the_field_offers(): void
    {
        Schema::create('filter_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('filter_models', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->unsignedBigInteger('author_id')->nullable();
        });
        Schema::create('filter_taggables', function (Blueprint $table): void {
            $table->unsignedBigInteger('filter_tag_id');
            $table->unsignedBigInteger('filter_taggable_id');
            $table->string('filter_taggable_type');
        });
        $tag = FilterTag::create(['name' => 'Nieuws']);
        Leap::context()->setModule(PivotImportResource::class)->setPermissions([
            PivotImportResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => false],
        ]);

        Livewire::test(PivotImportResource::class)
            ->set('importCSV', UploadedFile::fake()->createWithContent('rows.csv', "Eerste\n"))
            ->set('importColumns.0', 'title')
            ->set('data.tags', [$tag->id, 999999])
            ->call('import')
            ->assertOk();

        $this->assertNotNull(FilterModel::firstWhere('title', 'Eerste'));
        $this->assertSame([$tag->id], DB::table('filter_taggables')->pluck('filter_tag_id')->map(fn ($id) => (int) $id)->all());
    }
}
