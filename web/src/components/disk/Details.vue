<!-- Карточка файла или папки: сведения, версии, внешние ссылки, доступ. -->
<script setup lang="ts">
import { ref } from "vue";
import { Download, RotateCcw, Trash2, Link2, Copy, Lock, Eye } from "@lucide/vue";
import FileIcon from "./FileIcon.vue";
import RightsEditor from "./RightsEditor.vue";
import ChatFace from "../messenger/ChatFace.vue";
import UiSelect from "../UiSelect.vue";
import { getDetails, fileUrl, size, canEdit, canPreview, makeLink, dropLink, restoreVersion, dropVersion, LEVEL_LABEL, type DiskDetails } from "../../lib/disk";
import { person, nameOf } from "../../lib/tasks";
import { plural } from "../../lib/format";
import { ApiError } from "../../lib/api";
import { toast } from "../../lib/toast";

const props = defineProps<{ id: number; canLinks: boolean }>();
const emit = defineEmits<{ loaded: [one: DiskDetails]; changed: []; preview: [id: number] }>();
const one = ref<DiskDetails | null>(null);
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
async function load() {
  try {
    one.value = await getDetails(props.id);
    emit("loaded", one.value);
  } catch (error) {
    fail(error);
  }
}
load();

const dateFmt = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
const date = (iso: string | null | undefined) => (iso ? dateFmt.format(new Date(iso)) : "—");

/* Ссылки */
const password = ref("");
const days = ref<number | null>(null);
const dayOptions = [{ value: null, label: "Бессрочно" }, { value: 1, label: "1 день" }, { value: 7, label: "7 дней" }, { value: 30, label: "30 дней" }, { value: 90, label: "90 дней" }];
async function addLink() {
  try {
    const link = await makeLink(props.id, { password: password.value || undefined, days: days.value });
    one.value?.links.unshift(link);
    password.value = "";
    await copy(link.url);
    emit("changed");
  } catch (error) {
    fail(error);
  }
}
async function copy(url: string) {
  try {
    await navigator.clipboard.writeText(url);
    toast("Ссылка скопирована");
  } catch {
    toast(url);
  }
}
async function removeLink(id: number) {
  try {
    await dropLink(id);
    if (one.value) one.value.links = one.value.links.filter((l) => l.id !== id);
    emit("changed");
  } catch (error) {
    fail(error);
  }
}
async function versionBack(id: number) {
  try {
    await restoreVersion(id);
    toast("Версия восстановлена");
    load();
    emit("changed");
  } catch (error) {
    fail(error);
  }
}
async function versionDrop(id: number) {
  if (!confirm("Удалить эту версию навсегда?")) return;
  try {
    await dropVersion(id);
    load();
  } catch (error) {
    fail(error);
  }
}
</script>

