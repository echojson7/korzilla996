<!-- Комментарии записи ленты: ответы на комментарий (одним уровнем, как в
     Битрикс24), реакции, файлы, правка своих. Внизу — поле комментария с
     упоминаниями @Имя. -->
<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { Paperclip, Reply, Pencil, Trash2, X, SendHorizontal, Loader2 } from "@lucide/vue";
import ChatFace from "../messenger/ChatFace.vue";
import MarkdownField from "../editor/MarkdownField.vue";
import RichText from "./RichText.vue";
import FileList from "./FileList.vue";
import ReactionButton from "./ReactionButton.vue";
import { person } from "../../lib/messenger";
import { href } from "../../lib/router";
import { toast } from "../../lib/toast";
import { addComment, deleteComment, fetchComments, reactComment, updateComment, uploadFeedFile, when, type FeedComment, type FeedFile, type FeedPost } from "../../lib/feed";

const props = defineProps<{ post: FeedPost; focus?: number }>();
const emit = defineEmits<{ changed: [] }>();

const all = ref<FeedComment[] | null>(null);
const loadingAll = ref(false);
const items = computed(() => all.value ?? props.post.commentItems);
const hidden = computed(() => Math.max(0, props.post.comments - items.value.length));

/* Ответы — под своим комментарием; ответ на ответ — туда же. */
const tree = computed(() => {
  const byId = new Map(items.value.map((one) => [one.id, one]));
  const rootOf = (one: FeedComment): number => {
    let cur = one;
    for (let i = 0; i < 20 && cur.parentId && byId.has(cur.parentId); i++) cur = byId.get(cur.parentId)!;
    return cur.id;
  };
  const roots: { one: FeedComment; replies: FeedComment[] }[] = [];
  const at = new Map<number, { one: FeedComment; replies: FeedComment[] }>();
  for (const one of items.value) {
    const root = rootOf(one);
    if (root === one.id) {
      const node = { one, replies: [] as FeedComment[] };
      roots.push(node);
      at.set(one.id, node);
    } else at.get(root)?.replies.push(one);
  }
  return roots;
});

async function showAll() {
  loadingAll.value = true;
  try {
    all.value = await fetchComments(props.post.id);
  } catch (error) {
    toast(error instanceof Error ? error.message : "Не загрузилось", "danger");
  } finally {
    loadingAll.value = false;
  }
}
/* Запись обновилась (новый комментарий у кого-то) — полный список тоже. */
watch(() => [props.post.comments, props.post.commentItems.map((c) => `${c.id}:${c.editedAt}:${c.reactions.total}`).join()], () => {
  if (all.value) showAll();
});

/* ---------- Поле комментария ---------- */
const body = ref("");
const replyTo = ref<FeedComment | null>(null);
const files = ref<FeedFile[]>([]);
const uploading = ref(0);
const sending = ref(false);
const editorKey = ref(0);
const fileInput = ref<HTMLInputElement | null>(null);
const box = ref<HTMLElement | null>(null);

function reply(one: FeedComment) {
  replyTo.value = one;
  const name = person(one.userId)?.name;
  if (name && !body.value.includes(`@${name}`)) {
    body.value = `@${name} ${body.value}`.trimEnd() + " ";
    editorKey.value++;
  }
  box.value?.scrollIntoView({ block: "nearest", behavior: "smooth" });
}
async function pick(event: Event) {
  const input = event.target as HTMLInputElement;
  for (const file of [...(input.files ?? [])]) {
    uploading.value++;
    try {
      files.value.push(await uploadFeedFile(file));
    } catch (error) {
      toast(error instanceof Error ? error.message : "Файл не загрузился", "danger");
    } finally {
      uploading.value--;
    }
  }
  input.value = "";
}
async function send() {
  const text = body.value.trim();
  if ((!text && !files.value.length) || sending.value || uploading.value) return;
  sending.value = true;
  try {
    const saved = await addComment(props.post.id, text, replyTo.value?.id ?? null, files.value.map((f) => f.id));
    if (all.value) all.value.push(saved);
    body.value = "";
    files.value = [];
    replyTo.value = null;
    editorKey.value++;
    emit("changed");
  } catch (error) {
    toast(error instanceof Error ? error.message : "Не отправилось", "danger");
  } finally {
    sending.value = false;
  }
}

/* ---------- Правка и удаление ---------- */
const editing = ref<number | null>(null);
const editText = ref("");
function startEdit(one: FeedComment) {
  editing.value = one.id;
  editText.value = one.body;
}
async function saveEdit(one: FeedComment) {
  try {
    const saved = await updateComment(one.id, editText.value);
    if (all.value) all.value = all.value.map((c) => (c.id === saved.id ? saved : c));
    editing.value = null;
    emit("changed");
  } catch (error) {
    toast(error instanceof Error ? error.message : "Не сохранилось", "danger");
  }
}
async function remove(one: FeedComment) {
  if (!confirm("Удалить комментарий?")) return;
  try {
    await deleteComment(one.id);
    if (all.value) all.value = all.value.filter((c) => c.id !== one.id);
    emit("changed");
  } catch (error) {
    toast(error instanceof Error ? error.message : "Не удалилось", "danger");
  }
}
async function react(one: FeedComment, emoji: string | null) {
  try {
    const saved = await reactComment(one.id, emoji);
    if (all.value) all.value = all.value.map((c) => (c.id === saved.id ? saved : c));
    emit("changed");
  } catch (error) {
    toast(error instanceof Error ? error.message : "Не получилось", "danger");
  }
}
const name = (id: number | null) => person(id)?.name ?? "Сотрудник";
</script>

