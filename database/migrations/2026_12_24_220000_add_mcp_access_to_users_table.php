<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Werte siehe App\Enums\McpZugriff. Der KI-Zugang ist bewusst
            // standardmäßig aus und wird je Benutzer freigeschaltet.
            $table->string('mcp_access', 10)->default('none')->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('mcp_access');
        });
    }
};
