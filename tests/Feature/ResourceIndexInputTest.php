<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Tests\Fixtures\ExtraIndexColumnResource;
use NickDeKruijk\Leap\Tests\Fixtures\StaticGetModel;
use NickDeKruijk\Leap\Tests\Fixtures\StaticGetResource;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * order() and filterBy() are called from the browser with the name of a column. order()
 * read ->isAccessor off whatever getAttribute() found, null for a name the module does
 * not have, and accepted any attribute, also one the index does not show (a password).
 * filterBy() took any key, an array included.
 */
class ResourceIndexInputTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('static_get', function (Blueprint $table): void {
            $table->id();
            $table->string('key');
            $table->text('value')->nullable();
            $table->string('secret')->nullable();
        });
        StaticGetModel::create(['key' => 'a', 'value' => 'one', 'secret' => 'z']);

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
        Leap::context()->setModule(StaticGetResource::class)->setPermissions([
            StaticGetResource::class => ['read' => true, 'create' => false, 'update' => false, 'delete' => false],
        ]);
    }

    public function test_ordering_on_a_column_the_index_does_not_show_is_ignored(): void
    {
        Livewire::test(StaticGetResource::class)
            ->call('order', 'does_not_exist')
            ->call('order', 'secret')
            ->assertSet('orderBy', null)
            ->assertOk()
            ->call('order', 'value')
            ->assertSet('orderBy', 'value');
    }

    public function test_filtering_on_a_column_that_is_not_filterable_is_ignored(): void
    {
        Livewire::test(StaticGetResource::class)
            ->call('filterBy', 'does_not_exist', 'x')
            ->call('filterBy', 'secret', 'z')
            ->call('filterBy', ['value'], 'x')
            ->call('filterBy', 'value', ['x'])
            ->assertSet('filters', [])
            ->assertOk()
            ->call('filterBy', 'value', 'one')
            ->assertSet('filters', ['value' => 'one']);
    }

    /**
     * The index shows what indexAttributes() returns, and a module may override it. A
     * column it adds can be sorted and filtered like the others.
     */
    public function test_a_column_added_by_index_attributes_can_be_sorted_and_filtered(): void
    {
        Leap::context()->setModule(ExtraIndexColumnResource::class)->setPermissions([
            ExtraIndexColumnResource::class => ['read' => true, 'create' => false, 'update' => false, 'delete' => false],
        ]);

        Livewire::test(ExtraIndexColumnResource::class)
            ->call('order', 'secret')
            ->assertSet('orderBy', 'secret')
            ->call('filterBy', 'secret', 'z')
            ->assertSet('filters', ['secret' => 'z'])
            ->assertOk();
    }
}
