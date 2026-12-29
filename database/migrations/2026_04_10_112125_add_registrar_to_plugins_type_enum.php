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
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE plugins MODIFY type ENUM('provisioning', 'gateway', 'module', 'registrar') NOT NULL");
            return;
        }

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE plugins DROP CONSTRAINT IF EXISTS plugins_type_check');
            DB::statement("ALTER TABLE plugins ADD CONSTRAINT plugins_type_check CHECK (type IN ('provisioning', 'gateway', 'module', 'registrar'))");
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

        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE plugins MODIFY type ENUM('provisioning', 'gateway', 'module') NOT NULL");
            return;
        }

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE plugins DROP CONSTRAINT IF EXISTS plugins_type_check');
            DB::statement("ALTER TABLE plugins ADD CONSTRAINT plugins_type_check CHECK (type IN ('provisioning', 'gateway', 'module'))");
            return;
        }

        Schema::table('plugins', function (Blueprint $table) {
            $table->enum('type', ['provisioning', 'gateway', 'module'])->change();
        });
    }
};
