<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use NickDeKruijk\Leap\Leap;

/**
 * The log and the media library point at the user who made the entry, with a foreign
 * key that had no rule for a deleted user. MySQL then refused to delete anyone who had
 * ever logged in or uploaded a file. The entries stay; they only lose who made them.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->setUserForeignKeys('set null');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->setUserForeignKeys(null);
    }

    /**
     * Recreate the user foreign key of both tables with the given delete rule.
     *
     * Without foreign key checks: with them, MySQL validates every row while adding the
     * key and copies the whole table to do so, which locks a log that may be large.
     */
    private function setUserForeignKeys(?string $onDelete): void
    {
        $user = Leap::userModel();
        $column = $user->getForeignKey();

        foreach (['logs', 'media'] as $name) {
            $table = config('leap.table_prefix').$name;

            if (! Schema::hasColumn($table, $column)) {
                continue;
            }

            $existing = collect(Schema::getForeignKeys($table))
                ->first(fn (array $foreignKey) => $foreignKey['columns'] === [$column]);

            Schema::withoutForeignKeyConstraints(function () use ($table, $column, $user, $existing, $onDelete) {
                Schema::table($table, function (Blueprint $blueprint) use ($column, $user, $existing, $onDelete) {
                    if ($existing) {
                        $blueprint->dropForeign($existing['name'] ?: [$column]);
                    }

                    $foreign = $blueprint->foreign($column)->references($user->getKeyName())->on($user->getTable());

                    if ($onDelete) {
                        $foreign->onDelete($onDelete);
                    }
                });
            });
        }
    }
};
