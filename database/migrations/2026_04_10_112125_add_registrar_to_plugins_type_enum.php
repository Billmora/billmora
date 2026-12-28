<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE plugins MODIFY type ENUM('provisioning', 'gateway', 'module', 'registrar') NOT NULL");
            return;
        }

        Schema::table('plugins', function (Blueprint $table) {
            $table->enum('type', ['provisioning', 'gateway', 'module', 'registrar'])->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('plugins')->where('type', 'registrar')->delete();

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE plugins MODIFY type ENUM('provisioning', 'gateway', 'module') NOT NULL");
            return;
        }

        Schema::table('plugins', function (Blueprint $table) {
            $table->enum('type', ['provisioning', 'gateway', 'module'])->change();
        });
    }
};
