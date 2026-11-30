<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Файлы из Битрикс24 переносятся без содержимого: remote — ID файла
 * Диска Б24, path пустой. Содержимое скачивается при первом открытии
 * (App\Support\Disk::ensureContent) или командой bitrix:disk --download.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disk_versions', function (Blueprint $table) {
            $table->unsignedBigInteger('remote')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('disk_versions', fn (Blueprint $table) => $table->dropColumn('remote'));
    }
};
