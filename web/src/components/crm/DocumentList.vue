<!-- Документы сделки или лида: и перенесённые из Битрикс24, и созданные
     у нас из шаблонов. PDF открывается в новой вкладке, Word скачивается.
     У созданных у нас — меню: отправить клиенту, на регистрацию (договор),
     удалить; статус регистрации — меткой. -->
<script setup lang="ts">
import { ref } from "vue";
import { FileText, Download, MoreHorizontal, Send, Stamp, Trash2, FileType } from "@lucide/vue";
import Popover from "../Popover.vue";
import HueChip from "../HueChip.vue";
import Modal from "../messenger/Modal.vue";
import DocumentSend from "./DocumentSend.vue";
import { apiUrl, ApiError } from "../../lib/api";
import { can } from "../../lib/access";
import { toast } from "../../lib/toast";
import { STATUS_HUES, STATUS_TITLES, registerDocument, deleteDocument, type DocRow } from "../../lib/documents";
import type { CrmDocument } from "../../lib/crm";

defineProps<{ rows: (CrmDocument | DocRow)[]; actions?: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const day = (value: string | null) => (value ? new Date(value).toLocaleDateString("ru-RU") : "");
const size = (bytes: number) => (bytes > 1048576 ? `${(bytes / 1048576).toFixed(1)} МБ` : `${Math.max(1, Math.round(bytes / 1024))} КБ`);
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
const doc = (one: CrmDocument | DocRow) => one as DocRow;

const menus = new Map<number, InstanceType<typeof Popover> | null>();
const setMenu = (id: number) => (el: unknown) => menus.set(id, el as InstanceType<typeof Popover> | null);
const close = (id: number) => menus.get(id)?.close();

const sending = ref<DocRow | null>(null);
const registering = ref<DocRow | null>(null);
const comment = ref("");
const removing = ref<DocRow | null>(null);
const busy = ref(false);

async function register() {
  if (!registering.value) return;
  busy.value = true;
  try {
    await registerDocument(registering.value.id, comment.value.trim());
    toast("Договор отправлен на регистрацию", "success");
    registering.value = null;
    emit("changed");
  } catch (error) {
    fail(error);
  } finally {
    busy.value = false;
  }
}
async function remove() {
  if (!removing.value) return;
  busy.value = true;
  try {
    await deleteDocument(removing.value.id);
    removing.value = null;
    emit("changed");
  } catch (error) {
    fail(error);
  } finally {
    busy.value = false;
  }
}
const canRegister = (one: DocRow) => can("documents", "register") && one.status !== "review" && one.status !== "approved";
</script>

<template>
  <div class="divide-y divide-separator">
    <div v-for="one in rows" :key="one.id" class="flex items-center gap-2 py-2 text-sm first:pt-0 last:pb-0">
      <FileText class="size-4 shrink-0 text-muted" />
      <span class="min-w-0 flex-1">
        <span class="flex min-w-0 items-center gap-2">
          <a v-if="one.file" :href="apiUrl(`crm/documents/${one.id}/file`)" target="_blank" rel="noopener" class="link block min-w-0 truncate font-medium">{{ one.title }}</a>
          <span v-else class="block min-w-0 truncate font-medium">{{ one.title }}</span>
          <HueChip v-if="doc(one).status" :hue="STATUS_HUES[doc(one).status!]" class="shrink-0">{{ STATUS_TITLES[doc(one).status!] }}</HueChip>
        </span>
        <span class="block truncate text-xs text-muted">{{ [doc(one).myCompany ? `от ${doc(one).myCompany}` : one.template, day(one.createdAt), one.file ? size(one.file.size) : "файл не сохранился", doc(one).sentAt ? `отправлен ${day(doc(one).sentAt)}` : ""].filter(Boolean).join(" · ") }}</span>
        <span v-if="doc(one).status === 'rejected' && doc(one).reviewComment" class="block text-xs text-danger">Причина: {{ doc(one).reviewComment }}</span>
      </span>
      <a v-if="doc(one).docx" :href="apiUrl(`crm/documents/${one.id}/file?format=docx`)" class="button button--ghost button--sm button--icon-only" aria-label="Скачать Word" title="Скачать Word"><FileType class="size-4" /></a>
      <a v-if="one.file" :href="apiUrl(`crm/documents/${one.id}/file?download=1`)" class="button button--ghost button--sm button--icon-only" aria-label="Скачать" title="Скачать"><Download class="size-4" /></a>
      <Popover v-if="actions && doc(one).generated" :ref="setMenu(one.id)" width="w-64">
        <template #trigger="{ toggle }">
          <button type="button" class="button button--ghost button--sm button--icon-only" aria-label="Ещё" title="Ещё" @click="toggle"><MoreHorizontal class="size-4" /></button>
        </template>
        <button v-if="can('documents', 'create')" type="button" class="menu-row" @click="sending = doc(one); close(one.id)"><Send class="size-4" />Отправить клиенту</button>
        <button v-if="canRegister(doc(one))" type="button" class="menu-row" @click="registering = doc(one); comment = ''; close(one.id)"><Stamp class="size-4" />{{ doc(one).status === "rejected" ? "Снова на регистрацию" : "На регистрацию" }}</button>
        <button v-if="doc(one).status !== 'review' && doc(one).status !== 'approved'" type="button" class="menu-row text-danger" @click="removing = doc(one); close(one.id)"><Trash2 class="size-4" />Удалить</button>
      </Popover>
    </div>
  </div>

  <DocumentSend v-if="sending" :doc="sending" @close="sending = null" @sent="sending = null; emit('changed')" />

  <Modal :open="!!registering" title="Регистрация договора" @close="registering = null">
    <p class="text-sm">«{{ registering?.title }}» уйдёт юристу. Когда его зарегистрируют или вернут, придёт уведомление.</p>
    <label class="mt-3 flex flex-col gap-1 text-sm">Комментарий юристу
      <textarea v-model="comment" class="textarea min-h-20" maxlength="2000" placeholder="Необязательно: предоплата, сроки, особые условия" />
    </label>
    <template #footer>
      <button type="button" class="button button--ghost" @click="registering = null">Отмена</button>
      <button type="button" class="button button--primary" :disabled="busy" @click="register">Отправить</button>
    </template>
  </Modal>

  <Modal :open="!!removing" title="Удалить документ?" @close="removing = null">
    <p class="text-sm">«{{ removing?.title }}» и его файлы удалятся. Номер из нумератора не вернётся.</p>
    <template #footer>
      <button type="button" class="button button--ghost" @click="removing = null">Отмена</button>
      <button type="button" class="button button--danger" :disabled="busy" @click="remove">Удалить</button>
    </template>
  </Modal>
</template>
