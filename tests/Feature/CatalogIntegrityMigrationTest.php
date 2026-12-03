<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class CatalogIntegrityMigrationTest extends TestCase
{
    private const TABLES = ['mods', 'modpacks', 'modversions', 'builds', 'build_modversion'];

    private string $originalConnection;

    private Migration $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = DB::getDefaultConnection();
        $config = DB::connection()->getConfig();
        $config['url'] = null;
        $config['prefix'] = 'ci_'.bin2hex(random_bytes(3)).'_';
        $config['prefix_indexes'] = true;

        if ($config['driver'] === 'sqlite') {
            $config['database'] = ':memory:';
            $config['foreign_key_constraints'] = true;
        }

        config(['database.connections.catalog_integrity_test' => $config]);
        DB::setDefaultConnection('catalog_integrity_test');
        Schema::clearResolvedInstance('db.schema');

        foreach ([
            '2013_02_20_033920_create_mods_table.php',
            '2013_02_20_014950_create_modpacks_table.php',
            '2013_02_20_035755_create_modversions_table.php',
            '2013_02_20_023938_create_builds_table.php',
            '2013_02_20_042044_create_build_modversion_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        DB::table('mods')->insert([
            ['id' => 1, 'name' => 'first-mod'],
            ['id' => 2, 'name' => 'second-mod'],
        ]);
        DB::table('modpacks')->insert([
            ['id' => 1, 'name' => 'First pack', 'slug' => 'first-pack'],
            ['id' => 2, 'name' => 'Second pack', 'slug' => 'second-pack'],
        ]);
        DB::table('modversions')->insert([
            ['id' => 1, 'mod_id' => 1, 'version' => '1.0', 'md5' => str_repeat('a', 32)],
            ['id' => 2, 'mod_id' => 2, 'version' => '1.0', 'md5' => str_repeat('b', 32)],
        ]);
        DB::table('builds')->insert([
            ['id' => 1, 'modpack_id' => 1, 'version' => '1.0'],
            ['id' => 2, 'modpack_id' => 2, 'version' => '1.0'],
        ]);
        DB::table('build_modversion')->insert(['id' => 1, 'build_id' => 1, 'modversion_id' => 1]);

        $this->migration = require database_path('migrations/2026_12_03_125515_add_catalog_integrity_constraints.php');
    }

    protected function tearDown(): void
    {
        try {
            foreach (array_reverse(self::TABLES) as $table) {
                Schema::dropIfExists($table);
            }
        } finally {
            DB::purge('catalog_integrity_test');
            DB::setDefaultConnection($this->originalConnection);
            Schema::clearResolvedInstance('db.schema');
            parent::tearDown();
        }
    }

    public function test_valid_relationships_survive_and_build_deletion_only_cascades_memberships(): void
    {
        $before = $this->rows();

        $this->migrate();

        $this->assertEquals($before, $this->rows());

        DB::table('build_modversion')->insert([
            ['id' => 2, 'build_id' => 2, 'modversion_id' => 1],
            ['id' => 3, 'build_id' => 1, 'modversion_id' => 2],
        ]);
        DB::table('builds')->where('id', 1)->delete();

        $this->assertSame(0, DB::table('build_modversion')->where('build_id', 1)->count());
        $this->assertSame(1, DB::table('build_modversion')->where('build_id', 2)->where('modversion_id', 1)->count());
        $this->assertSame(2, DB::table('modversions')->count());
        $this->assertSame(2, DB::table('mods')->count());
        $this->assertSame(2, DB::table('modpacks')->count());
    }

    #[DataProvider('invalidRows')]
    public function test_constraints_reject_duplicate_keys_and_orphans(string $table, array $row, string $problem): void
    {
        $this->migrate();

        $this->expectException(QueryException::class);

        DB::table($table)->insert($row);
    }

    #[DataProvider('referencedParents')]
    public function test_referenced_versions_and_parents_cannot_be_deleted(string $table): void
    {
        $this->migrate();

        $this->expectException(QueryException::class);

        DB::table($table)->where('id', 1)->delete();
    }

    #[DataProvider('invalidRows')]
    public function test_preflight_leaves_schema_and_data_unchanged(string $table, array $row, string $problem): void
    {
        DB::table($table)->insert($row);
        $rows = $this->rows();
        $schema = $this->schema();

        try {
            $this->migrate();
            $this->fail('Invalid legacy data must stop the migration.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('stopped before making schema or data changes', $exception->getMessage());
            $this->assertStringContainsString($problem, $exception->getMessage());
            $this->assertStringContainsString('docs/guides/updating.md', $exception->getMessage());
        }

        $this->assertEquals($rows, $this->rows());
        $this->assertEquals($schema, $this->schema());
    }

    public function test_rollback_preserves_data_and_removes_all_added_constraints(): void
    {
        $before = $this->rows();

        $this->migrate();
        $this->migrate('down');

        $this->assertEquals($before, $this->rows());

        $id = 10;
        foreach (self::invalidRows() as [$table, $row]) {
            $row['id'] = $id++;
            DB::table($table)->insert($row);
            $this->assertTrue(DB::table($table)->where('id', $row['id'])->exists());
        }
    }

    public static function invalidRows(): array
    {
        return [
            'duplicate mod version' => [
                'modversions',
                ['id' => 3, 'mod_id' => 1, 'version' => '1.0', 'md5' => str_repeat('c', 32)],
                'Duplicate modversions (mod_id, version)',
            ],
            'duplicate pack build' => [
                'builds',
                ['id' => 3, 'modpack_id' => 1, 'version' => '1.0'],
                'Duplicate builds (modpack_id, version)',
            ],
            'duplicate membership' => [
                'build_modversion',
                ['id' => 2, 'build_id' => 1, 'modversion_id' => 1],
                'Duplicate build_modversion (build_id, modversion_id)',
            ],
            'orphan mod version' => [
                'modversions',
                ['id' => 3, 'mod_id' => 999, 'version' => '1.0', 'md5' => str_repeat('c', 32)],
                'Orphan modversions.mod_id referencing mods.id',
            ],
            'orphan pack build' => [
                'builds',
                ['id' => 3, 'modpack_id' => 999, 'version' => '1.0'],
                'Orphan builds.modpack_id referencing modpacks.id',
            ],
            'orphan membership build' => [
                'build_modversion',
                ['id' => 2, 'build_id' => 999, 'modversion_id' => 1],
                'Orphan build_modversion.build_id referencing builds.id',
            ],
            'orphan membership version' => [
                'build_modversion',
                ['id' => 2, 'build_id' => 1, 'modversion_id' => 999],
                'Orphan build_modversion.modversion_id referencing modversions.id',
            ],
        ];
    }

    public static function referencedParents(): array
    {
        return [
            'version used by build' => ['modversions'],
            'mod with versions' => ['mods'],
            'pack with builds' => ['modpacks'],
        ];
    }

    private function migrate(string $direction = 'up'): void
    {
        if (DB::connection()->getSchemaGrammar()->supportsSchemaTransactions()) {
            DB::transaction(fn () => $this->migration->{$direction}());
        } else {
            $this->migration->{$direction}();
        }
    }

    private function rows(): array
    {
        $rows = [];

        foreach (self::TABLES as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        return $rows;
    }

    private function schema(): array
    {
        $schema = [];

        foreach (self::TABLES as $table) {
            $schema[$table] = [
                'columns' => Schema::getColumns($table),
                'indexes' => Schema::getIndexes($table),
                'foreign_keys' => Schema::getForeignKeys($table),
            ];
        }

        return $schema;
    }
}
