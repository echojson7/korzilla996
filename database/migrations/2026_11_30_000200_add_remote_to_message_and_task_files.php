<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Файлы из Битрикс24, которые не скачаны заранее (на сервере мало места):
 * path пустой, а remote_source/remote_id говорят, откуда взять при первом
 * открытии (disk — disk.file.get, attached — disk.attachedObject.get).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['message_files', 'task_files'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('remote_source', 16)->nullable();
                $table->string('remote_id', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['message_files', 'task_files'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['remote_source', 'remote_id']);
            });
        }
    }
};
