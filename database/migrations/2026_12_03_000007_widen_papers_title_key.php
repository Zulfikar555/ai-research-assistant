<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * title_key sepanjang 64 karakter terlalu pendek: judul paper nyata
     * yang dinormalisasi (huruf+angka saja) dengan mudah melewatinya,
     * mis. "Temperature mapping of operating nanoscale devices by
     * scanning probe thermometry" -> 74 karakter -> save paper gagal
     * dengan SQLSTATE 22001 (Data too long for column 'title_key').
     * Dilebarkan ke 500 karakter (masih aman untuk index utf8mb4).
     * SQLite tidak menegakkan batas VARCHAR, jadi pernyataan ini
     * hanya dijalankan di MySQL.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `papers` MODIFY `title_key` VARCHAR(500) NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `papers` MODIFY `title_key` VARCHAR(64) NULL');
        }
    }
};
