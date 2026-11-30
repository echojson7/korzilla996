<!-- Диск, как в Битрикс24: слева диски (мой, общий, отделов и групп),
     «Общие со мной», вложения чатов и задач, корзина; справа папка
     списком или плитками. Загрузка кнопкой или перетаскиванием (и целыми
     папками), большие файлы — по частям. Перетащить строку на папку или
     на звено пути — перенести. Двойной щелчок — открыть.
     В адресе: ?f — папка, ?v — особый раздел (shared, trash, chats, tasks),
     ?q — поиск, ?open — карточка файла, ?view — файл в просмотре. -->
<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from "vue";
import {
  HardDrive, Building2, UsersRound, Share2, Trash2, MessagesSquare, ListChecks, Upload, FolderPlus, Download, Pencil, FolderInput, Copy, Link2,
  Info, Ellipsis, LayoutGrid, List, ChevronRight, RotateCcw, Eye, Plus, X, Save, Globe,
} from "@lucide/vue";
import PageHead from "../components/PageHead.vue";
import SearchBox from "../components/SearchBox.vue";
import SidePanel from "../components/SidePanel.vue";
import Popover from "../components/Popover.vue";
import Checkbox from "../components/Checkbox.vue";
import Modal from "../components/messenger/Modal.vue";
import ChatFace from "../components/messenger/ChatFace.vue";
import UserPick from "../components/tasks/UserPick.vue";
import FileIcon from "../components/disk/FileIcon.vue";
import Preview from "../components/disk/Preview.vue";
import Details from "../components/disk/Details.vue";
import FolderPicker from "../components/disk/FolderPicker.vue";
import {
  getHome, getFolder, makeFolder, rename, moveItems, trashItems, getTrash, restoreItems, forgetItems, getShared, search, uploadFile, filesFromDrop,
  getAttachments, saveAttachment, makeGroup, renameStorage, dropStorage, fileUrl, size, canEdit, canPreview,
  type DiskHome, type DiskItem, type FolderView, type Attachment, type DiskStorage,
} from "../lib/disk";
import { person, nameOf } from "../lib/tasks";
import { plural } from "../lib/format";
import { ApiError, apiUrl } from "../lib/api";
import { pageRoute, setQuery } from "../lib/router";
import { toast } from "../lib/toast";

const route = pageRoute();
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось", "danger");

/* ---------- Диски ---------- */
const home = ref<DiskHome | null>(null);
const loadHome = () => getHome().then((out) => (home.value = out)).catch(fail);
loadHome();
const storages = computed(() => home.value?.storages ?? []);
const mine = computed(() => storages.value.find((one) => one.kind === "user"));
const groups = computed(() => storages.value.filter((one) => one.kind === "group"));
const depts = computed(() => storages.value.filter((one) => one.kind === "dept"));
const common = computed(() => storages.value.filter((one) => one.kind === "common" && one.level !== "none"));

/* ---------- Где мы ---------- */
const special = computed(() => route.value.query.get("v") ?? "");
const q = computed({ get: () => route.value.query.get("q") ?? "", set: (value) => setQuery({ q: value || null }) });
const folderId = computed(() => Number(route.value.query.get("f")) || mine.value?.rootId || 0);
const openId = computed(() => Number(route.value.query.get("open")) || 0);
const viewId = computed(() => Number(route.value.query.get("view")) || 0);
const mode = computed(() => (q.value.trim().length >= 2 ? "search" : special.value || "folder"));
const go = (id: number) => setQuery({ f: id, v: null, q: null, open: null, view: null });
const goSpecial = (v: string) => setQuery({ v, f: null, q: null, open: null, view: null });

const layout = ref<"list" | "grid">((localStorage.getItem("disk-layout") as "list" | "grid") || "list");
watch(layout, (value) => localStorage.setItem("disk-layout", value));

/* ---------- Содержимое ---------- */
const view = ref<FolderView | null>(null);
const items = ref<DiskItem[]>([]);
const loading = ref(false);
const selected = reactive(new Set<number>());
let asked = 0;
async function load() {
  const ticket = ++asked;
  loading.value = true;
  selected.clear();
  try {
    if (mode.value === "search") {
      const out = await search(q.value.trim());
      if (ticket === asked) items.value = out;
    } else if (mode.value === "trash") {
      const out = await getTrash();
      if (ticket === asked) items.value = out;
    } else if (mode.value === "shared") {
      const out = await getShared();
      if (ticket === asked) items.value = out;
    } else if (mode.value === "chats" || mode.value === "tasks") {
      if (ticket === asked) items.value = [];
      await loadAttachments(true);
    } else if (folderId.value) {
      const out = await getFolder(folderId.value);
      if (ticket !== asked) return;
      view.value = out;
      items.value = out.items;
    }
  } catch (error) {
    if (ticket === asked) {
      fail(error);
      items.value = [];
    }
  } finally {
    if (ticket === asked) loading.value = false;
  }
}
let timer: ReturnType<typeof setTimeout> | undefined;
watch([mode, folderId, q], (_, prev) => {
  clearTimeout(timer);
  timer = setTimeout(load, prev && prev[2] !== q.value ? 300 : 0);
}, { immediate: true });

