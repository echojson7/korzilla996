<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Обсуждения из Битрикс24 (bitrix:discussions): комментарии и чаты задач,
 * комментарии таймлайна и дела CRM ложатся сообщениями в чаты карточек.
 * messages.external_id — ключ записи в Битриксе («tc:12» — комментарий
 * задачи, «im:5» — сообщение чата, «tl:7» — комментарий таймлайна,
 * «ac:9» — дело), чтобы повтор не плодил дублей. bitrix_files — очередь
 * файлов: тексты переносятся быстро, файлы докачиваются отдельно.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('external_id', 40)->nullable()->unique();
        });

        /* Черновик: всё собранное из Битрикса до раскладки по чатам. Раскладка
           идёт по карточке в порядке времени, чтобы комментарии и дела в чате
           шли вперемешку, как в таймлайне; разложенное удаляется. */
        Schema::create('bitrix_discussion_rows', function (Blueprint $table) {
            $table->id();
            $table->string('entity', 64);
            $table->string('external_id', 40)->unique();
            $table->timestamp('at');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 16);
            $table->mediumText('body')->nullable();
            $table->json('meta')->nullable();
            /* [[источник, id, имя, размер], …] */
            $table->json('files')->nullable();
            $table->index(['entity', 'at']);
        });

        Schema::create('bitrix_files', function (Blueprint $table) {
            $table->id();
            /* message — вложение сообщения, task — файл задачи. */
            $table->string('target', 16);
            $table->unsignedBigInteger('target_id');
            /* disk — disk.file.get, attached — disk.attachedObject.get, url — прямая ссылка. */
            $table->string('source', 16);
            $table->string('source_id', 512);
            $table->string('name')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamp('done_at')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
            $table->unique(['target', 'target_id', 'source', 'source_id']);
            $table->index(['done_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bitrix_files');
        Schema::dropIfExists('bitrix_discussion_rows');
        Schema::table('messages', function (Blueprint $table) {
            $table->dropUnique(['external_id']);
            $table->dropColumn('external_id');
        });
    }
};