<template>
  <div class="border-t border-separator bg-default/40 px-4 pt-2 pb-3">
    <button v-if="hidden" type="button" class="link mb-1 text-sm" :disabled="loadingAll" @click="showAll">
      <Loader2 v-if="loadingAll" class="mr-1 inline size-3.5 animate-spin" />Показать ещё {{ hidden }} {{ hidden === 1 ? "комментарий" : hidden < 5 ? "комментария" : "комментариев" }}
    </button>
    <div v-for="node in tree" :key="node.one.id" class="mt-2">
      <template v-for="one in [node.one, ...node.replies]" :key="one.id">
        <div class="flex gap-2.5 py-1" :class="[one.id !== node.one.id ? 'ml-10' : '', focus === one.id ? 'rounded-xl bg-accent-soft/50' : '']" :id="`feed-comment-${one.id}`">
          <a :href="href('/profile', { id: one.userId })" class="shrink-0"><ChatFace :user="person(one.userId)" size="sm" /></a>
          <div class="min-w-0 flex-1">
            <div class="rounded-2xl bg-surface px-3 py-2 shadow-sm ring-1 ring-black/5">
              <div class="flex items-baseline gap-2">
                <a :href="href('/profile', { id: one.userId })" class="truncate text-sm font-semibold hover:underline">{{ name(one.userId) }}</a>
                <span class="shrink-0 text-xs text-muted">{{ when(one.createdAt) }}<template v-if="one.editedAt"> · изм.</template></span>
              </div>
              <div v-if="editing === one.id" class="mt-1">
                <div class="overflow-hidden rounded-xl border border-separator bg-field">
                  <MarkdownField v-model="editText" mentions autofocus toolbar="never" min-height="44px" placeholder="Комментарий" />
                </div>
                <div class="mt-1.5 flex gap-1.5">
                  <button type="button" class="button button--primary button--sm" @click="saveEdit(one)">Сохранить</button>
                  <button type="button" class="button button--ghost button--sm" @click="editing = null">Отмена</button>
                </div>
              </div>
              <RichText v-else-if="one.body" :text="one.body" :mentions="one.mentions" class="mt-0.5" />
              <FileList v-if="one.files.length" :files="one.files" class="mt-1.5" compact />
            </div>
            <div class="mt-0.5 flex flex-wrap items-center gap-x-3 px-2 text-xs text-muted">
              <ReactionButton :reactions="one.reactions" small @react="(e) => react(one, e)" />
              <button type="button" class="hover:text-foreground" @click="reply(one)"><Reply class="mr-0.5 inline size-3" />Ответить</button>
              <template v-if="one.can.edit && editing !== one.id">
                <button type="button" class="hover:text-foreground" @click="startEdit(one)"><Pencil class="mr-0.5 inline size-3" />Изменить</button>
                <button type="button" class="hover:text-danger" @click="remove(one)"><Trash2 class="mr-0.5 inline size-3" />Удалить</button>
              </template>
            </div>
          </div>
        </div>
      </template>
    </div>

    <div ref="box" class="mt-2 flex gap-2.5">
      <div class="min-w-0 flex-1">
        <p v-if="replyTo" class="mb-1 flex items-center gap-1 text-xs text-muted">
          <Reply class="size-3" /> Ответ {{ name(replyTo.userId) }}
          <button type="button" class="ml-1 hover:text-foreground" aria-label="Не отвечать" @click="replyTo = null"><X class="size-3" /></button>
        </p>
        <div class="overflow-hidden rounded-2xl border border-separator bg-surface focus-within:border-accent">
          <MarkdownField :key="editorKey" v-model="body" mentions toolbar="never" min-height="40px" placeholder="Написать комментарий… (@ — упомянуть)" />
          <div v-if="files.length || uploading" class="flex flex-wrap gap-1.5 px-3 pb-2">
            <span v-for="(f, i) in files" :key="f.id" class="chip chip--sm gap-1">{{ f.name }}<button type="button" aria-label="Убрать файл" @click="files.splice(i, 1)"><X class="size-3" /></button></span>
            <span v-if="uploading" class="chip chip--sm"><Loader2 class="size-3 animate-spin" /> Загрузка…</span>
          </div>
        </div>
      </div>
      <div class="flex shrink-0 flex-col gap-1 self-end">
        <button type="button" class="button button--ghost button--sm button--icon-only" aria-label="Прикрепить файл" title="Прикрепить файл" @click="fileInput?.click()"><Paperclip class="size-4" /></button>
        <button type="button" class="button button--primary button--sm button--icon-only" aria-label="Отправить" title="Отправить" :disabled="sending || !!uploading" @click="send"><SendHorizontal class="size-4" /></button>
      </div>
      <input ref="fileInput" type="file" multiple class="hidden" @change="pick" />
    </div>
  </div>
</template>
