<?php

namespace Tests\Feature;

use App\Models\ChatMember;
use App\Models\DiskRight;
use App\Models\DiskStorage;
use App\Models\Message;
use App\Models\User;
use App\Models\Workgroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FeedGroupsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function user(string $name, string $role = 'staff', ?string $department = null): User
    {
        return User::query()->create(['name' => $name, 'email' => mb_strtolower(str_replace(' ', '.', $name)).'@k.ru', 'password' => 'secret-pass-123', 'role' => $role, 'department' => $department, 'is_active' => true]);
    }

    private function feed(User $user, array $query = []): array
    {
        return $this->actingAs($user)->getJson('/api/feed?'.http_build_query($query))->assertOk()->json('data.posts');
    }

    public function test_targets_limit_who_sees_a_post(): void
    {
        $anna = $this->user('Анна Петрова', 'staff', 'Продажи');
        $boris = $this->user('Борис Смирнов', 'staff', 'Продажи');
        $vera = $this->user('Вера Котова', 'staff', 'Склад');
        $owner = $this->user('Олег Главный', 'owner');

        $all = $this->actingAs($anna)->postJson('/api/feed', ['body' => 'Всем привет', 'targets' => [['kind' => 'all']]])->assertCreated()->json('data.id');
        $dept = $this->actingAs($anna)->postJson('/api/feed', ['body' => 'Только продажам', 'targets' => [['kind' => 'dept', 'id' => $anna->department_id]]])->assertCreated()->json('data.id');
        $direct = $this->actingAs($anna)->postJson('/api/feed', ['body' => 'Вере лично', 'targets' => [['kind' => 'user', 'id' => $vera->id]]])->assertCreated()->json('data.id');

        $this->assertEqualsCanonicalizing([$all, $dept], array_column($this->feed($boris), 'id'));
        $this->assertEqualsCanonicalizing([$all, $direct], array_column($this->feed($vera), 'id'));
        $this->assertCount(3, $this->feed($owner));
        $this->actingAs($boris)->getJson("/api/feed/{$direct}")->assertForbidden();
        $this->actingAs($boris)->postJson("/api/feed/{$direct}/comments", ['body' => 'хак'])->assertForbidden();
        $this->actingAs($boris)->patchJson("/api/feed/{$all}", ['body' => 'чужое'])->assertForbidden();
    }

    public function test_comments_reactions_mentions_announcement_poll_thanks(): void
    {
        $anna = $this->user('Анна Петрова');
        $boris = $this->user('Борис Смирнов');

        $post = $this->actingAs($anna)->postJson('/api/feed', ['type' => 'announcement', 'title' => 'Важно', 'body' => 'Читаем, @Борис Смирнов', 'targets' => [['kind' => 'all']]])->assertCreated()->json('data');
        $this->assertSame([['id' => $boris->id, 'name' => 'Борис Смирнов']], $post['mentions']);
        /* Упомянутому — уведомление. */
        $this->assertTrue(Message::query()->where('body', 'like', '%упоминает вас в ленте%')->exists());

        $c1 = $this->actingAs($boris)->postJson("/api/feed/{$post['id']}/comments", ['body' => 'Прочитал'])->assertCreated()->json('data.id');
        $this->actingAs($anna)->postJson("/api/feed/{$post['id']}/comments", ['body' => 'Спасибо', 'parent_id' => $c1])->assertCreated()->assertJsonPath('data.parentId', $c1);
        $this->actingAs($boris)->postJson("/api/feed/{$post['id']}/react", ['emoji' => '👍'])->assertOk()->assertJsonPath('data.reactions.mine', '👍');
        $this->actingAs($anna)->postJson("/api/feed/comments/{$c1}/react", ['emoji' => '❤️'])->assertOk()->assertJsonPath('data.reactions.total', 1);
        $this->actingAs($boris)->postJson("/api/feed/{$post['id']}/read")->assertOk()->assertJsonPath('data.read', true)->assertJsonPath('data.readCount', 1);
        $one = $this->actingAs($anna)->getJson("/api/feed/{$post['id']}")->assertOk()->json('data');
        $this->assertSame(2, $one['comments']);
        $this->assertCount(2, $one['commentItems']);

        $poll = $this->actingAs($anna)->postJson('/api/feed', ['type' => 'poll', 'body' => 'Куда идём?', 'options' => ['Кино', 'Боулинг', ''], 'targets' => [['kind' => 'all']]])->assertCreated()->json('data');
        $this->assertCount(2, $poll['poll']['options']);
        [$a, $b] = array_column($poll['poll']['options'], 'id');
        $this->actingAs($boris)->postJson("/api/feed/{$poll['id']}/vote", ['options' => [$a, $b]])->assertStatus(422);
        $this->actingAs($boris)->postJson("/api/feed/{$poll['id']}/vote", ['options' => [$b]])->assertOk()->assertJsonPath('data.poll.options.1.votes', 1)->assertJsonPath('data.poll.mine', [$b]);

        $thanks = $this->actingAs($anna)->postJson('/api/feed', ['type' => 'thanks', 'badge' => 'cup', 'thanks' => [$boris->id], 'body' => 'За помощь', 'targets' => [['kind' => 'all']]])->assertCreated()->json('data');
        $this->assertSame(['badge' => 'cup', 'users' => [$boris->id]], $thanks['thanks']);
        $this->assertSame([$thanks['id']], array_column($this->feed($boris, ['filter' => 'thanks']), 'id'));
        $this->assertSame([$post['id']], array_column($this->feed($boris, ['filter' => 'announcements']), 'id'));

        $this->actingAs($anna)->deleteJson("/api/feed/{$poll['id']}")->assertNoContent();
        $this->assertCount(2, $this->feed($boris));
    }

    public function test_files_and_paging(): void
    {
        $anna = $this->user('Анна Петрова');
        $file = $this->actingAs($anna)->post('/api/feed/files', ['file' => UploadedFile::fake()->create('план.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->json('data');
        $post = $this->actingAs($anna)->postJson('/api/feed', ['body' => 'С файлом', 'file_ids' => [$file['id']], 'targets' => [['kind' => 'all']]])->assertCreated()->json('data');
        $this->assertSame('план.pdf', $post['files'][0]['name']);
        $this->actingAs($anna)->get('/api/'.$post['files'][0]['url'])->assertOk();
        for ($i = 0; $i < 25; $i++) {
            $this->actingAs($anna)->postJson('/api/feed', ['body' => "Запись {$i}", 'targets' => [['kind' => 'all']]])->assertCreated();
        }
        $page = $this->actingAs($anna)->getJson('/api/feed')->assertOk()->json('data');
        $this->assertCount(20, $page['posts']);
        $this->assertTrue($page['more']);
        $next = $this->actingAs($anna)->getJson('/api/feed?before='.end($page['posts'])['id'])->assertOk()->json('data');
        $this->assertCount(6, $next['posts']);
        $this->assertFalse($next['more']);
    }

    public function test_groups_membership_chat_disk_feed_and_tasks(): void
    {
        $anna = $this->user('Анна Петрова');
        $boris = $this->user('Борис Смирнов');
        $vera = $this->user('Вера Котова');

        $group = $this->actingAs($anna)->postJson('/api/groups', ['name' => 'Сайт 2.0', 'is_open' => false, 'is_project' => true, 'date_start' => '2026-12-01', 'date_finish' => '2027-02-01', 'members' => [$boris->id]])
            ->assertCreated()->json('data');
        $this->assertSame('owner', $group['role']);
        $this->assertSame(2, $group['members']);
        $this->assertNotNull($group['chatId']);
        $this->assertTrue(ChatMember::query()->where('chat_id', $group['chatId'])->where('user_id', $boris->id)->exists());
        $disk = DiskStorage::query()->where('group_id', $group['id'])->firstOrFail();
        $this->assertSame('edit', DiskRight::query()->where('storage_id', $disk->id)->where('subject_id', (string) $boris->id)->value('level'));

        /* Закрытая группа: Вера — заявка, Анна одобряет. */
        $this->actingAs($vera)->postJson("/api/groups/{$group['id']}/join")->assertOk()->assertJsonPath('data.role', 'request');
        $this->assertFalse(ChatMember::query()->where('chat_id', $group['chatId'])->where('user_id', $vera->id)->exists());
        $this->actingAs($vera)->getJson('/api/feed?group='.$group['id'])->assertForbidden();
        $this->actingAs($anna)->patchJson("/api/groups/{$group['id']}/members/{$vera->id}", ['role' => 'member'])->assertOk();
        $this->assertTrue(ChatMember::query()->where('chat_id', $group['chatId'])->where('user_id', $vera->id)->exists());

        /* Запись в группу видят только участники. */
        $outsider = $this->user('Гена Чужой');
        $postId = $this->actingAs($boris)->postJson('/api/feed', ['body' => 'Созвон в 11', 'targets' => [['kind' => 'group', 'id' => $group['id']]]])->assertCreated()->json('data.id');
        $this->actingAs($outsider)->postJson('/api/feed', ['body' => 'Влезу', 'targets' => [['kind' => 'group', 'id' => $group['id']]]])->assertForbidden();
        $this->assertSame([$postId], array_column($this->feed($vera, ['group' => $group['id']]), 'id'));
        $this->assertSame([], $this->feed($outsider));

        /* Задача группы видна участникам группы. */
        $taskId = $this->actingAs($anna)->postJson('/api/tasks', ['title' => 'Макет главной', 'group_id' => $group['id']])->assertCreated()->json('data.id');
        $this->actingAs($outsider)->postJson('/api/tasks', ['title' => 'Чужая', 'group_id' => $group['id']])->assertForbidden();
        $this->actingAs($vera)->getJson("/api/tasks/{$taskId}")->assertOk()->assertJsonPath('data.groupId', $group['id']);
        $this->assertSame([$taskId], array_column($this->actingAs($vera)->getJson('/api/tasks?group='.$group['id'])->assertOk()->json('data.tasks'), 'id'));
        $this->actingAs($outsider)->getJson("/api/tasks/{$taskId}")->assertForbidden();

        /* Выход: из чата и с диска. */
        $this->actingAs($boris)->postJson("/api/groups/{$group['id']}/leave")->assertOk();
        $this->assertFalse(ChatMember::query()->where('chat_id', $group['chatId'])->where('user_id', $boris->id)->exists());
        $this->assertFalse(DiskRight::query()->where('storage_id', $disk->id)->where('subject_id', (string) $boris->id)->exists());
        $this->actingAs($anna)->postJson("/api/groups/{$group['id']}/leave")->assertStatus(422);

        /* Скрытую закрытую группу посторонний не видит. */
        $this->actingAs($anna)->patchJson("/api/groups/{$group['id']}", ['is_visible' => false, 'name' => 'Сайт 3.0'])->assertOk();
        $this->assertSame('Сайт 3.0', \App\Models\Chat::query()->find($group['chatId'])->title);
        $this->assertSame([], $this->actingAs($outsider)->getJson('/api/groups')->assertOk()->json('data.groups'));
        $this->actingAs($outsider)->getJson("/api/groups/{$group['id']}")->assertForbidden();

        $this->actingAs($anna)->deleteJson("/api/groups/{$group['id']}")->assertNoContent();
        $this->assertNull(Workgroup::query()->find($group['id']));
    }

    public function test_bitrix_bbcode_becomes_markdown(): void
    {
        $md = \App\Support\Bitrix\ImportFeed::markdown("[P][B]Новый год! [/B][/P]\r\n[B]Голосуем!\n[/B][LIST][*]раз[*]два[/LIST] [USER=5]Иван Петров[/USER] [URL=https://x.ru]сайт[/URL] [DISK FILE ID=n12] &amp; [QUOTE]цитата[/QUOTE]");
        $this->assertStringContainsString('**Новый год!**', $md);
        $this->assertStringContainsString('**Голосуем!**', $md);
        $this->assertStringContainsString("- раз\n- два", $md);
        $this->assertStringContainsString('@Иван Петров [сайт](https://x.ru)', $md);
        $this->assertStringContainsString('> цитата', $md);
        $this->assertStringNotContainsString('DISK', $md);
    }
}
