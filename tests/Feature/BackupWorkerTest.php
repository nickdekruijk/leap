<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use NickDeKruijk\Leap\Classes\BackupQueue;
use NickDeKruijk\Leap\Tests\BackupTestCase;

/**
 * Whether a real worker leaves the note the module looks for.
 */
class BackupWorkerTest extends BackupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'file', 'leap.backup.queue.check_worker' => true]);
        cache()->flush();

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    protected function tearDown(): void
    {
        cache()->flush();

        parent::tearDown();
    }

    public function test_without_a_worker_it_is_refused(): void
    {
        $this->assertNotNull(BackupQueue::refusal());
    }

    /**
     * What queue:listen runs every round. It never loops, so Looping never fires.
     */
    public function test_a_worker_run_once_leaves_a_heartbeat(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);

        $this->assertNull(BackupQueue::refusal());
    }

    public function test_a_worker_run_once_on_another_queue_does_not_count(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'mail']);

        $this->assertNotNull(BackupQueue::refusal());
    }

    public function test_a_pop_without_a_queue_counts_for_the_whole_connection(): void
    {
        BackupQueue::heartbeat(new JobPopping('database'));

        $this->assertNull(BackupQueue::refusal());
    }
}
