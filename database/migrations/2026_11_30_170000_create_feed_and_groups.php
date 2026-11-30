<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Живая лента и группы (проекты), как в Битрикс24.
 *
 * Группы: workgroups — сама группа (открытая — вступают без одобрения,
 * видимая — есть в общем списке; проект — с датами), у неё свой чат
 * (chat_id, chats.entity = «workgroup:ID») и свой диск
 * (disk_storages.group_id). workgroup_members — участники с ролью
 * owner / moderator / member, а ещё request (сам попросился в закрытую)
 * и invite (позвали, ждём согласия). Задачи группы — tasks.group_id.
 *
 * Лента: feed_posts — записи (message, announcement — важное с отметкой
 * «прочитано», thanks — благодарность, poll — опрос), feed_targets — кому
 * (all — всем, user, dept, group), видимость считается по ним на сервере.
 * Комментарии с ответами (parent_id), реакции на записи и комментарии
 * (одна реакция сотрудника на одно, как лайк в Битриксе), файлы:
 * из Битрикс24 — без содержимого (path пустой, remote_id), качаются при
 * первом открытии.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workgroups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->text('description')->nullable();
            $table->string('avatar')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_open')->default(true);
            $table->boolean('is_visible')->default(true);
            $table->boolean('is_project')->default(false);
            $table->date('date_start')->nullable();
            $table->date('date_finish')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->foreignId('chat_id')->nullable()->constrained('chats')->nullOnDelete();
            $table->unsignedBigInteger('bitrix_id')->nullable()->unique();
            $table->timestamp('activity_at')->nullable();
            $table->timestamps();
        });

        Schema::create('workgroup_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('workgroups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 12);
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['group_id', 'user_id']);
            $table->index(['user_id', 'role']);
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained('workgroups')->nullOnDelete();
            $table->index(['group_id', 'status']);
        });

        Schema::table('disk_storages', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained('workgroups')->nullOnDelete();
        });

        Schema::create('feed_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 16)->default('message');
            $table->string('title', 250)->nullable();
            $table->mediumText('body')->nullable();
            $table->boolean('to_all')->default(false);
            $table->timestamp('important_until')->nullable();
            $table->string('badge', 24)->nullable();
            $table->boolean('poll_multiple')->default(false);
            $table->unsignedInteger('comments_count')->default(0);
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('activity_at')->nullable();
            $table->unsignedBigInteger('bitrix_id')->nullable()->unique();
            $table->timestamps();
            $table->index(['type', 'id']);
            $table->index('author_id');
        });

        Schema::create('feed_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->string('kind', 8);
            $table->unsignedBigInteger('target_id')->default(0);
            $table->unique(['post_id', 'kind', 'target_id']);
            $table->index(['kind', 'target_id', 'post_id']);
        });

        Schema::create('feed_thanks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unique(['post_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('feed_poll_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->string('text', 300);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->index('post_id');
        });

        Schema::create('feed_poll_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->foreignId('option_id')->constrained('feed_poll_options')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['option_id', 'user_id']);
            $table->index(['post_id', 'user_id']);
        });

        Schema::create('feed_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->unsignedBigInteger('bitrix_id')->nullable()->unique();
            $table->timestamps();
            $table->index(['post_id', 'id']);
        });

        Schema::create('feed_reactions', function (Blueprint $table) {
            $table->id();
            /* post или comment */
            $table->string('target', 8);
            $table->unsignedBigInteger('target_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('emoji', 32);
            $table->timestamp('created_at')->nullable();
            $table->unique(['target', 'target_id', 'user_id']);
        });

        Schema::create('feed_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['post_id', 'user_id']);
        });

        Schema::create('feed_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->nullable()->constrained('feed_posts')->cascadeOnDelete();
            $table->foreignId('comment_id')->nullable()->constrained('feed_comments')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            /* Пусто — файл из Битрикс24 ещё не скачан (remote_id). */
            $table->string('path')->default('');
            $table->string('mime', 128)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            /* attached — disk.attachedObject.get, disk — disk.file.get */
            $table->string('remote_source', 12)->nullable();
            $table->string('remote_id', 40)->nullable();
            $table->timestamps();
            $table->index('post_id');
            $table->index('comment_id');
            $table->index('remote_id');
        });
    }

    public function down(): void
    {
        foreach (['feed_files', 'feed_reads', 'feed_reactions', 'feed_comments', 'feed_poll_votes', 'feed_poll_options', 'feed_thanks', 'feed_targets', 'feed_posts'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('disk_storages', fn (Blueprint $table) => $table->dropConstrainedForeignId('group_id'));
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropIndex(['group_id', 'status']);
            $table->dropConstrainedForeignId('group_id');
        });
        Schema::dropIfExists('workgroup_members');
        Schema::dropIfExists('workgroups');
    }
};
