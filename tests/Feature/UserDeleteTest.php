<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Models\Log;
use NickDeKruijk\Leap\Tests\Fixtures\TreeIndexModel;
use NickDeKruijk\Leap\Tests\Fixtures\TreeIndexResource;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;

/**
 * Deleting a user who had ever logged in or uploaded a file failed with "Cannot delete
 * or update a parent row": the log and the media library pointed at them with a foreign
 * key that had no rule for it. Their entries stay and lose only who made them, and the
 * log of the delete itself names what was deleted, so that is not lost as well.
 */
class UserDeleteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The test connection leaves SQLite's foreign keys off; MySQL has them on.
        Schema::enableForeignKeyConstraints();
    }

    public function test_a_user_with_log_entries_and_uploads_can_be_deleted(): void
    {
        $user = User::create(['name' => 'Oud-redacteur', 'email' => 'oud@example.com', 'password' => 'x']);

        $log = Log::create(['user_id' => $user->id, 'action' => 'login']);

        $mediaId = DB::table(config('leap.table_prefix').'media')->insertGetId([
            'disk' => 'public',
            'file_name' => 'foto.jpg',
            'size' => 1,
            'mime_type' => 'image/jpeg',
            'uuid' => (string) Str::uuid(),
            'sha256' => str_repeat('a', 64),
            'user_id' => $user->id,
        ]);

        $user->delete();

        $this->assertNull(User::find($user->id));
        $this->assertNull($log->fresh()->user_id);
        $this->assertSame('login', $log->fresh()->action);
        $this->assertNull(DB::table(config('leap.table_prefix').'media')->where('id', $mediaId)->value('user_id'));
    }

    public function test_the_log_of_a_delete_names_the_record(): void
    {
        Schema::create('tree_index', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent')->nullable();
            $table->string('title');
            $table->integer('sort')->default(0);
        });

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'x']));
        Leap::context()->setModule(TreeIndexResource::class)->setPermissions([
            TreeIndexResource::class => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        ]);

        $record = TreeIndexModel::create(['title' => 'Oude pagina', 'sort' => 0]);

        Livewire::test(Editor::class)
            ->call('openEditor', $record->id)
            ->call('delete');

        $this->assertNull(TreeIndexModel::find($record->id));
        $context = Log::where('action', 'delete')->latest('id')->first()->context;
        $this->assertSame($record->id, $context['id']);
        $this->assertSame('Oude pagina', $context['title']);
    }
}