const folder = computed(() => (mode.value === "folder" ? view.value?.folder ?? null : null));
const writable = computed(() => !!folder.value && canEdit(folder.value.level));
const title = computed(() => {
  if (mode.value === "search") return "Поиск";
  if (mode.value === "trash") return "Корзина";
  if (mode.value === "shared") return "Общие со мной";
  if (mode.value === "chats") return "Файлы из чатов";
  if (mode.value === "tasks") return "Файлы задач";
  return view.value?.storage.name ?? "Диск";
});
const sub = computed(() => {
  if (mode.value === "chats" || mode.value === "tasks") return plural(attTotal.value, "файл", "файла", "файлов");
  const files = items.value.filter((one) => one.type === "file");
  const folders = items.value.length - files.length;
  return [folders ? plural(folders, "папка", "папки", "папок") : "", files.length ? `${plural(files.length, "файл", "файла", "файлов")} · ${size(files.reduce((s, one) => s + one.size, 0))}` : ""].filter(Boolean).join(" · ") || "Пусто";
});

/* ---------- Сортировка ---------- */
const sortBy = ref<"name" | "updated" | "size">("name");
const sorted = computed(() => {
  const list = [...items.value];
  const cmp: Record<string, (a: DiskItem, b: DiskItem) => number> = {
    name: (a, b) => a.name.localeCompare(b.name, "ru", { numeric: true }),
    updated: (a, b) => (b.updatedAt ?? "").localeCompare(a.updatedAt ?? ""),
    size: (a, b) => b.size - a.size,
  };
  if (mode.value === "trash") return list;
  return list.sort((a, b) => Number(a.type === "file") - Number(b.type === "file") || cmp[sortBy.value](a, b));
});

/* ---------- Выделение ---------- */
let lastClicked = -1;
function pick(one: DiskItem, event: MouseEvent) {
  const index = sorted.value.findIndex((x) => x.id === one.id);
  if (event.shiftKey && lastClicked >= 0) {
    const [a, b] = [Math.min(lastClicked, index), Math.max(lastClicked, index)];
    sorted.value.slice(a, b + 1).forEach((x) => selected.add(x.id));
  } else if (event.metaKey || event.ctrlKey) {
    if (selected.has(one.id)) selected.delete(one.id);
    else selected.add(one.id);
  } else {
    selected.clear();
    selected.add(one.id);
  }
  lastClicked = index;
}
const toggleOne = (one: DiskItem, value: boolean) => (value ? selected.add(one.id) : selected.delete(one.id));
const allChecked = computed(() => !!items.value.length && selected.size === items.value.length);
const toggleAll = (value: boolean) => (value ? items.value.forEach((one) => selected.add(one.id)) : selected.clear());
const chosen = computed(() => items.value.filter((one) => selected.has(one.id)));

function open(one: DiskItem) {
  if (mode.value === "trash") return;
  if (one.type === "folder") return go(one.id);
  if (canPreview(one)) setQuery({ view: one.id });
  else location.href = fileUrl(one.id, { download: true });
}

/* ---------- Действия ---------- */
async function newFolder() {
  if (!folder.value) return;
  const name = prompt("Название папки", "Новая папка");
  if (!name?.trim()) return;
  try {
    await makeFolder(folder.value.id, name.trim());
    load();
  } catch (error) {
    fail(error);
  }
}
async function renameOne(one: DiskItem) {
  const name = prompt("Новое имя", one.name);
  if (!name?.trim() || name.trim() === one.name) return;
  try {
    const out = await rename(one.id, name.trim());
    Object.assign(one, out);
  } catch (error) {
    fail(error);
  }
}
async function remove(list: DiskItem[]) {
  if (!list.length || !confirm(list.length === 1 ? `Переместить «${list[0].name}» в корзину?` : `Переместить в корзину ${plural(list.length, "объект", "объекта", "объектов")}?`)) return;
  try {
    await trashItems(list.map((one) => one.id));
    toast(`В корзине. Восстановить можно ${30} дней`);
    load();
  } catch (error) {
    fail(error);
  }
}
const picker = reactive({ open: false, copy: false, ids: [] as number[] });
const askMove = (list: DiskItem[], copy: boolean) => Object.assign(picker, { open: true, copy, ids: list.map((one) => one.id) });
async function moveTo(target: number) {
  picker.open = false;
  try {
    await moveItems(picker.ids, target, picker.copy);
    toast(picker.copy ? "Скопировано" : "Перенесено");
    load();
  } catch (error) {
    fail(error);
  }
}
async function restore(list: DiskItem[]) {
  try {
    await restoreItems(list.map((one) => one.id));
    toast("Восстановлено");
    load();
  } catch (error) {
    fail(error);
  }
}
async function forget(list: DiskItem[]) {
  if (!list.length || !confirm(`Удалить навсегда ${plural(list.length, "объект", "объекта", "объектов")}? Вернуть не получится.`)) return;
  try {
    await forgetItems(list.map((one) => one.id));
    load();
  } catch (error) {
    fail(error);
  }
}
const downloadAll = (list: DiskItem[]) => list.forEach((one, i) => setTimeout(() => {
  const a = document.createElement("a");
  a.href = fileUrl(one.id, { download: true });
  a.download = "";
  a.click();
}, i * 400));

