<!-- Строка звонка: направление и итог значком, номер, кто говорил, когда,
     сколько; запись — плеер по щелчку (ссылку даёт сервер портала). -->
<script setup lang="ts">
import { computed, ref } from "vue";
import { PhoneIncoming, PhoneOutgoing, PhoneMissed, Play, Magnet, ListChecks } from "@lucide/vue";
import ChatFace from "../messenger/ChatFace.vue";
import { apiUrl } from "../../lib/api";
import { href } from "../../lib/router";
import { person, nameOf } from "../../lib/tasks";
import { clientHref, duration, statusTitle, type CallRow } from "../../lib/telephony";

const props = defineProps<{ call: CallRow; showClient?: boolean }>();
const playing = ref(false);
const missed = computed(() => props.call.status === "missed");
const icon = computed(() => (missed.value ? PhoneMissed : props.call.direction === "in" ? PhoneIncoming : PhoneOutgoing));
const when = computed(() => (props.call.startedAt ? new Date(props.call.startedAt).toLocaleString("ru-RU", { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" }) : ""));
</script>

<template>
  <div class="flex flex-col gap-1.5 py-2">
    <div class="flex min-w-0 items-center gap-3">
      <span class="grid size-8 shrink-0 place-items-center rounded-full" :class="missed ? 'bg-danger/10 text-danger' : 'bg-accent/10 text-accent'"><component :is="icon" class="size-4" /></span>
      <div class="min-w-0 flex-1">
        <div class="flex min-w-0 items-center gap-1.5 text-sm">
          <span class="font-medium" :class="missed ? 'text-danger' : ''">{{ call.direction === "in" ? "Входящий" : "Исходящий" }}</span>
          <span class="truncate tabular-nums text-muted">{{ call.phone }}</span>
          <span v-if="call.leadCreated" class="chip chip--sm chip--soft chip--accent shrink-0" title="Лид создан по этому звонку"><Magnet class="size-3" /><span class="chip__label">новый лид</span></span>
        </div>
        <div class="flex min-w-0 flex-wrap items-center gap-x-2 text-xs text-muted">
          <span>{{ when }}</span>
          <span>{{ call.status === "answered" ? duration(call.duration) || "меньше секунды" : statusTitle(call) }}</span>
          <span v-if="call.line" class="truncate">· {{ call.line }}</span>
          <a v-if="showClient && call.client" :href="clientHref(call.client) ?? undefined" class="truncate hover:text-accent">· {{ call.client.title }}</a>
          <a v-if="call.taskId" :href="href('/tasks', { open: call.taskId })" class="inline-flex items-center gap-0.5 hover:text-accent"><ListChecks class="size-3" />задача</a>
        </div>
      </div>
      <span v-if="call.userId" class="hidden shrink-0 items-center gap-1.5 text-xs text-muted sm:flex"><ChatFace :user="person(call.userId)" size="xs" />{{ nameOf(call.userId) }}</span>
      <button v-if="call.hasRecord && !playing" type="button" class="button button--ghost button--sm button--icon-only" aria-label="Прослушать запись" title="Прослушать запись" @click="playing = true"><Play class="size-4" /></button>
    </div>
    <audio v-if="playing" :src="apiUrl(`telephony/calls/${call.id}/record`)" controls autoplay preload="none" class="h-9 w-full" />
    <p v-if="call.comment" class="pl-11 text-xs whitespace-pre-line">{{ call.comment }}</p>
  </div>
</template>
