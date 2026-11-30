<!-- Карточка группы: шапка (аватар, название, сроки проекта, вступить или
     выйти) и вкладки — Лента, Задачи, Диск, Чат, Участники. Вкладка — в
     адресе (?open=5&tab=tasks). -->
<script setup lang="ts">
import { computed, defineAsyncComponent, onBeforeUnmount, ref, watch } from "vue";
import { ArrowLeft, Settings2, LogIn, LogOut, Lock, Globe, EyeOff, CalendarRange, HardDrive, ListChecks, MessagesSquare, Users, Newspaper, Plus, Trash2, Camera, Archive, Check, X, Crown, Shield, UserMinus } from "@lucide/vue";
import GroupFace from "./GroupFace.vue";
import GroupForm from "./GroupForm.vue";
import FeedList from "../feed/FeedList.vue";
import ChatFace from "../messenger/ChatFace.vue";
import Popover from "../Popover.vue";
import HueChip from "../HueChip.vue";
import Checkbox from "../Checkbox.vue";
import UserPick from "../tasks/UserPick.vue";
import { person } from "../../lib/messenger";
import { api, ApiError } from "../../lib/api";
import { href, setQuery } from "../../lib/router";
import { toast } from "../../lib/toast";
import { on } from "../../lib/realtime";
import { STATUS, type TaskBrief } from "../../lib/tasks";
import { ROLE_LABEL, deleteGroup, fetchGroup, inviteToGroup, joinGroup, leaveGroup, period, removeFromGroup, setGroupRole, uploadGroupAvatar, type GroupFull } from "../../lib/groups";

const Conversation = defineAsyncComponent(() => import("../messenger/Conversation.vue"));

const props = defineProps<{ id: number; tab: string }>();
const emit = defineEmits<{ close: []; changed: [] }>();

const group = ref<GroupFull | null>(null);
const failed = ref("");
const editing = ref(false);

async function load() {
  try {
    group.value = await fetchGroup(props.id);
    failed.value = "";
  } catch (error) {
    failed.value = error instanceof ApiError && error.status === 403 ? "Нет доступа к группе" : error instanceof ApiError && error.status === 404 ? "Группа не найдена" : "Группа не загрузилась";
  }
}
const stop = on("groups", (event) => {
  if (event.id === props.id) load();
});
onBeforeUnmount(stop);

const member = computed(() => !!group.value?.role && ["owner", "moderator", "member"].includes(group.value.role));
const TABS = computed(() => {
  const g = group.value;
  if (!g) return [];
  const out = [] as { key: string; label: string; icon: unknown; count?: number }[];
  if (g.can.feed) out.push({ key: "feed", label: "Лента", icon: Newspaper });
  if (g.tasks) out.push({ key: "tasks", label: "Задачи", icon: ListChecks, count: g.tasks.open });
  if (g.disk) out.push({ key: "disk", label: "Диск", icon: HardDrive, count: g.disk.files });
  if (g.chatId && member.value) out.push({ key: "chat", label: "Чат", icon: MessagesSquare });
  out.push({ key: "members", label: "Участники", icon: Users, count: g.members });
  return out;
});
const current = computed(() => (TABS.value.some((t) => t.key === props.tab) ? props.tab : TABS.value[0]?.key ?? "members"));
const go = (tab: string) => setQuery({ tab });

async function act(work: () => Promise<GroupFull | null>, after?: () => void) {
  try {
    const fresh = await work();
    if (fresh) group.value = fresh;
    after?.();
    emit("changed");
  } catch (error) {
    toast(error instanceof ApiError ? error.first : error instanceof Error ? error.message : "Не получилось", "danger");
  }
}
async function remove() {
  if (!group.value || !confirm(`Удалить группу «${group.value.name}»? Чат группы удалится, диск останется.`)) return;
  try {
    await deleteGroup(group.value.id);
    emit("changed");
    emit("close");
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не удалилась", "danger");
  }
}
const avatarInput = ref<HTMLInputElement | null>(null);
function pickAvatar(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = "";
  if (file && group.value) act(() => uploadGroupAvatar(group.value!.id, file));
}