/* ---------- Загрузка ---------- */
interface Job { id: number; name: string; part: number; state: "wait" | "go" | "done" | "fail"; error?: string }
const jobs = ref<Job[]>([]);
let jobSeq = 0;
let running = 0;
const queue: { job: Job; run: () => Promise<unknown> }[] = [];
const picker2 = ref<HTMLInputElement | null>(null);
const pickerDir = ref<HTMLInputElement | null>(null);
function pump() {
  while (running < 3 && queue.length) {
    const next = queue.shift()!;
    running++;
    next.job.state = "go";
    next.run().then(() => (next.job.state = "done")).catch((error) => {
      next.job.state = "fail";
      next.job.error = error instanceof ApiError ? error.first : "Ошибка";
    }).finally(() => {
      running--;
      pump();
      if (!running && !queue.length) load();
    });
  }
}
/* Папки при загрузке: путь → id, создаются по одной. */
async function ensureDir(root: number, dir: string, cache: Map<string, Promise<number>>): Promise<number> {
  if (!dir) return root;
  const hit = cache.get(dir);
  if (hit) return hit;
  const cut = dir.lastIndexOf("/");
  const promise = ensureDir(root, cut > 0 ? dir.slice(0, cut) : "", cache).then((parent) => makeFolder(parent, dir.slice(cut + 1), true).then((out) => out.id));
  cache.set(dir, promise);
  return promise;
}
function enqueue(list: { dir: string; file: File }[]) {
  const target = folder.value;
  if (!target || !canEdit(target.level)) return toast("Сюда загружать нельзя", "danger");
  const cache = new Map<string, Promise<number>>();
  for (const { dir, file } of list) {
    const job = reactive<Job>({ id: ++jobSeq, name: dir ? `${dir}/${file.name}` : file.name, part: 0, state: "wait" });
    jobs.value.push(job);
    queue.push({ job, run: async () => uploadFile(await ensureDir(target.id, dir, cache), file, home.value?.chunk ?? 8 << 20, (p) => (job.part = p)) });
  }
  pump();
}
const onPick = (event: Event) => {
  const input = event.target as HTMLInputElement;
  enqueue([...(input.files ?? [])].map((file) => ({ dir: (file.webkitRelativePath || "").split("/").slice(0, -1).join("/"), file })));
  input.value = "";
};
const doneJobs = computed(() => jobs.value.filter((one) => one.state === "done").length);
const activeJobs = computed(() => jobs.value.filter((one) => one.state === "wait" || one.state === "go").length);

/* Перетаскивание файлов с компьютера и строк на папки. */
const dropping = ref(false);
let depth = 0;
const isFiles = (event: DragEvent) => [...(event.dataTransfer?.types ?? [])].includes("Files");
function onEnter(event: DragEvent) {
  if (!isFiles(event) || !writable.value) return;
  depth++;
  dropping.value = true;
}
function onLeave(event: DragEvent) {
  if (!isFiles(event)) return;
  depth = Math.max(0, depth - 1);
  if (!depth) dropping.value = false;
}
async function onDrop(event: DragEvent) {
  depth = 0;
  dropping.value = false;
  if (!isFiles(event) || !event.dataTransfer || !writable.value) return;
  enqueue(await filesFromDrop(event.dataTransfer.items));
}
const dragIds = ref<number[]>([]);
const over = ref(0);
function dragStart(one: DiskItem, event: DragEvent) {
  if (!canEdit(one.level) || mode.value !== "folder") return event.preventDefault();
  if (!selected.has(one.id)) {
    selected.clear();
    selected.add(one.id);
  }
  dragIds.value = [...selected];
  event.dataTransfer?.setData("text/x-disk", dragIds.value.join(","));
  if (event.dataTransfer) event.dataTransfer.effectAllowed = "move";
}
function dragOver(target: number, event: DragEvent) {
  if (!dragIds.value.length || dragIds.value.includes(target)) return;
  event.preventDefault();
  over.value = target;
}
async function dropOn(target: number) {
  const ids = dragIds.value.filter((id) => id !== target);
  dragIds.value = [];
  over.value = 0;
  if (!ids.length) return;
  try {
    await moveItems(ids, target);
    load();
  } catch (error) {
    fail(error);
  }
}

/* ---------- Вложения чатов и задач ---------- */
const attRows = ref<Attachment[]>([]);
const attTotal = ref(0);
const attPage = ref(1);
const attMine = ref(false);
async function loadAttachments(reset: boolean) {
  if (reset) attPage.value = 1;
  const kind = mode.value === "tasks" ? "tasks" : "chats";
  try {
    const out = await getAttachments(kind, q.value, attMine.value, attPage.value);
    attRows.value = reset ? out.rows : [...attRows.value, ...out.rows];
    attTotal.value = out.total;
  } catch (error) {
    fail(error);
  }
}
watch(attMine, () => loadAttachments(true));
async function saveAtt(one: Attachment) {
  try {
    const out = await saveAttachment(mode.value === "tasks" ? "tasks" : "chats", one.id);
    toast(`Сохранено в «Мой диск»: ${out.name}`);
  } catch (error) {
    fail(error);
  }
}
const ownerLink = (one: Attachment) => (one.ownerType === "task" ? `#/tasks?open=${one.ownerId}` : `#/messenger?chat=${one.ownerId}`);

