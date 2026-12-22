<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delegations (docs/contrato-suplencias.md §5): between two instants, one
 * account (the substitute) stands in for another (the principal). Rows are
 * never deleted: a revocation keeps the row with `status = revoked`.
 *
 * Accounts are `{tenant_id, oid}` in lower case. Instants are stored in UTC
 * (App\Delegations\UtcDateTime), not in the app time zone.
 *
 * `delegation_sequence` is the single counter row of the global `seq`: every
 * write locks it with SELECT … FOR UPDATE in its own transaction
 * (App\Delegations\DelegationSequence). Index names are explicit and short:
 * MariaDB refuses names longer than 64 characters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delegations', function (Blueprint $table) {
            // `dlg_` + a ULID.
            $table->string('id', 30)->primary();
            $table->string('principal_tenant_id', 36);
            $table->string('principal_oid', 36);
            $table->string('substitute_tenant_id', 36);
            $table->string('substitute_oid', 36);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 16);
            $table->string('created_by_tenant_id', 36);
            $table->string('created_by_oid', 36);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->dateTime('revoked_at')->nullable();
            $table->string('revoked_by_tenant_id', 36)->nullable();
            $table->string('revoked_by_oid', 36)->nullable();
            $table->string('revoked_via', 16)->nullable();
            $table->unsignedBigInteger('seq');

            $table->unique('seq', 'delegations_seq_unique');
            $table->index(['principal_tenant_id', 'principal_oid', 'status'], 'delegations_principal_index');
            $table->index(['substitute_tenant_id', 'substitute_oid', 'status'], 'delegations_substitute_index');
        });

        Schema::create('delegation_sequence', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            // The highest `seq` handed out; 0 before the first write.
            $table->unsignedBigInteger('last_seq');
            // Rows with a `seq` up to this one were purged (contract §7.5):
            // an older cursor answers 410. The portal does not purge in
            // 0.1.x, so it stays 0.
            $table->unsignedBigInteger('purged_through');
        });

        DB::table('delegation_sequence')->insert(['id' => 1, 'last_seq' => 0, 'purged_through' => 0]);
    }

    public function down(): void
    {
        Schema::dropIfExists('delegation_sequence');
        Schema::dropIfExists('delegations');
    }
};
