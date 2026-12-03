<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Tests\Fixtures\StaticGetModel;
use NickDeKruijk\Leap\Tests\Fixtures\StaticGetResource;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * The index fetched its rows with get() on whatever rows() had built. With no search,
 * filter, relation or ordering that was still the model, not a query, and a model with
 * a static get($key) of its own (nickdekruijk/settings) took the list of columns for a
 * key: "Array to string conversion". Clicking a column header a third time clears the
 * ordering, which is how a settings index got there.
 */
class ResourceStaticGetTest extends TestCase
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

        StaticGetModel::create(['key' => 'b', 'value' => 'two']);
        StaticGetModel::create(['key' => 'a', 'value' => 'one']);

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
        Leap::context()->setModule(StaticGetResource::class)->setPermissions([
            StaticGetResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        ]);
    }

    public function test_the_rows_of_a_model_with_a_static_get_are_fetched_from_a_query(): void
    {
        $rows = (new StaticGetResource)->rows(index: true);

        $this->assertSame(['b', 'a'], $rows->pluck('key')->all());
    }

    public function test_the_index_renders_after_the_ordering_is_cleared(): void
    {
        Livewire::test(StaticGetResource::class)
            ->call('order', 'key')
            ->call('order', 'key')
            ->call('order', 'key')
            ->assertSet('orderBy', null)
            ->assertOk()
            ->assertSee('two');
    }
}
