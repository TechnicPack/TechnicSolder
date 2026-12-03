<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertExistingDataIsValid();

        $unsigned = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        Schema::table('modversions', function (Blueprint $table) use ($unsigned) {
            if ($unsigned) {
                $table->unsignedInteger('mod_id')->change();
            }

            $table->unique(['mod_id', 'version']);
            $table->foreign('mod_id')->references('id')->on('mods')->restrictOnDelete();
        });

        Schema::table('builds', function (Blueprint $table) use ($unsigned) {
            if ($unsigned) {
                $table->unsignedInteger('modpack_id')->change();
            }

            $table->unique(['modpack_id', 'version']);
            $table->foreign('modpack_id')->references('id')->on('modpacks')->restrictOnDelete();
        });

        Schema::table('build_modversion', function (Blueprint $table) use ($unsigned) {
            if ($unsigned) {
                $table->unsignedInteger('build_id')->change();
                $table->unsignedInteger('modversion_id')->change();
            }

            $table->unique(['build_id', 'modversion_id']);
            $table->foreign('build_id')->references('id')->on('builds')->cascadeOnDelete();
            $table->foreign('modversion_id')->references('id')->on('modversions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('build_modversion', function (Blueprint $table) {
            $table->dropForeign(['build_id']);
            $table->dropForeign(['modversion_id']);
            $table->dropUnique(['build_id', 'modversion_id']);
        });

        Schema::table('builds', function (Blueprint $table) {
            $table->dropForeign(['modpack_id']);
            $table->dropUnique(['modpack_id', 'version']);
        });

        Schema::table('modversions', function (Blueprint $table) {
            $table->dropForeign(['mod_id']);
            $table->dropUnique(['mod_id', 'version']);
        });
    }

    private function assertExistingDataIsValid(): void
    {
        $problems = [];

        foreach ([
            'modversions' => ['mod_id', 'version'],
            'builds' => ['modpack_id', 'version'],
            'build_modversion' => ['build_id', 'modversion_id'],
        ] as $table => $columns) {
            $duplicate = DB::table($table)
                ->select($columns)
                ->groupBy($columns)
                ->havingRaw('COUNT(*) > 1')
                ->first();

            if ($duplicate !== null) {
                $problems[] = 'Duplicate '.$table.' ('.implode(', ', $columns).'): '
                    .json_encode($duplicate, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
            }
        }

        foreach ([
            ['modversions', 'mod_id', 'mods'],
            ['builds', 'modpack_id', 'modpacks'],
            ['build_modversion', 'build_id', 'builds'],
            ['build_modversion', 'modversion_id', 'modversions'],
        ] as [$table, $column, $parent]) {
            $orphan = DB::table($table.' as child')
                ->leftJoin($parent.' as parent', 'child.'.$column, '=', 'parent.id')
                ->whereNull('parent.id')
                ->first(['child.id', 'child.'.$column]);

            if ($orphan !== null) {
                $problems[] = 'Orphan '.$table.'.'.$column.' referencing '.$parent.'.id: '
                    .json_encode($orphan, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(
                "Catalog integrity migration stopped before making schema or data changes.\n"
                .implode("\n", $problems)
                ."\nResolve these records explicitly, then rerun php artisan migrate. "
                .'No records have been deleted or merged. See docs/guides/updating.md.'
            );
        }
    }
};