/* ---------- Задачи ---------- */
const tasks = ref<TaskBrief[] | null>(null);
const withDone = ref(false);
watch(() => props.id, () => { group.value = null; tasks.value = null; load(); }, { immediate: true });
async function loadTasks() {
  try {
    tasks.value = (await api<{ tasks: TaskBrief[] }>("GET", `tasks?group=${props.id}${withDone.value ? "&done=1" : ""}`)).tasks;
  } catch {
    tasks.value = [];
  }
}
watch(() => [current.value, props.id, withDone.value], () => current.value === "tasks" && loadTasks(), { immediate: true });
const deadline = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString("ru-RU", { day: "numeric", month: "short" }) : "");

/* ---------- Участники ---------- */
const invitees = ref<number[]>([]);
const active = computed(() => group.value?.people.filter((p) => ["owner", "moderator", "member"].includes(p.role)) ?? []);
const waiting = computed(() => group.value?.people.filter((p) => p.role === "request") ?? []);
const invited = computed(() => group.value?.people.filter((p) => p.role === "invite") ?? []);
const name = (id: number) => person(id)?.name ?? "Сотрудник";
const ask = (text: string) => window.confirm(text);
</script>

<template>
  <div class="flex flex-col gap-3">
    <div v-if="failed" class="sheet rounded-2xl p-10 text-center shadow-surface">
      <Lock class="mx-auto size-10 text-muted" />
      <p class="mt-3 font-semibold">{{ failed }}</p>
      <button type="button" class="button button--sm mt-3" @click="emit('close')">К списку групп</button>
    </div>
    <template v-else-if="group">
      <section class="sheet overflow-hidden rounded-2xl shadow-surface">
        <div class="flex flex-wrap items-start gap-4 p-4">
          <button type="button" class="button button--ghost button--sm button--icon-only -ml-1" aria-label="К списку групп" title="К списку групп" @click="emit('close')"><ArrowLeft class="size-4" /></button>
          <div class="group/av relative">
            <GroupFace :group="group" size="xl" />
            <button v-if="group.can.manage" type="button" class="absolute inset-0 flex items-center justify-center rounded-3xl bg-black/45 text-white opacity-0 transition-opacity group-hover/av:opacity-100" aria-label="Сменить аватар" title="Сменить аватар" @click="avatarInput?.click()"><Camera class="size-6" /></button>
            <input ref="avatarInput" type="file" accept="image/*" class="hidden" @change="pickAvatar" />
          </div>
          <div class="min-w-0 flex-1">
            <h2 class="text-xl leading-tight font-semibold">{{ group.name }}</h2>
            <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
              <span v-if="group.isProject" class="chip chip--sm chip--accent gap-1"><CalendarRange class="size-3" />Проект<template v-if="period(group)"> · {{ period(group) }}</template></span>
              <span class="chip chip--sm chip--soft gap-1"><component :is="group.isOpen ? Globe : Lock" class="size-3" />{{ group.isOpen ? "Открытая" : "Закрытая" }}</span>
              <span v-if="!group.isVisible" class="chip chip--sm chip--soft gap-1"><EyeOff class="size-3" />Скрытая</span>
              <span v-if="group.isArchived" class="chip chip--sm chip--warning gap-1"><Archive class="size-3" />Архив</span>
              <span v-if="group.role" class="chip chip--sm chip--default">{{ ROLE_LABEL[group.role] }}</span>
            </div>
            <p v-if="group.description" class="mt-2 max-w-2xl text-sm whitespace-pre-line text-muted">{{ group.description }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <button v-if="group.role === 'invite'" type="button" class="button button--primary button--sm" @click="act(() => joinGroup(group!.id))"><Check class="size-4" /> Принять приглашение</button>
            <button v-else-if="group.can.join" type="button" class="button button--primary button--sm" @click="act(() => joinGroup(group!.id))"><LogIn class="size-4" /> {{ group.isOpen ? "Вступить" : "Подать заявку" }}</button>
            <button v-if="group.role === 'request'" type="button" class="button button--ghost button--sm" @click="act(() => leaveGroup(group!.id))"><X class="size-4" /> Отозвать заявку</button>
            <button v-if="group.role === 'invite'" type="button" class="button button--ghost button--sm" @click="act(() => leaveGroup(group!.id))">Отказаться</button>
            <button v-if="member && group.role !== 'owner'" type="button" class="button button--ghost button--sm" @click="ask('Выйти из группы?') && act(() => leaveGroup(group!.id))"><LogOut class="size-4" /> Выйти</button>
            <button v-if="group.can.manage" type="button" class="button button--secondary button--sm" @click="editing = true"><Settings2 class="size-4" /> Настройки</button>
            <button v-if="group.can.delete" type="button" class="button button--ghost button--sm button--icon-only text-danger" aria-label="Удалить группу" title="Удалить группу" @click="remove"><Trash2 class="size-4" /></button>
          </div>
        </div>
        <nav class="flex gap-1 overflow-x-auto border-t border-separator px-3" aria-label="Разделы группы">
          <button v-for="t in TABS" :key="t.key" type="button" class="-mb-px flex shrink-0 items-center gap-1.5 border-b-2 px-3 py-2.5 text-sm font-medium transition-colors" :class="current === t.key ? 'border-accent text-accent' : 'border-transparent text-muted hover:text-foreground'" @click="go(t.key)">
            <component :is="t.icon" class="size-4" />{{ t.label }}<span v-if="t.count" class="text-xs tabular-nums opacity-70">{{ t.count }}</span>
          </button>
        </nav>
      </section>

      <FeedList v-if="current === 'feed'" :group="{ id: group.id, name: group.name }" :can-post="member || group.can.manage" />

      <section v-else-if="current === 'tasks'" class="sheet rounded-2xl p-3 shadow-surface">
        <div class="mb-2 flex flex-wrap items-center gap-2 px-1">
          <a v-if="member || group.can.manage" :href="href('/tasks', { open: 'new', group: group.id })" class="button button--primary button--sm"><Plus class="size-4" /> Новая задача</a>
          <label class="ml-auto flex items-center gap-2 text-sm text-muted"><Checkbox v-model="withDone" /> Со всеми завершёнными</label>
        </div>
        <p v-if="!tasks" class="p-6 text-center text-sm text-muted">Загрузка…</p>
        <p v-else-if="!tasks.length" class="p-6 text-center text-sm text-muted">В группе пока нет задач</p>
        <a v-for="t in tasks ?? []" :key="t.id" :href="href('/tasks', { open: t.id })" class="flex items-center gap-3 rounded-xl px-2 py-2 hover:bg-default">
          <HueChip :hue="STATUS[t.status].hue">{{ STATUS[t.status].label }}</HueChip>
          <span class="min-w-0 flex-1 truncate text-sm" :class="t.status === 'done' ? 'text-muted line-through' : ''">{{ t.title }}</span>
          <span v-if="t.deadline" class="shrink-0 text-xs text-muted">до {{ deadline(t.deadline) }}</span>
          <ChatFace v-if="t.responsibleId" :user="person(t.responsibleId)" size="xs" />
        </a>
      </section>

      <section v-else-if="current === 'disk' && group.disk" class="sheet flex flex-wrap items-center gap-4 rounded-2xl p-6 shadow-surface">
        <HardDrive class="size-10 text-accent" />
        <div class="min-w-0 flex-1">
          <p class="font-semibold">Диск группы</p>
          <p class="text-sm text-muted">Файлов: {{ group.disk.files }}. Участники группы могут загружать и менять файлы, владелец и модераторы — ещё и раздавать доступ.</p>
        </div>
        <a :href="href('/disk', { f: group.disk.rootId })" class="button button--primary">Открыть диск</a>
      </section>

      <section v-else-if="current === 'chat' && group.chatId" class="sheet h-[70vh] min-h-96 overflow-hidden rounded-2xl shadow-surface">
        <Conversation :chat-id="group.chatId" card />
      </section>

      <section v-else-if="current === 'members'" class="sheet rounded-2xl p-3 shadow-surface">
        <div v-if="group.can.manage" class="mb-3 flex flex-wrap items-center gap-2 px-1">
          <Popover align="left" width="w-80">
            <template #trigger="{ toggle }">
              <button type="button" class="button button--primary button--sm" @click="toggle(); invitees = []"><Plus class="size-4" /> Пригласить</button>
            </template>
            <template #default="{ close }">
              <UserPick v-model="invitees" />
              <div class="flex gap-1.5 p-1">
                <button type="button" class="button button--primary button--sm flex-1" :disabled="!invitees.length" @click="act(() => inviteToGroup(group!.id, invitees)); close()">Пригласить</button>
                <button type="button" class="button button--secondary button--sm flex-1" :disabled="!invitees.length" title="Без подтверждения" @click="act(() => inviteToGroup(group!.id, invitees, true)); close()">Добавить сразу</button>
              </div>
            </template>
          </Popover>
        </div>
        <template v-if="waiting.length">
          <p class="px-2 pt-1 pb-1 text-xs font-semibold tracking-wide text-muted uppercase">Заявки</p>
          <div v-for="p in waiting" :key="p.userId" class="flex items-center gap-3 rounded-xl px-2 py-1.5">
            <ChatFace :user="person(p.userId)" size="sm" />
            <a :href="href('/profile', { id: p.userId })" class="min-w-0 flex-1 truncate text-sm hover:underline">{{ name(p.userId) }}</a>
            <button type="button" class="button button--primary button--sm" @click="act(() => setGroupRole(group!.id, p.userId, 'member'))"><Check class="size-4" /> Принять</button>
            <button type="button" class="button button--ghost button--sm" @click="act(() => removeFromGroup(group!.id, p.userId))">Отклонить</button>
          </div>
        </template>
        <p class="px-2 pt-2 pb-1 text-xs font-semibold tracking-wide text-muted uppercase">Участники · {{ active.length }}</p>
        <div v-for="p in active" :key="p.userId" class="flex items-center gap-3 rounded-xl px-2 py-1.5 hover:bg-default">
          <ChatFace :user="person(p.userId)" size="sm" />
          <a :href="href('/profile', { id: p.userId })" class="min-w-0 flex-1">
            <span class="block truncate text-sm hover:underline">{{ name(p.userId) }}</span>
            <span v-if="person(p.userId)?.position" class="block truncate text-xs text-muted">{{ person(p.userId)?.position }}</span>
          </a>
          <span class="chip chip--sm gap-1" :class="p.role === 'owner' ? 'chip--accent' : p.role === 'moderator' ? 'chip--soft' : 'chip--default'">
            <Crown v-if="p.role === 'owner'" class="size-3" /><Shield v-else-if="p.role === 'moderator'" class="size-3" />{{ ROLE_LABEL[p.role] }}
          </span>
          <Popover v-if="group.can.manage && p.role !== 'owner'" align="right" width="w-56">
            <template #trigger="{ toggle }">
              <button type="button" class="button button--ghost button--sm button--icon-only" aria-label="Действия с участником" @click="toggle"><Settings2 class="size-4" /></button>
            </template>
            <template #default="{ close }">
              <button v-if="p.role === 'member'" type="button" class="menu-row" @click="close(); act(() => setGroupRole(group!.id, p.userId, 'moderator'))"><Shield class="size-4" /> Сделать модератором</button>
              <button v-else type="button" class="menu-row" @click="close(); act(() => setGroupRole(group!.id, p.userId, 'member'))"><Users class="size-4" /> Сделать участником</button>
              <button v-if="group.role === 'owner'" type="button" class="menu-row" @click="close(); ask(`Передать группу: ${name(p.userId)} станет владельцем?`) && act(() => setGroupRole(group!.id, p.userId, 'owner'))"><Crown class="size-4" /> Передать владение</button>
              <button type="button" class="menu-row text-danger" @click="close(); act(() => removeFromGroup(group!.id, p.userId))"><UserMinus class="size-4" /> Исключить</button>
            </template>
          </Popover>
        </div>
        <template v-if="invited.length">
          <p class="px-2 pt-3 pb-1 text-xs font-semibold tracking-wide text-muted uppercase">Приглашены</p>
          <div v-for="p in invited" :key="p.userId" class="flex items-center gap-3 rounded-xl px-2 py-1.5">
            <ChatFace :user="person(p.userId)" size="sm" />
            <span class="min-w-0 flex-1 truncate text-sm">{{ name(p.userId) }}</span>
            <button v-if="group.can.manage" type="button" class="button button--ghost button--sm" @click="act(() => removeFromGroup(group!.id, p.userId))">Отозвать</button>
          </div>
        </template>
      </section>
    </template>
    <div v-else class="sheet h-40 animate-pulse rounded-2xl shadow-surface" />
    <GroupForm :open="editing" :group="group" @close="editing = false" @saved="(g) => { group = g; editing = false; emit('changed'); }" />
  </div>
</template>