<template>
  <div v-if="one" class="flex flex-col gap-4 pb-6">
    <div class="flex items-center gap-3">
      <span class="size-16 shrink-0"><FileIcon :item="one" size="lg" /></span>
      <div class="min-w-0">
        <div class="font-medium break-words">{{ one.name }}</div>
        <div class="text-sm text-muted">
          <template v-if="one.type === 'file'">{{ size(one.size) }}</template>
          <template v-else-if="one.stats">{{ plural(one.stats.files, "файл", "файла", "файлов") }} · {{ size(one.stats.bytes) }}</template>
          · {{ LEVEL_LABEL[one.level] ?? "" }}
        </div>
      </div>
    </div>
    <div class="flex flex-wrap gap-2">
      <button v-if="canPreview(one)" type="button" class="button button--secondary button--sm" @click="emit('preview', one.id)"><Eye class="size-4" /> Открыть</button>
      <a class="button button--secondary button--sm" :href="fileUrl(one.id, { download: true })"><Download class="size-4" /> {{ one.type === "folder" ? "Скачать ZIP" : "Скачать" }}</a>
    </div>
    <dl class="grid grid-cols-[120px_1fr] gap-y-1.5 text-sm">
      <dt class="text-muted">Где</dt><dd class="truncate">{{ one.crumbs.slice(0, -1).map((c) => c.name).join(" / ") || one.storage.name }}</dd>
      <dt class="text-muted">Создан</dt><dd class="flex items-center gap-1.5"><ChatFace v-if="one.createdBy" :user="person(one.createdBy)" size="xs" />{{ one.createdBy ? nameOf(one.createdBy) : "" }} {{ date(one.createdAt) }}</dd>
      <dt class="text-muted">Изменён</dt><dd class="flex items-center gap-1.5"><ChatFace v-if="one.updatedBy" :user="person(one.updatedBy)" size="xs" />{{ one.updatedBy ? nameOf(one.updatedBy) : "" }} {{ date(one.updatedAt) }}</dd>
    </dl>

    <section v-if="one.versions && one.versions.length">
      <h3 class="mb-1.5 text-sm font-semibold">Версии</h3>
      <div class="flex flex-col divide-y divide-separator rounded-xl border border-separator text-sm">
        <div v-for="(v, i) in one.versions" :key="v.id" class="flex items-center gap-2 px-3 py-2">
          <span class="w-8 text-muted tabular-nums">№{{ one.versions.length - i }}</span>
          <ChatFace v-if="v.userId" :user="person(v.userId)" size="xs" />
          <span class="min-w-0 flex-1 truncate">{{ date(v.createdAt) }} · {{ size(v.size) }}<span v-if="v.current" class="ml-1 text-success">текущая</span></span>
          <a class="button button--ghost button--sm button--icon-only" :href="fileUrl(one.id, { download: true, version: v.id })" aria-label="Скачать версию" title="Скачать"><Download class="size-4" /></a>
          <template v-if="!v.current && canEdit(one.level)">
            <button type="button" class="button button--ghost button--sm button--icon-only" title="Сделать текущей" aria-label="Сделать текущей" @click="versionBack(v.id)"><RotateCcw class="size-4" /></button>
            <button type="button" class="button button--ghost button--sm button--icon-only" title="Удалить версию" aria-label="Удалить версию" @click="versionDrop(v.id)"><Trash2 class="size-4" /></button>
          </template>
        </div>
      </div>
      <p class="mt-1 text-xs text-muted">Новая версия появляется, когда в папку загружают файл с тем же именем.</p>
    </section>

    <section v-if="canEdit(one.level)">
      <h3 class="mb-1.5 text-sm font-semibold">Внешние ссылки</h3>
      <div v-for="link in one.links" :key="link.id" class="mb-1.5 flex items-center gap-2 rounded-xl border border-separator px-3 py-2 text-sm">
        <Link2 class="size-4 shrink-0 text-muted" />
        <span class="min-w-0 flex-1">
          <span class="block truncate">{{ link.url }}</span>
          <span class="block text-xs text-muted"><Lock v-if="link.password" class="inline size-3" /> {{ link.expiresAt ? `до ${date(link.expiresAt)}` : "бессрочно" }} · скачиваний {{ link.downloads }}</span>
        </span>
        <button type="button" class="button button--ghost button--sm button--icon-only" title="Копировать" aria-label="Копировать" @click="copy(link.url)"><Copy class="size-4" /></button>
        <button type="button" class="button button--ghost button--sm button--icon-only" title="Отключить ссылку" aria-label="Отключить ссылку" @click="removeLink(link.id)"><Trash2 class="size-4" /></button>
      </div>
      <div v-if="canLinks" class="flex flex-wrap items-center gap-2">
        <input v-model="password" type="text" class="input h-8 w-36 text-sm" placeholder="Пароль (необяз.)" autocomplete="off" />
        <UiSelect v-model="days" class="w-36" size="sm" :options="dayOptions" aria-label="Срок" />
        <button type="button" class="button button--primary button--sm" @click="addLink"><Link2 class="size-4" /> Создать ссылку</button>
      </div>
      <p v-else-if="!one.links.length" class="text-sm text-muted">Внешние ссылки для вашей роли закрыты.</p>
    </section>

    <section v-if="one.level === 'full'">
      <h3 class="mb-1.5 text-sm font-semibold">{{ one.parentId ? "Доступ" : "Доступ ко всему диску" }}</h3>
      <RightsEditor :object-id="one.id" :is-root="!one.parentId" />
    </section>
  </div>
  <p v-else class="py-10 text-center text-muted">Загружаю…</p>
</template>