/* ---------- Диски групп ---------- */
const groupForm = reactive({ open: false, name: "", members: [] as number[] });
async function createGroup() {
  try {
    const out = await makeGroup(groupForm.name.trim() || "Новая группа", groupForm.members);
    groupForm.open = false;
    await loadHome();
    go(out.rootId);
  } catch (error) {
    fail(error);
  }
}
async function renameDisk(one: DiskStorage) {
  const name = prompt("Название диска", one.name);
  if (!name?.trim()) return;
  try {
    await renameStorage(one.id, name.trim());
    await loadHome();
    load();
  } catch (error) {
    fail(error);
  }
}
async function removeDisk(one: DiskStorage) {
  if (!confirm(`Удалить диск «${one.name}» со всеми файлами? Вернуть не получится.`)) return;
  try {
    await dropStorage(one.id);
    await loadHome();
    go(mine.value?.rootId ?? 0);
  } catch (error) {
    fail(error);
  }
}

/* ---------- Карточка ---------- */
const detailsName = ref("");
const onChanged = () => load();
const dateFmt = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "short", year: "numeric" });
const date = (iso: string | null | undefined) => (iso ? dateFmt.format(new Date(iso)).replace(" г.", "") : "");
const where = (one: DiskItem) => [one.storageName, one.parentName].filter(Boolean).join(" / ");
const inStorage = (one: DiskStorage) => mode.value === "folder" && view.value?.storage.id === one.id;

/* Клавиши: Delete — в корзину, F2 — переименовать, Ctrl+A — всё. */
function onKey(event: KeyboardEvent) {
  if ((event.target as HTMLElement | null)?.closest?.("input, textarea, [contenteditable=true]") || openId.value || viewId.value) return;
  if (event.key === "Delete" && chosen.value.length && mode.value !== "trash") remove(chosen.value.filter((one) => canEdit(one.level)));
  else if (event.key === "F2" && chosen.value.length === 1 && canEdit(chosen.value[0].level)) renameOne(chosen.value[0]);
  else if ((event.ctrlKey || event.metaKey) && event.key === "a" && items.value.length) {
    event.preventDefault();
    toggleAll(true);
  }
}
document.addEventListener("keydown", onKey);
onBeforeUnmount(() => document.removeEventListener("keydown", onKey));
</script>

