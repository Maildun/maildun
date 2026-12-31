<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Postgres cannot build an index concurrently inside a transaction.
     */
    public $withinTransaction = false;

    /**
     * Index name => table. Both tables hold a person's email and name.
     *
     * @var array<string, string>
     */
    private const array INDEXES = [
        'contacts_person_search_index' => 'contacts',
        'subscribers_person_search_index' => 'subscribers',
    ];

    /**
     * What a person search matches on, spelled as SearchesText compares it:
     * LOWER(expression) LIKE '%term%'. A "contains" match cannot use an
     * ordinary index, so every search read each contact in the workspace or
     * each subscriber in the audience. A trigram index answers it directly.
     *
     * Postgres uses the index only when every expression in the search is
     * indexed, so this list has to stay in step with
     * SearchesText::wherePersonContains.
     *
     * @var list<string>
     */
    private const array EXPRESSIONS = [
        'lower(email)',
        'lower(first_name)',
        'lower(last_name)',
        "lower(first_name || ' ' || last_name)",
    ];

    /**
     * Run the migrations. Trigram indexes are a Postgres feature, so SQLite
     * keeps scanning, which is fine at the size SQLite installs run at. The
     * indexes are built concurrently so writes are not blocked meanwhile.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! $this->enableTrigrams()) {
            return;
        }

        $columns = implode(', ', array_map(
            fn (string $expression): string => "{$expression} gin_trgm_ops",
            self::EXPRESSIONS,
        ));

        foreach (self::INDEXES as $name => $table) {
            DB::statement("drop index concurrently if exists {$name}");
            DB::statement("create index concurrently {$name} on {$table} using gin ({$columns})");
        }
    }

    /**
     * Reverse the migrations. The extension stays: other objects may use it.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("drop index concurrently if exists {$name}");
        }
    }

    /**
     * Turns on pg_trgm, which ships with Postgres but has to be enabled per
     * database. The indexes only make search faster, so a database user that
     * may not enable it skips them instead of failing the whole migration.
     */
    private function enableTrigrams(): bool
    {
        try {
            DB::statement('create extension if not exists pg_trgm');
        } catch (QueryException $exception) {
            Log::warning('The pg_trgm extension could not be enabled, so contact and subscriber search stays unindexed. Enable it as the database owner or a superuser with "create extension pg_trgm", then run "php artisan migrate:refresh --path=database/migrations/2026_12_11_183242_add_person_search_trigram_indexes.php".', [
                'error' => $exception->getMessage(),
            ]);

            return false;
        }

        return true;
    }
};
