<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Postgres cannot build an index concurrently inside a transaction.
     */
    public $withinTransaction = false;

    /**
     * Index name => column list and predicate.
     *
     * Postgres does not index foreign keys, so counting the subscribers of a
     * subscribe form scanned every subscriber in the database. Counting the
     * opted-in members of an audience read each member's row for its status
     * and confirmation date; the second index answers that count, and the
     * opt-out check on the email, from the index alone. The predicates take
     * no bindings, which partial indexes reject.
     *
     * @var array<string, string>
     */
    private const array INDEXES = [
        'subscribers_subscribe_form_id_index' => 'subscribers (subscribe_form_id) where subscribe_form_id is not null',
        'subscribers_opted_in_index' => 'subscribers (audience_id, status, email) where subscribed_at is not null',
    ];

    /**
     * Run the migrations. On Postgres the indexes are built concurrently so
     * writes to subscribers are not blocked while they are built.
     */
    public function up(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? ' concurrently' : '';

        foreach (self::INDEXES as $name => $definition) {
            DB::statement("drop index{$concurrently} if exists {$name}");
            DB::statement("create index{$concurrently} {$name} on {$definition}");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? ' concurrently' : '';

        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("drop index{$concurrently} if exists {$name}");
        }
    }
};
