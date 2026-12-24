<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            // Name der KI-Anwendung, über die gebucht wurde. Leer heißt:
            // Buchung in der Weboberfläche.
            $table->string('mcp_client', 255)->nullable()->after('user_id');
            $table->uuid('idempotency_key')->nullable()->after('mcp_client');

            // Der Schlüssel steht absichtlich vorn. Begänne der Index mit
            // user_id, würde MySQL den Index des Fremdschlüssels ersetzen,
            // und down() könnte den Unique-Index nicht mehr entfernen.
            $table->unique(['idempotency_key', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key', 'user_id']);
            $table->dropColumn(['mcp_client', 'idempotency_key']);
        });
    }
};