<template>
  <div class="flex h-full min-h-0 flex-col">
    <PageHead title="Диск" :sub="title === 'Диск' ? '' : title">
      <template #actions>
        <template v-if="writable">
          <button type="button" class="button button--secondary button--sm" @click="newFolder"><FolderPlus class="size-4" /> Папка</button>
          <Popover align="right" width="w-56">
            <template #trigger="{ toggle }">
              <button type="button" class="button button--primary button--sm" @click="toggle"><Upload class="size-4" /> Загрузить</button>
            </template>
            <div class="p-1">
              <button type="button" class="flex w-full items-center gap-2 rounded-xl px-2.5 py-2 text-left text-sm hover:bg-default" @click="picker2?.click()"><Upload class="size-4 text-muted" /> Файлы</button>
              <button type="button" class="flex w-full items-center gap-2 rounded-xl px-2.5 py-2 text-left text-sm hover:bg-default" @click="pickerDir?.click()"><FolderInput class="size-4 text-muted" /> Папку целиком</button>
            </div>
          </Popover>
        </template>
        <input ref="picker2" type="file" multiple class="hidden" @change="onPick" />
        <input ref="pickerDir" type="file" multiple webkitdirectory class="hidden" @change="onPick" />
      </template>
      <template #toolbar>
        <SearchBox v-model="q" placeholder="Поиск по названию на всех дисках" class="w-full min-w-0 sm:w-auto sm:flex-1" />
        <div class="flex rounded-xl bg-default/70 p-0.5">
          <button type="button" class="rounded-lg p-1.5" :class="layout === 'list' ? 'bg-surface shadow-sm' : 'text-muted'" aria-label="Списком" title="Списком" @click="layout = 'list'"><List class="size-4" /></button>
          <button type="button" class="rounded-lg p-1.5" :class="layout === 'grid' ? 'bg-surface shadow-sm' : 'text-muted'" aria-label="Плитками" title="Плитками" @click="layout = 'grid'"><LayoutGrid class="size-4" /></button>
        </div>
      </template>
    </PageHead>

    <div class="flex min-h-0 flex-1 gap-3 px-3 pb-4 md:px-5">
      <!-- Левая колонка: диски и особые разделы -->
      <nav class="column thin-scroll hidden w-60 shrink-0 flex-col gap-0.5 overflow-y-auto rounded-2xl p-2 text-sm md:flex">
        <button v-if="mine" type="button" class="side-item" :class="inStorage(mine) ? 'is-active' : ''" @click="go(mine.rootId)" @dragover="dragOver(mine.rootId, $event)" @drop.prevent="dropOn(mine.rootId)"><HardDrive class="size-4" /> Мой диск</button>
        <button v-for="one in common" :key="one.id" type="button" class="side-item" :class="inStorage(one) ? 'is-active' : ''" @click="go(one.rootId)" @dragover="dragOver(one.rootId, $event)" @drop.prevent="dropOn(one.rootId)"><Globe class="size-4" /> {{ one.name }}</button>
        <button type="button" class="side-item" :class="mode === 'shared' ? 'is-active' : ''" @click="goSpecial('shared')"><Share2 class="size-4" /> Общие со мной<span v-if="home?.shared" class="ml-auto text-xs text-muted">{{ home.shared }}</span></button>
        <template v-if="depts.length">
          <p class="mt-3 mb-1 px-2.5 text-xs text-muted">Отделы</p>
          <button v-for="one in depts" :key="one.id" type="button" class="side-item" :class="inStorage(one) ? 'is-active' : ''" @click="go(one.rootId)" @dragover="dragOver(one.rootId, $event)" @drop.prevent="dropOn(one.rootId)"><Building2 class="size-4 shrink-0" /><span class="truncate">{{ one.name }}</span></button>
        </template>
        <p class="mt-3 mb-1 flex items-center px-2.5 text-xs text-muted">Группы<button v-if="home?.canGroups" type="button" class="ml-auto rounded p-0.5 hover:bg-default" title="Новый диск группы" aria-label="Новый диск группы" @click="Object.assign(groupForm, { open: true, name: '', members: [] })"><Plus class="size-3.5" /></button></p>
        <button v-for="one in groups" :key="one.id" type="button" class="side-item" :class="inStorage(one) ? 'is-active' : ''" @click="go(one.rootId)" @dragover="dragOver(one.rootId, $event)" @drop.prevent="dropOn(one.rootId)"><UsersRound class="size-4 shrink-0" /><span class="truncate">{{ one.name }}</span></button>
        <p v-if="!groups.length" class="px-2.5 text-xs text-muted">Пока нет</p>
        <p class="mt-3 mb-1 px-2.5 text-xs text-muted">Вложения</p>
        <button type="button" class="side-item" :class="mode === 'chats' ? 'is-active' : ''" @click="goSpecial('chats')"><MessagesSquare class="size-4" /> Из чатов</button>
        <button type="button" class="side-item" :class="mode === 'tasks' ? 'is-active' : ''" @click="goSpecial('tasks')"><ListChecks class="size-4" /> Из задач</button>
        <div class="mt-auto pt-3">
          <button type="button" class="side-item" :class="mode === 'trash' ? 'is-active' : ''" @click="goSpecial('trash')"><Trash2 class="size-4" /> Корзина</button>
        </div>
      </nav>

      <!-- Содержимое -->
      <section
        class="sheet relative flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden rounded-2xl shadow-surface"
        @dragenter="onEnter" @dragleave="onLeave" @dragover.prevent @drop.prevent="onDrop"
      >
        <!-- Путь и действия с выделенным -->
        <div class="flex min-h-12 shrink-0 flex-wrap items-center gap-2 border-b border-separator px-4 py-2">
          <div v-if="mode === 'folder' && view" class="flex min-w-0 flex-1 flex-wrap items-center gap-0.5 text-sm">
            <template v-for="(c, i) in view.crumbs" :key="c.id">
              <ChevronRight v-if="i" class="size-3.5 text-muted" />
              <button type="button" class="truncate rounded-lg px-1.5 py-0.5 hover:bg-default" :class="[i === view.crumbs.length - 1 ? 'font-semibold' : 'text-muted', over === c.id ? 'bg-accent/15' : '']" @click="go(c.id)" @dragover="dragOver(c.id, $event)" @dragleave="over = 0" @drop.prevent="dropOn(c.id)">{{ c.name }}</button>
            </template>
            <button v-if="view.folder.level === 'full' || (view.crumbs.length === 1 && view.storage.kind === 'group' && view.storage.level === 'full')" type="button" class="button button--ghost button--sm button--icon-only ml-1" title="Свойства и доступ" aria-label="Свойства и доступ" @click="setQuery({ open: view.folder.id })"><Info class="size-4" /></button>
            <Popover v-if="view.crumbs.length === 1 && view.storage.kind === 'group' && view.storage.level === 'full'" align="left" width="w-56">
              <template #trigger="{ toggle }"><button type="button" class="button button--ghost button--sm button--icon-only" aria-label="Диск группы" @click="toggle"><Ellipsis class="size-4" /></button></template>
              <div class="p-1">
                <button type="button" class="menu-row" @click="renameDisk(view.storage)"><Pencil class="size-4" /> Переименовать диск</button>
                <button type="button" class="menu-row text-danger" @click="removeDisk(view.storage)"><Trash2 class="size-4" /> Удалить диск</button>
              </div>
            </Popover>
          </div>
          <div v-else class="min-w-0 flex-1 text-sm font-semibold">{{ title }} <span class="font-normal text-muted">· {{ sub }}</span></div>
          <span v-if="mode === 'folder'" class="text-xs text-muted">{{ sub }}</span>
          <template v-if="chosen.length">
            <span class="text-sm text-muted">Выбрано: {{ chosen.length }}</span>
            <template v-if="mode === 'trash'">
              <button type="button" class="button button--secondary button--sm" @click="restore(chosen)"><RotateCcw class="size-4" /> Восстановить</button>
              <button type="button" class="button button--danger-soft button--sm" @click="forget(chosen)"><Trash2 class="size-4" /> Удалить навсегда</button>
            </template>
            <template v-else-if="mode !== 'chats' && mode !== 'tasks'">
              <button type="button" class="button button--secondary button--sm" @click="downloadAll(chosen)"><Download class="size-4" /></button>
              <button v-if="chosen.every((one) => canEdit(one.level))" type="button" class="button button--secondary button--sm" @click="askMove(chosen, false)"><FolderInput class="size-4" /> Перенести</button>
              <button type="button" class="button button--secondary button--sm" @click="askMove(chosen, true)"><Copy class="size-4" /> Копировать</button>
              <button v-if="chosen.every((one) => canEdit(one.level))" type="button" class="button button--danger-soft button--sm" @click="remove(chosen)"><Trash2 class="size-4" /></button>
            </template>
            <button type="button" class="button button--ghost button--sm button--icon-only" aria-label="Снять выделение" @click="selected.clear()"><X class="size-4" /></button>
          </template>
          <template v-else-if="mode === 'trash' && items.length">
            <button type="button" class="button button--ghost button--sm" @click="forget(items)">Очистить корзину</button>
          </template>
          <div v-if="mode === 'folder' && !chosen.length" class="flex rounded-xl bg-default/70 p-0.5 text-xs">
            <button v-for="s in [{ k: 'name', l: 'Имя' }, { k: 'updated', l: 'Дата' }, { k: 'size', l: 'Размер' }]" :key="s.k" type="button" class="rounded-lg px-2 py-1" :class="sortBy === s.k ? 'bg-surface shadow-sm' : 'text-muted'" @click="sortBy = s.k as typeof sortBy">{{ s.l }}</button>
          </div>
        </div>

        <!-- Вложения чатов и задач -->
        <div v-if="mode === 'chats' || mode === 'tasks'" class="thin-scroll min-h-0 flex-1 overflow-y-auto">
          <div class="flex items-center gap-2 border-b border-separator px-4 py-2 text-sm">
            <Checkbox v-model="attMine" /> <span>Только загруженные мной</span>
            <span class="ml-auto text-xs text-muted">Файлы остаются в {{ mode === "tasks" ? "задачах" : "чатах" }}; «Сохранить» кладёт копию на «Мой диск».</span>
          </div>
          <div v-for="one in attRows" :key="one.id" class="flex items-center gap-3 border-b border-separator px-4 py-2 text-sm last:border-b-0 hover:bg-default/60">
            <FileIcon :item="{ type: 'file', ext: one.ext }" :thumb="false" />
            <a class="min-w-0 flex-1" :href="apiUrl(one.url)" target="_blank" rel="noopener">
              <span class="block truncate font-medium">{{ one.name }}</span>
              <span class="block truncate text-xs text-muted">{{ size(one.size) }} · {{ date(one.createdAt) }} · {{ nameOf(one.userId) }}</span>
            </a>
            <a class="hidden max-w-60 truncate text-xs text-accent md:block" :href="ownerLink(one)">{{ one.ownerTitle || (one.ownerType === "task" ? `Задача №${one.ownerId}` : "Личный чат") }}</a>
            <a class="button button--ghost button--sm button--icon-only" :href="apiUrl(`${one.url}?download=1`)" title="Скачать" aria-label="Скачать"><Download class="size-4" /></a>
            <button type="button" class="button button--secondary button--sm" @click="saveAtt(one)"><Save class="size-4" /> Сохранить</button>
          </div>
          <p v-if="!attRows.length && !loading" class="px-4 py-10 text-center text-muted">Файлов нет</p>
          <div v-if="attRows.length < attTotal" class="flex justify-center p-3"><button type="button" class="button button--secondary" @click="attPage++; loadAttachments(false)">Показать ещё</button></div>
        </div>

        <!-- Список -->
        <div v-else-if="layout === 'list' || mode === 'trash'" class="thin-scroll min-h-0 flex-1 overflow-y-auto" @click.self="selected.clear()">
          <div class="sticky top-0 z-[1] hidden grid-cols-[28px_minmax(240px,1fr)_110px_150px_160px_40px] items-center gap-3 border-b border-separator bg-surface/95 px-4 py-2 text-xs text-muted md:grid">
            <Checkbox :model-value="allChecked" aria-label="Выбрать всё" @update:model-value="toggleAll" />
            <span>Название</span><span class="text-right">Размер</span>
            <span>{{ mode === "trash" ? "Удалено" : "Изменён" }}</span><span>{{ mode === "trash" ? "Откуда" : mode === "search" || mode === "shared" ? "Где" : "Кем" }}</span><span />
          </div>
          <div
            v-for="one in sorted"
            :key="one.id"
            class="group grid cursor-default grid-cols-[28px_minmax(0,1fr)_40px] items-center gap-3 border-b border-separator px-4 py-1.5 text-sm select-none last:border-b-0 md:grid-cols-[28px_minmax(240px,1fr)_110px_150px_160px_40px]"
            :class="[selected.has(one.id) ? 'bg-accent/10' : 'hover:bg-default/60', over === one.id ? 'ring-2 ring-accent ring-inset' : '']"
            :draggable="mode === 'folder' && canEdit(one.level)"
            @click="pick(one, $event)" @dblclick="open(one)"
            @dragstart="dragStart(one, $event)" @dragend="dragIds = []; over = 0"
            @dragover="one.type === 'folder' && dragOver(one.id, $event)" @dragleave="over === one.id && (over = 0)" @drop.prevent="one.type === 'folder' && dropOn(one.id)"
          >
            <Checkbox :model-value="selected.has(one.id)" aria-label="Выбрать" @click.stop @update:model-value="(v) => toggleOne(one, v)" />
            <span class="flex min-w-0 items-center gap-2.5">
              <FileIcon :item="one" />
              <button type="button" class="min-w-0 truncate text-left hover:underline" @click.stop="open(one)">{{ one.name }}</button>
              <Link2 v-if="one.linked" class="size-3.5 shrink-0 text-muted" title="Есть внешняя ссылка" />
              <Share2 v-if="one.shared" class="size-3.5 shrink-0 text-muted" title="Открыт доступ" />
            </span>
            <span class="hidden text-right text-muted tabular-nums md:block">{{ one.type === "file" ? size(one.size) : "" }}</span>
            <span class="hidden text-muted md:block">{{ date(mode === "trash" ? one.deletedAt : one.updatedAt) }}</span>
            <span class="hidden min-w-0 items-center gap-1.5 text-muted md:flex">
              <template v-if="mode === 'trash' || mode === 'search'"><span class="truncate">{{ where(one) }}</span></template>
              <template v-else-if="mode === 'shared'"><ChatFace :user="person(one.ownerId ?? null)" size="xs" /><span class="truncate">{{ nameOf(one.ownerId) }}</span></template>
              <template v-else-if="one.updatedBy"><ChatFace :user="person(one.updatedBy)" size="xs" /><span class="truncate">{{ nameOf(one.updatedBy) }}</span></template>
            </span>
            <Popover align="right" width="w-60">
              <template #trigger="{ toggle }"><button type="button" class="button button--ghost button--sm button--icon-only opacity-60 group-hover:opacity-100" aria-label="Действия" @click.stop="toggle"><Ellipsis class="size-4" /></button></template>
              <div class="p-1" @click.stop>
                <template v-if="mode === 'trash'">
                  <button type="button" class="menu-row" @click="restore([one])"><RotateCcw class="size-4" /> Восстановить</button>
                  <button type="button" class="menu-row text-danger" @click="forget([one])"><Trash2 class="size-4" /> Удалить навсегда</button>
                </template>
                <template v-else>
                  <button v-if="one.type === 'folder' || canPreview(one)" type="button" class="menu-row" @click="open(one)"><Eye class="size-4" /> Открыть</button>
                  <a class="menu-row" :href="fileUrl(one.id, { download: true })"><Download class="size-4" /> {{ one.type === "folder" ? "Скачать ZIP" : "Скачать" }}</a>
                  <button type="button" class="menu-row" @click="setQuery({ open: one.id })"><Info class="size-4" /> Свойства, версии, ссылки</button>
                  <template v-if="canEdit(one.level)">
                    <button type="button" class="menu-row" @click="renameOne(one)"><Pencil class="size-4" /> Переименовать</button>
                    <button type="button" class="menu-row" @click="askMove([one], false)"><FolderInput class="size-4" /> Перенести</button>
                  </template>
                  <button type="button" class="menu-row" @click="askMove([one], true)"><Copy class="size-4" /> Копировать</button>
                  <button v-if="canEdit(one.level)" type="button" class="menu-row text-danger" @click="remove([one])"><Trash2 class="size-4" /> В корзину</button>
                </template>
              </div>
            </Popover>
          </div>
          <p v-if="!items.length && !loading" class="px-4 py-12 text-center text-muted">
            {{ mode === "trash" ? "Корзина пуста" : mode === "search" ? "Ничего не нашлось" : mode === "shared" ? "С вами пока ничем не поделились" : writable ? "Папка пуста — перетащите сюда файлы или папки" : "Папка пуста" }}
          </p>
          <p v-if="loading && !items.length" class="px-4 py-12 text-center text-muted">Загружаю…</p>
          <p v-if="mode === 'trash' && items.length" class="px-4 py-3 text-xs text-muted">Удалённое хранится 30 дней, потом стирается само.</p>
        </div>

        <!-- Плитки -->
        <div v-else class="thin-scroll grid min-h-0 flex-1 auto-rows-min grid-cols-[repeat(auto-fill,minmax(140px,1fr))] gap-3 overflow-y-auto p-4" @click.self="selected.clear()">
          <div
            v-for="one in sorted"
            :key="one.id"
            class="flex cursor-default flex-col gap-1.5 rounded-2xl p-2 select-none"
            :class="[selected.has(one.id) ? 'bg-accent/10 ring-2 ring-accent/40' : 'hover:bg-default/60', over === one.id ? 'ring-2 ring-accent' : '']"
            :draggable="mode === 'folder' && canEdit(one.level)"
            @click="pick(one, $event)" @dblclick="open(one)"
            @dragstart="dragStart(one, $event)" @dragend="dragIds = []; over = 0"
            @dragover="one.type === 'folder' && dragOver(one.id, $event)" @drop.prevent="one.type === 'folder' && dropOn(one.id)"
          >
            <span class="aspect-square w-full"><FileIcon :item="one" size="lg" /></span>
            <span class="line-clamp-2 text-center text-sm break-words">{{ one.name }}</span>
            <span class="text-center text-xs text-muted">{{ one.type === "file" ? size(one.size) : date(one.updatedAt) }}</span>
          </div>
          <p v-if="!items.length && !loading" class="col-span-full py-12 text-center text-muted">{{ writable ? "Папка пуста — перетащите сюда файлы или папки" : "Пусто" }}</p>
        </div>

        <!-- Подсказка при перетаскивании -->
        <div v-if="dropping" class="pointer-events-none absolute inset-2 flex items-center justify-center rounded-2xl border-2 border-dashed border-accent bg-accent/10 text-lg font-medium text-accent">
          Отпустите, чтобы загрузить в «{{ folder?.name }}»
        </div>
      </section>
    </div>

    <!-- Очередь загрузки -->
    <div v-if="jobs.length" class="fixed right-4 bottom-4 z-50 w-80 overflow-hidden rounded-2xl bg-overlay shadow-overlay">
      <div class="flex items-center gap-2 border-b border-separator px-3 py-2 text-sm font-medium">
        <Upload class="size-4" /> {{ activeJobs ? `Загружаю: ${doneJobs} из ${jobs.length}` : `Загружено: ${doneJobs} из ${jobs.length}` }}
        <button v-if="!activeJobs" type="button" class="button button--ghost button--sm button--icon-only ml-auto" aria-label="Закрыть" @click="jobs = []"><X class="size-4" /></button>
      </div>
      <div class="thin-scroll max-h-60 overflow-y-auto">
        <div v-for="job in jobs" :key="job.id" class="px-3 py-1.5 text-xs">
          <div class="flex gap-2"><span class="min-w-0 flex-1 truncate">{{ job.name }}</span><span :class="job.state === 'fail' ? 'text-danger' : 'text-muted'">{{ job.state === "fail" ? job.error : job.state === "done" ? "готово" : job.state === "wait" ? "ждёт" : `${Math.round(job.part * 100)}%` }}</span></div>
          <div v-if="job.state === 'go'" class="mt-1 h-1 overflow-hidden rounded bg-default"><div class="h-full bg-accent transition-all" :style="{ width: `${job.part * 100}%` }" /></div>
        </div>
      </div>
    </div>

    <SidePanel :open="!!openId" :chat="null" :title="detailsName || 'Свойства'" @close="setQuery({ open: null })">
      <Details v-if="openId" :id="openId" :key="openId" :can-links="!!home?.canLinks" @loaded="(one) => (detailsName = one.name)" @changed="onChanged" @preview="(id) => setQuery({ view: id, open: null })" />
    </SidePanel>

    <Preview v-if="viewId" :items="items.length && items.some((one) => one.id === viewId) ? items : [{ id: viewId, type: 'file', name: '', size: 0, mime: null, ext: '', parentId: null, storageId: 0, createdBy: null, updatedBy: null, createdAt: null, updatedAt: null, versionId: null, level: 'read', linked: false, shared: false }]" :id="viewId" @close="setQuery({ view: null })" @go="(id) => setQuery({ view: id })" />

    <FolderPicker v-if="picker.open" :open="picker.open" :title="picker.copy ? 'Копировать в папку' : 'Перенести в папку'" :action="picker.copy ? 'Копировать сюда' : 'Перенести сюда'" :storages="storages" :exclude="picker.copy ? [] : picker.ids" @close="picker.open = false" @pick="moveTo" />

    <Modal :open="groupForm.open" title="Новый диск группы" width="max-w-md" @close="groupForm.open = false">
      <label class="mb-1 block text-sm text-muted">Название</label>
      <input v-model="groupForm.name" class="input input--full-width mb-3" placeholder="Например, «Проект Альфа»" maxlength="120" autofocus />
      <p class="mb-1 text-sm text-muted">Участники (могут загружать и менять файлы)</p>
      <div class="rounded-2xl border border-separator"><UserPick v-model="groupForm.members" /></div>
      <template #footer>
        <button type="button" class="button button--secondary" @click="groupForm.open = false">Отмена</button>
        <button type="button" class="button button--primary" @click="createGroup">Создать</button>
      </template>
    </Modal>
  </div>
</template>

<style scoped>
.side-item {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  width: 100%;
  border-radius: 0.75rem;
  padding: 0.45rem 0.65rem;
  text-align: left;
}
.side-item:hover {
  background: color-mix(in oklab, var(--default) 70%, transparent);
}
.side-item.is-active {
  background: var(--surface);
  font-weight: 500;
  box-shadow: 0 1px 2px rgb(0 0 0 / 0.06);
}
.menu-row {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  width: 100%;
  border-radius: 0.75rem;
  padding: 0.45rem 0.65rem;
  text-align: left;
  font-size: 0.875rem;
}
.menu-row:hover {
  background: var(--default);
}
.menu-row :deep(svg) {
  color: var(--muted);
}
</style>
