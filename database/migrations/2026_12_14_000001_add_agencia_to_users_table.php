<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'agencia_id')) {
                $table->unsignedBigInteger('agencia_id')->nullable()->after('puesto');
            }
            if (!Schema::hasColumn('users', 'nombre_agencia')) {
                $table->string('nombre_agencia')->nullable()->after('agencia_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $cols = [];
            if (Schema::hasColumn('users', 'agencia_id')) {
                $cols[] = 'agencia_id';
            }
            if (Schema::hasColumn('users', 'nombre_agencia')) {
                $cols[] = 'nombre_agencia';
            }
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
