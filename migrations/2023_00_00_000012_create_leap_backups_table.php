<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use NickDeKruijk\Leap\Leap;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create(config('leap.table_prefix').'backups', function (Blueprint $table) {
            $table->id();
            // Strings rather than enums: a new kind or status (an upload to somewhere
            // else, say) then needs no change to the schema.
            $table->string('kind');
            $table->string('status')->default('pending');
            // Who asked for it: a person in the panel, or later the scheduler. Without
            // this an empty user_id could mean either that or a deleted user.
            $table->string('trigger')->default('manual');
            // How far the zip is, 0 to 100, while it is being written. Null before that,
            // while the database is exported, when size holds the bytes exported so far.
            $table->unsignedTinyInteger('progress')->nullable();
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->boolean('encrypted')->default(false);
            $table->foreignIdFor(Leap::userModel())->nullable()->constrained()->nullOnDelete();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(config('leap.table_prefix').'backups');
    }
};
