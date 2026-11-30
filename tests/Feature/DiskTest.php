<?php

namespace Tests\Feature;

use App\Models\DiskObject;
use App\Models\DiskVersion;
use App\Models\User;
use App\Support\Disk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DiskTest extends TestCase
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

    private function home(User $user): array
    {
        return $this->actingAs($user)->getJson('/api/disk/home')->assertOk()->json('data');
    }

    private function rootOf(User $user, string $kind = 'user'): int
    {
        return collect($this->home($user)['storages'])->firstWhere('kind', $kind)['rootId'];
    }

    public function test_folders_upload_versions_move_trash_restore(): void
    {
        $anna = $this->user('Анна Иванова');
        $root = $this->rootOf($anna);
        $folder = $this->actingAs($anna)->postJson("/api/disk/folders/{$root}/folders", ['name' => 'Отчёты'])->assertCreated()->json('data.id');
        $this->postJson("/api/disk/folders/{$folder}/files", ['files' => [UploadedFile::fake()->createWithContent('план.txt', 'первая')]])->assertCreated();
        $file = $this->postJson("/api/disk/folders/{$folder}/files", ['files' => [UploadedFile::fake()->createWithContent('план.txt', 'вторая версия')]])->assertCreated()->json('data.0.id');
        $this->assertSame(1, DiskObject::query()->where('parent_id', $folder)->count());
        $this->assertSame(2, DiskVersion::query()->where('object_id', $file)->count());
        $this->get("/api/disk/objects/{$file}/download")->assertOk();
        $this->assertSame('вторая версия', file_get_contents(Storage::disk('local')->path(DiskVersion::query()->find(DiskObject::find($file)->version_id)->path)));

        $other = $this->postJson("/api/disk/folders/{$root}/folders", ['name' => 'Архив'])->json('data.id');
        $this->postJson('/api/disk/move', ['ids' => [$folder], 'target_id' => $other])->assertOk();
        $this->assertSame("/{$root}/{$other}/{$folder}/", DiskObject::find($file)->path);
        $this->postJson('/api/disk/move', ['ids' => [$other], 'target_id' => $folder])->assertStatus(422);

        $this->postJson('/api/disk/trash', ['ids' => [$other]])->assertNoContent();
        $this->assertNotNull(DiskObject::find($file)->deleted_at);
        $this->assertSame([$other], collect($this->getJson('/api/disk/trash')->json('data'))->pluck('id')->all());
        $this->postJson('/api/disk/trash/restore', ['ids' => [$other]])->assertOk();
        $this->assertNull(DiskObject::find($file)->deleted_at);

        $this->assertSame('план.txt', $this->getJson('/api/disk/search?q=ПЛАН')->json('data.0.name'));
        $this->postJson('/api/disk/trash', ['ids' => [$other]]);
        $this->postJson('/api/disk/trash/delete', ['ids' => [$other]])->assertNoContent();
        $this->assertSame(0, DiskVersion::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('disk'));
    }

    public function test_personal_disk_is_private_until_shared(): void
    {
        $anna = $this->user('Анна Иванова');
        $boris = $this->user('Борис Петров');
        $root = $this->rootOf($anna);
        $folder = $this->actingAs($anna)->postJson("/api/disk/folders/{$root}/folders", ['name' => 'Общая'])->json('data.id');
        $this->actingAs($boris)->getJson("/api/disk/folders/{$folder}")->assertForbidden();
        $this->actingAs($anna)->putJson("/api/disk/objects/{$folder}/rights", ['rights' => [['subject' => 'user', 'id' => (string) $boris->id, 'level' => 'read']]])->assertOk();
        $this->actingAs($boris)->getJson("/api/disk/folders/{$folder}")->assertOk()->assertJsonPath('data.folder.level', 'read');
        $this->postJson("/api/disk/folders/{$folder}/folders", ['name' => 'Нельзя'])->assertForbidden();
        $this->assertSame([$folder], collect($this->getJson('/api/disk/shared')->json('data'))->pluck('id')->all());
        $this->getJson("/api/disk/folders/{$root}")->assertForbidden();
    }

    public function test_common_and_department_disks(): void
    {
        $anna = $this->user('Анна Иванова', 'staff', 'Продажи');
        $vera = $this->user('Вера Сидорова', 'staff', 'Бухгалтерия');
        $kinds = collect($this->home($anna)['storages'])->pluck('kind')->all();
        $this->assertSame(['user', 'common', 'dept'], $kinds);
        $dept = $this->rootOf($anna, 'dept');
        $this->actingAs($anna)->postJson("/api/disk/folders/{$dept}/folders", ['name' => 'Сделки'])->assertCreated();
        $this->actingAs($vera)->getJson("/api/disk/folders/{$dept}")->assertForbidden();
        $common = $this->rootOf($vera, 'common');
        $this->actingAs($vera)->postJson("/api/disk/folders/{$common}/folders", ['name' => 'Регламенты'])->assertCreated();
    }

    public function test_chunked_upload_and_public_link(): void
    {
        $anna = $this->user('Анна Иванова');
        $root = $this->rootOf($anna);
        $data = str_repeat('x', 1000);
        $token = $this->actingAs($anna)->postJson('/api/disk/uploads', ['folder_id' => $root, 'name' => 'big.bin', 'size' => 1000])->assertCreated()->json('data.token');
        $this->call('POST', "/api/disk/uploads/{$token}?offset=0", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], substr($data, 0, 600))->assertOk()->assertJsonPath('data.received', 600);
        $id = $this->call('POST', "/api/disk/uploads/{$token}?offset=600", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], substr($data, 600))->assertOk()->json('data.object.id');
        $this->assertSame(1000, DiskObject::find($id)->size);

        $url = $this->postJson("/api/disk/objects/{$id}/links", ['password' => 'тайна'])->assertCreated()->json('data.url');
        $path = parse_url($url, PHP_URL_PATH);
        auth()->logout();
        $this->get($path)->assertOk()->assertSee('паролем');
        $this->get($path.'/'.$id.'/download')->assertForbidden();
        $this->post($path, ['password' => 'тайна'])->assertRedirect();
        $this->get($path.'/'.$id.'/download')->assertOk();
    }

    public function test_attachments_from_tasks_can_be_saved_to_disk(): void
    {
        $anna = $this->user('Анна Иванова');
        $task = $this->actingAs($anna)->postJson('/api/tasks', ['title' => 'Отчёт'])->json('data.id');
        $this->postJson("/api/tasks/{$task}/files", ['files' => [UploadedFile::fake()->createWithContent('акт.pdf', '%PDF-1.4')]]);
        $rows = $this->getJson('/api/disk/attachments?kind=tasks')->assertOk()->json('data.rows');
        $this->assertSame('акт.pdf', $rows[0]['name']);
        $this->postJson('/api/disk/attachments/save', ['kind' => 'tasks', 'id' => $rows[0]['id']])->assertCreated()->assertJsonPath('data.name', 'акт.pdf');
        $this->assertSame(1, DiskObject::query()->where('type', 'file')->count());
        $this->assertTrue(Disk::level($anna, Disk::personal($anna)) === 3);
    }
}
