<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('province', 100)->nullable()->after('role');
            $table->string('city_municipality', 100)->nullable()->after('province');
            $table->string('barangay', 100)->nullable()->after('city_municipality');
            $table->string('middle_name', 100)->nullable()->after('barangay');
            $table->string('suffix', 20)->nullable()->after('middle_name');
            $table->string('religion', 100)->nullable()->after('suffix');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'province',
                'city_municipality',
                'barangay',
                'middle_name',
                'suffix',
                'religion',
            ]);
        });
    }
};
