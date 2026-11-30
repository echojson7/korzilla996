<!-- Отправка документа клиенту на почту: адреса (почты компании и контакта
     подставлены), тема, текст, PDF или Word вложением. -->
<script setup lang="ts">
import { onMounted, ref } from "vue";
import { X } from "@lucide/vue";
import Modal from "../messenger/Modal.vue";
import Segmented from "../Segmented.vue";
import { ApiError } from "../../lib/api";
import { toast } from "../../lib/toast";
import { documentEmails, sendDocument, type DocRow } from "../../lib/documents";

const props = defineProps<{ doc: DocRow }>();
const emit = defineEmits<{ close: []; sent: [] }>();

const to = ref<string[]>([]);
const known = ref<string[]>([]);
const typed = ref("");
const subject = ref("");
const text = ref("");
const format = ref<"pdf" | "docx">(props.doc.file?.mime === "application/pdf" ? "pdf" : "docx");
const ready = ref(true);
const busy = ref(false);
const loaded = ref(false);

onMounted(async () => {
  try {
    const out = await documentEmails(props.doc.id);
    known.value = out.emails;
    to.value = out.emails.slice(0, 1);
    subject.value = out.subject;
    text.value = out.text;
    ready.value = out.mailReady;
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
  } finally {
    loaded.value = true;
  }
});

function add() {
  for (const one of typed.value.split(/[\s,;]+/).map((s) => s.trim()).filter(Boolean)) {
    if (!to.value.includes(one)) to.value.push(one);
  }
  typed.value = "";
}
const toggle = (one: string) => (to.value = to.value.includes(one) ? to.value.filter((x) => x !== one) : [...to.value, one]);

async function send() {
  add();
  if (!to.value.length) return toast("Кому отправить?", "danger");
  busy.value = true;
  try {
    await sendDocument(props.doc.id, { to: to.value, subject: subject.value, text: text.value, format: format.value });
    toast(`Отправлено: ${to.value.join(", ")}`, "success");
    emit("sent");
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не отправилось", "danger");
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <Modal open title="Отправить клиенту" width="max-w-lg" @close="emit('close')">
    <p v-if="loaded && !ready" class="mb-3 rounded-xl bg-warning-soft px-3 py-2 text-sm text-warning-soft-foreground">Почта портала ещё не настроена: письмо не уйдёт, пока администратор не подключит SMTP.</p>
    <div class="flex flex-col gap-3 text-sm">
      <div class="flex flex-col gap-1">
        <span>Кому</span>
        <div v-if="known.length" class="flex flex-wrap gap-1.5">
          <button v-for="one in known" :key="one" type="button" class="chip chip--sm" :class="to.includes(one) ? 'chip--accent' : 'chip--default'" @click="toggle(one)">{{ one }}</button>
        </div>
        <div class="flex flex-wrap items-center gap-1.5">
          <span v-for="one in to.filter((x) => !known.includes(x))" :key="one" class="chip chip--sm chip--accent">{{ one }}<button type="button" aria-label="Убрать" @click="toggle(one)"><X class="size-3" /></button></span>
          <input v-model="typed" class="input min-w-48 flex-1" type="email" placeholder="Другой адрес, Enter — добавить" @keydown.enter.prevent="add" @blur="add" />
        </div>
      </div>
      <label class="flex flex-col gap-1">Тема<input v-model="subject" class="input" maxlength="250" /></label>
      <label class="flex flex-col gap-1">Письмо<textarea v-model="text" class="textarea min-h-32" maxlength="10000" /></label>
      <div class="flex items-center gap-2">
        <span>Вложение</span>
        <Segmented v-model="format" label="Формат вложения" :items="[{ key: 'pdf', label: 'PDF' }, ...(doc.docx ? [{ key: 'docx', label: 'Word' }] : [])]" />
        <span class="min-w-0 truncate text-muted">{{ doc.title }}</span>
      </div>
    </div>
    <template #footer>
      <button type="button" class="button button--ghost" @click="emit('close')">Отмена</button>
      <button type="button" class="button button--primary" :disabled="busy || !ready" @click="send">Отправить</button>
    </template>
  </Modal>
</template>
