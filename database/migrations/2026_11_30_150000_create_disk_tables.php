<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Диск как в Битрикс24 (App\Support\Disk):
 * - disk_storages — диски: личный у сотрудника (user), общий диск
 *   компании (common), диски отделов (dept) и групп (group);
 * - disk_objects — папки и файлы деревом; path — цепочка id предков
 *   «/1/5/9/» (права по наследству и перенос без рекурсии); удалённое
 *   лежит в корзине (deleted_at), у вложенных trashed_with — что удалили
 *   целиком, чтобы восстановить разом;
 * - disk_versions — версии файла, содержимое лежит по хешу
 *   (storage/app/private/disk/ab/cd/<sha256>): копия файла места не ест;
 * - disk_rights — доступ к диску или папке: кому (user, dept, role, all)
 *   и уровень read / edit / full (full — ещё и раздавать доступ);
 * - disk_links — внешние ссылки на файл или папку (по желанию с паролем
 *   и сроком).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disk_storages', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 8);
            $table->string('name', 200);
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('root_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('bitrix_id')->nullable()->unique();
            $table->timestamps();
            $table->index(['kind', 'user_id']);
        });

        Schema::create('disk_objects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storage_id')->constrained('disk_storages')->cascadeOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable()->index();
            $table->string('path', 1000)->default('/');
            $table->string('type', 6);
            $table->string('name', 255);
            $table->string('search', 255);
            $table->unsignedBigInteger('size')->default(0);
            $table->string('mime', 128)->nullable();
            $table->unsignedBigInteger('version_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deleted_at')->nullable()->index();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('trashed_with')->nullable()->index();
            $table->unsignedBigInteger('bitrix_id')->nullable()->unique();
            $table->timestamps();
            $table->index(['storage_id', 'path']);
            $table->index('search');
        });

        Schema::create('disk_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('object_id')->constrained('disk_objects')->cascadeOnDelete();
            $table->string('path', 300)->index();
            $table->string('sha256', 64)->nullable()->index();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('mime', 128)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('disk_rights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storage_id')->constrained('disk_storages')->cascadeOnDelete();
            /* Папка или файл; null — весь диск. */
            $table->unsignedBigInteger('object_id')->nullable()->index();
            $table->string('subject', 8);
            $table->string('subject_id', 40)->default('');
            $table->string('level', 5);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['subject', 'subject_id']);
            $table->unique(['storage_id', 'object_id', 'subject', 'subject_id']);
        });

        Schema::create('disk_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('object_id')->constrained('disk_objects')->cascadeOnDelete();
            $table->string('token', 40)->unique();
            $table->string('password')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('downloads')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        /* Загрузка по частям: файл больше лимита PHP на запрос. */
        Schema::create('disk_uploads', function (Blueprint $table) {
            $table->id();
            $table->string('token', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('folder_id');
            $table->string('name', 255);
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('received')->default(0);
            $table->unsignedBigInteger('replace_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disk_uploads');
        Schema::dropIfExists('disk_links');
        Schema::dropIfExists('disk_rights');
        Schema::dropIfExists('disk_versions');
        Schema::dropIfExists('disk_objects');
        Schema::dropIfExists('disk_storages');
    }
};
