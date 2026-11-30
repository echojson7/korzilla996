<?php

use App\Support\Requests\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Заявки, как процессы-заявки Битрикс24 (отпуск, командировка, выдача
 * наличных, счёт на оплату, исходящие документы).
 *
 * request_types    — типы: поля формы и маршрут согласования (JSON), кто
 *                    «директор», «бухгалтер» и т. п. (roles) — правятся
 *                    из настроек раздела;
 * request_items    — сами заявки: автор, отдел автора, статус, значения полей;
 * request_steps    — маршрут заявки, развёрнутый при отправке (кто именно
 *                    согласует, какой шаг сейчас);
 * request_approvals — кто на шаге и что решил (по ней — «на согласовании у меня»);
 * request_events   — история действий;
 * request_files    — файлы полей.
 *
 * У отдела появляется руководитель (head_id): по нему маршрут находит
 * «начальника», как GetUserActivity boss в Битриксе.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->foreignId('head_id')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('request_types', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('title', 120);
            $table->string('description', 500)->nullable();
            $table->string('icon', 40)->nullable();
            $table->unsignedInteger('sort')->default(500);
            $table->boolean('is_active')->default(true);
            $table->json('fields');
            $table->json('route');
            $table->json('roles')->nullable();
            $table->string('title_template', 300)->nullable();
            $table->unsignedInteger('bitrix_iblock_id')->nullable();
            $table->timestamps();
        });

        Schema::create('request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('type_id')->constrained('request_types')->cascadeOnDelete();
            $table->string('title', 300);
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->string('stage', 200)->nullable();
            $table->json('values');
            $table->string('external_id', 40)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['author_id', 'status']);
            $table->index(['department_id', 'status']);
            $table->index(['type_id', 'status']);
            $table->unique(['type_id', 'external_id']);
        });

        Schema::create('request_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('request_items')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('title', 200);
            $table->string('kind', 20);
            $table->string('mode', 10)->default('any');
            $table->string('on_reject', 10)->default('reject');
            $table->json('fields')->nullable();
            $table->string('status', 20)->default('waiting');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['request_id', 'position']);
        });

        Schema::create('request_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('request_items')->cascadeOnDelete();
            $table->foreignId('step_id')->constrained('request_steps')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('decision', 20)->nullable();
            $table->text('comment')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'decision']);
            $table->index('step_id');
            $table->index('request_id');
        });

        Schema::create('request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('request_items')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 30);
            $table->text('comment')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index('request_id');
        });

        Schema::create('request_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('request_items')->cascadeOnDelete();
            $table->string('field', 40);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 255);
            $table->string('path', 255)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('mime', 120)->nullable();
            $table->string('external_url', 500)->nullable();
            $table->timestamps();
            $table->index('request_id');
        });

        Catalog::seed();
    }

    public function down(): void
    {
        Schema::dropIfExists('request_files');
        Schema::dropIfExists('request_events');
        Schema::dropIfExists('request_approvals');
        Schema::dropIfExists('request_steps');
        Schema::dropIfExists('request_items');
        Schema::dropIfExists('request_types');
        Schema::table('departments', fn (Blueprint $table) => $table->dropConstrainedForeignId('head_id'));
    }
};
