<!-- Запись живой ленты: автор и адресаты, текст, благодарность, опрос,
     файлы, отметка «прочитано» у объявления, реакции и комментарии. -->
<script setup lang="ts">
import { computed, ref } from "vue";
import { MoreHorizontal, Pencil, Trash2, Megaphone, ChevronRight, Globe, Users, Building2, FolderKanban, MessageSquare, CheckCheck, Eye, BarChart3 } from "@lucide/vue";
import ChatFace from "../messenger/ChatFace.vue";
import Popover from "../Popover.vue";
import Checkbox from "../Checkbox.vue";
import MarkdownField from "../editor/MarkdownField.vue";
import RichText from "./RichText.vue";
import FileList from "./FileList.vue";
import ReactionButton from "./ReactionButton.vue";
import FeedComments from "./FeedComments.vue";
import { person } from "../../lib/messenger";
import { href } from "../../lib/router";
import { toast } from "../../lib/toast";
import { BADGES, deletePost, fetchReaders, markRead, reactPost, updatePost, vote, when, type FeedPost } from "../../lib/feed";

const props = defineProps<{ post: FeedPost; me: number; focusComment?: number; highlight?: boolean }>();
const emit = defineEmits<{ update: [FeedPost]; removed: [number]; refresh: [number] }>();

const author = computed(() => person(props.post.authorId));
const important = computed(() => props.post.type === "announcement" && (!props.post.importantUntil || new Date(props.post.importantUntil) > new Date()));
const long = computed(() => props.post.body.length > 1400 || props.post.body.split("\n").length > 24);
const expanded = ref(false);
const icon = { all: Globe, user: Users, dept: Building2, group: FolderKanban };

async function run<T>(work: () => Promise<T>, done?: (value: T) => void) {
  try {
    const value = await work();
    done?.(value);
  } catch (error) {
    toast(error instanceof Error ? error.message : "Не получилось", "danger");
  }
}
const apply = (fresh: FeedPost) => emit("update", fresh);

/* ---------- Объявление ---------- */
const readers = ref<{ userId: number; at: string | null }[] | null>(null);
const loadReaders = () => run(() => fetchReaders(props.post.id), (list) => (readers.value = list));

/* ---------- Опрос ---------- */
const picked = ref<number[]>([]);
const voted = computed(() => (props.post.poll?.mine.length ?? 0) > 0);
const revote = ref(false);
const showResults = computed(() => voted.value && !revote.value);
const totalVotes = computed(() => props.post.poll?.options.reduce((sum, one) => sum + one.votes, 0) ?? 0);
function choose(id: number) {
  if (props.post.poll?.multiple) picked.value = picked.value.includes(id) ? picked.value.filter((x) => x !== id) : [...picked.value, id];
  else picked.value = [id];
}
const sendVote = (ids: number[]) => run(() => vote(props.post.id, ids), (fresh) => { revote.value = false; picked.value = []; apply(fresh); });

/* ---------- Правка ---------- */
const editing = ref(false);
const editTitle = ref("");
const editBody = ref("");
function startEdit() {
  editTitle.value = props.post.title ?? "";
  editBody.value = props.post.body;
  editing.value = true;
}
const saveEdit = () => run(() => updatePost(props.post.id, { title: editTitle.value || null, body: editBody.value }), (fresh) => { editing.value = false; apply(fresh); });
async function remove() {
  if (!confirm("Удалить запись вместе с комментариями?")) return;
  await run(() => deletePost(props.post.id), () => emit("removed", props.post.id));
}
const name = (id: number | null) => person(id)?.name ?? "Сотрудник";
</script>

<template>
  <article class="sheet overflow-hidden rounded-2xl shadow-surface transition-shadow" :class="[important ? 'ring-2 ring-warning/60' : '', highlight ? 'ring-2 ring-accent' : '']" :id="`feed-post-${post.id}`">
    <div class="px-4 pt-4 pb-2">
      <header class="flex items-start gap-3">
        <a :href="href('/profile', { id: post.authorId })" class="shrink-0"><ChatFace :user="author" size="md" /></a>
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-sm">
            <a :href="href('/profile', { id: post.authorId })" class="font-semibold hover:underline">{{ author?.name ?? "Сотрудник" }}</a>
            <ChevronRight class="size-3.5 text-muted" />
            <span v-if="post.toAll" class="inline-flex items-center gap-1 text-muted"><Globe class="size-3.5" />Всем сотрудникам</span>
            <template v-for="t in post.targets" :key="`${t.kind}:${t.id}`">
              <a v-if="t.kind === 'group'" :href="href('/groups', { open: t.id })" class="inline-flex items-center gap-1 text-accent hover:underline"><FolderKanban class="size-3.5" />{{ t.name ?? "Группа" }}</a>
              <a v-else-if="t.kind === 'user'" :href="href('/profile', { id: t.id })" class="text-muted hover:underline">{{ t.name ?? name(t.id) }}</a>
              <span v-else class="inline-flex items-center gap-1 text-muted"><component :is="icon[t.kind]" class="size-3.5" />{{ t.name ?? "Отдел" }}</span>
            </template>
          </div>
          <p class="mt-0.5 text-xs text-muted">
            <a :href="href('/feed', { post: post.id })" class="hover:underline">{{ when(post.createdAt) }}</a>
            <template v-if="post.editedAt"> · изменено</template>
          </p>
        </div>
        <span v-if="post.type === 'announcement'" class="chip chip--sm chip--warning shrink-0 gap-1"><Megaphone class="size-3" />Объявление</span>
        <span v-else-if="post.type === 'poll'" class="chip chip--sm chip--soft shrink-0 gap-1"><BarChart3 class="size-3" />Опрос</span>
        <Popover v-if="post.can.edit || post.can.delete" align="right" width="w-52">
          <template #trigger="{ toggle }">
            <button type="button" class="button button--ghost button--sm button--icon-only -mt-1 -mr-2 shrink-0" aria-label="Действия с записью" @click="toggle"><MoreHorizontal class="size-4" /></button>
          </template>
          <template #default="{ close }">
            <button v-if="post.can.edit" type="button" class="menu-row" @click="close(); startEdit()"><Pencil class="size-4" /> Изменить</button>
            <button v-if="post.can.delete" type="button" class="menu-row text-danger" @click="close(); remove()"><Trash2 class="size-4" /> Удалить</button>
          </template>
        </Popover>
      </header>

      <div v-if="post.thanks" class="mt-3 flex items-center gap-3 rounded-2xl bg-gradient-to-r from-amber-100 to-orange-50 px-4 py-3 dark:from-amber-950/50 dark:to-orange-950/30">
        <span class="text-4xl leading-none" role="img" :aria-label="BADGES[post.thanks.badge]?.label">{{ BADGES[post.thanks.badge]?.emoji ?? "🙏" }}</span>
        <div class="min-w-0">
          <p class="text-xs font-semibold tracking-wide text-amber-800 uppercase dark:text-amber-300">Благодарность{{ BADGES[post.thanks.badge] && post.thanks.badge !== "thanks" ? ` · ${BADGES[post.thanks.badge].label}` : "" }}</p>
          <div class="mt-1 flex flex-wrap items-center gap-1.5">
            <a v-for="id in post.thanks.users" :key="id" :href="href('/profile', { id })" class="inline-flex items-center gap-1.5 rounded-full bg-white/70 py-0.5 pr-2.5 pl-0.5 text-sm hover:bg-white dark:bg-black/30">
              <ChatFace :user="person(id)" size="xs" />{{ name(id) }}
            </a>
            <span v-if="!post.thanks.users.length" class="text-sm text-muted">получатели не перенесены из Битрикс24</span>
          </div>
        </div>
      </div>

      <div v-if="editing" class="mt-3">
        <input v-model="editTitle" class="input mb-2 w-full" placeholder="Заголовок (необязательно)" aria-label="Заголовок" />
        <div class="overflow-hidden rounded-xl border border-separator bg-field">
          <MarkdownField v-model="editBody" mentions autofocus toolbar="always" min-height="100px" />
        </div>
        <div class="mt-2 flex gap-2">
          <button type="button" class="button button--primary button--sm" @click="saveEdit">Сохранить</button>
          <button type="button" class="button button--ghost button--sm" @click="editing = false">Отмена</button>
        </div>
      </div>
      <template v-else>
        <h3 v-if="post.title" class="mt-3 text-lg leading-snug font-semibold">{{ post.title }}</h3>
        <div v-if="post.body" class="relative mt-2" :class="long && !expanded ? 'max-h-80 overflow-hidden' : ''">
          <RichText :text="post.body" :mentions="post.mentions" class="text-[15px]" />
          <div v-if="long && !expanded" class="absolute inset-x-0 bottom-0 h-16 bg-gradient-to-t from-surface to-transparent" />
        </div>
        <button v-if="long" type="button" class="link mt-1 text-sm" @click="expanded = !expanded">{{ expanded ? "Свернуть" : "Показать полностью" }}</button>
      </template>

      <div v-if="post.poll" class="mt-3 rounded-2xl border border-separator p-3">
        <template v-if="showResults">
          <div v-for="one in post.poll.options" :key="one.id" class="mb-2 last:mb-0">
            <div class="flex items-baseline justify-between gap-2 text-sm">
              <span :class="post.poll.mine.includes(one.id) ? 'font-semibold' : ''">{{ one.text }}<CheckCheck v-if="post.poll.mine.includes(one.id)" class="ml-1 inline size-3.5 text-accent" /></span>
              <span class="shrink-0 text-xs text-muted tabular-nums">{{ one.votes }} · {{ totalVotes ? Math.round((one.votes / totalVotes) * 100) : 0 }}%</span>
            </div>
            <div class="mt-1 h-2 overflow-hidden rounded-full bg-default">
              <div class="h-full rounded-full bg-accent transition-[width]" :style="{ width: `${totalVotes ? (one.votes / totalVotes) * 100 : 0}%` }" />
            </div>
          </div>
          <p class="mt-2 flex items-center gap-3 text-xs text-muted">
            Проголосовали: {{ post.poll.voters }}
            <button type="button" class="link" @click="revote = true; picked = [...post.poll.mine]">Переголосовать</button>
          </p>
        </template>
        <template v-else>
          <p class="mb-2 text-xs text-muted">{{ post.poll.multiple ? "Можно выбрать несколько ответов" : "Один ответ" }}</p>
          <div class="flex flex-col gap-1.5">
            <label v-for="one in post.poll.options" :key="one.id" class="flex cursor-pointer items-center gap-2 rounded-xl px-2 py-1.5 text-sm hover:bg-default">
              <Checkbox v-if="post.poll.multiple" :model-value="picked.includes(one.id)" @update:model-value="choose(one.id)" />
              <input v-else type="radio" :name="`poll-${post.id}`" class="size-4 accent-[var(--accent)]" :checked="picked.includes(one.id)" @change="choose(one.id)" />
              {{ one.text }}
            </label>
          </div>
          <div class="mt-2 flex items-center gap-2">
            <button type="button" class="button button--primary button--sm" :disabled="!picked.length" @click="sendVote(picked)">Голосовать</button>
            <button v-if="voted" type="button" class="button button--ghost button--sm" @click="sendVote([])">Отозвать голос</button>
            <button v-if="revote" type="button" class="button button--ghost button--sm" @click="revote = false">Отмена</button>
            <span class="ml-auto text-xs text-muted">Проголосовали: {{ post.poll.voters }}</span>
          </div>
        </template>
      </div>

      <FileList v-if="post.files.length" :files="post.files" class="mt-3" />

      <div v-if="post.type === 'announcement'" class="mt-3 flex flex-wrap items-center gap-3">
        <button v-if="!post.read && post.authorId !== me" type="button" class="button button--sm bg-warning text-warning-foreground" @click="run(() => markRead(post.id), apply)"><CheckCheck class="size-4" /> Прочитано</button>
        <span v-else-if="post.read" class="inline-flex items-center gap-1 text-sm text-success"><CheckCheck class="size-4" /> Вы прочитали</span>
        <Popover align="left" width="w-64">
          <template #trigger="{ toggle }">
            <button type="button" class="inline-flex items-center gap-1 text-sm text-muted hover:text-foreground" @click="toggle(); loadReaders()"><Eye class="size-4" /> Прочитали: {{ post.readCount }}</button>
          </template>
          <template #default>
            <p v-if="!readers" class="p-2 text-sm text-muted">Загрузка…</p>
            <p v-else-if="!readers.length" class="p-2 text-sm text-muted">Пока никто</p>
            <div v-else class="max-h-64 overflow-y-auto thin-scroll">
              <a v-for="r in readers" :key="r.userId" :href="href('/profile', { id: r.userId })" class="flex items-center gap-2 rounded-lg px-2 py-1 text-sm hover:bg-default">
                <ChatFace :user="person(r.userId)" size="xs" /><span class="min-w-0 flex-1 truncate">{{ name(r.userId) }}</span><span class="text-xs text-muted">{{ when(r.at) }}</span>
              </a>
            </div>
          </template>
        </Popover>
        <span v-if="post.importantUntil" class="text-xs text-muted">важно до {{ new Date(post.importantUntil).toLocaleDateString("ru-RU", { day: "numeric", month: "long" }) }}</span>
      </div>
    </div>

    <footer class="flex items-center gap-1 px-2 pb-1.5 text-muted">
      <ReactionButton :reactions="post.reactions" @react="(e) => run(() => reactPost(post.id, e), apply)" />
      <a :href="`#feed-post-${post.id}-comment`" class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-sm hover:bg-default hover:text-foreground" @click.prevent="($event.currentTarget as HTMLElement).closest('article')?.querySelector<HTMLElement>('.ProseMirror')?.focus()">
        <MessageSquare class="size-4" /> Комментировать<span v-if="post.comments" class="tabular-nums"> · {{ post.comments }}</span>
      </a>
    </footer>
    <FeedComments :post="post" :focus="focusComment" @changed="emit('refresh', post.id)" />
  </article>
</template>
