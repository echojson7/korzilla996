<!-- Всплывающая карточка звонящего, как в Битрикс24: при входящем сотруднику
     (по внутреннему номеру, линии или ответственному за клиента) приходит
     событие call — кто звонит, компания, открытые сделки, ссылка на
     карточку. После конца разговора карточка сама прячется. -->
<script setup lang="ts">
import { computed, onBeforeUnmount, reactive } from "vue";
import { PhoneIncoming, PhoneOutgoing, PhoneMissed, X, Briefcase, ExternalLink, Magnet, UserRoundX } from "@lucide/vue";
import { on } from "../../lib/realtime";
import { href } from "../../lib/router";
import { money } from "../../lib/format";
import { clientHref, duration, statusTitle, type CallCard } from "../../lib/telephony";

const cards = reactive(new Map<number, CallCard>());
const timers = new Map<number, ReturnType<typeof setTimeout>>();

function hideLater(id: number, ms: number) {
  clearTimeout(timers.get(id));
  timers.set(id, setTimeout(() => close(id), ms));
}
function close(id: number) {
  clearTimeout(timers.get(id));
  timers.delete(id);
  cards.delete(id);
}

const off = on("call", (event) => {
  const call = event.call as CallCard | undefined;
  if (!call?.id) return;
  const live = call.status === "ringing" || call.status === "talking";
  /* Конец звонка, которого не видели, не показываем. */
  if (!live && !cards.has(call.id)) return;
  cards.set(call.id, call);
  if (live) clearTimeout(timers.get(call.id));
  else hideLater(call.id, call.status === "missed" ? 60_000 : 12_000);
});
onBeforeUnmount(() => {
  off();
  timers.forEach((one) => clearTimeout(one));
});

const list = computed(() => [...cards.values()].slice(-3).reverse());
const iconOf = (one: CallCard) => (one.status === "missed" ? PhoneMissed : one.direction === "in" ? PhoneIncoming : PhoneOutgoing);
const headOf = (one: CallCard) => (one.status === "ringing" ? (one.direction === "in" ? "Входящий звонок" : "Исходящий звонок") : one.status === "talking" ? "Идёт разговор" : one.status === "answered" ? `Разговор завершён${one.duration ? ` · ${duration(one.duration)}` : ""}` : statusTitle(one));
const kindTitle = { contact: "Контакт", company: "Компания", lead: "Лид" } as const;
</script>

<template>
  <div class="pointer-events-none fixed right-3 bottom-3 z-[60] flex w-[min(360px,calc(100vw-1.5rem))] flex-col gap-2" aria-live="polite">
    <article v-for="one in list" :key="one.id" class="call pointer-events-auto" :class="{ 'call--ring': one.status === 'ringing', 'call--missed': one.status === 'missed' }">
      <header class="flex items-center gap-3">
        <span class="call__icon"><component :is="iconOf(one)" class="size-5" /></span>
        <div class="min-w-0 flex-1">
          <p class="text-xs text-muted">{{ headOf(one) }}<template v-if="one.line"> · {{ one.line }}</template></p>
          <p class="truncate text-lg font-semibold tabular-nums">{{ one.phone ?? "Номер скрыт" }}</p>
        </div>
        <button type="button" class="button button--ghost button--sm button--icon-only -mt-3 -mr-2" aria-label="Скрыть" @click="close(one.id)"><X class="size-4" /></button>
      </header>

      <a v-if="one.client" :href="clientHref(one.client) ?? undefined" class="mt-3 flex items-center gap-2 rounded-xl bg-surface-secondary px-3 py-2 hover:bg-default">
        <div class="min-w-0 flex-1">
          <p class="truncate font-medium">{{ one.client.title }}</p>
          <p class="truncate text-xs text-muted">{{ kindTitle[one.client.kind] }}<template v-if="one.client.sub"> · {{ one.client.sub }}</template><template v-if="one.client.stage"> · {{ one.client.stage }}</template></p>
        </div>
        <span v-if="one.leadCreated" class="chip chip--sm chip--soft chip--accent shrink-0"><Magnet class="size-3" /><span class="chip__label">новый лид</span></span>
        <ExternalLink class="size-4 shrink-0 text-muted" />
      </a>
      <p v-else class="mt-3 flex items-center gap-2 rounded-xl bg-surface-secondary px-3 py-2 text-sm text-muted"><UserRoundX class="size-4" />Номера нет в CRM</p>

      <ul v-if="one.deals.length" class="mt-2 flex flex-col gap-0.5">
        <li v-for="deal in one.deals.slice(0, 3)" :key="deal.id">
          <a :href="href('/deals', { open: deal.id })" class="flex items-center gap-2 rounded-lg px-2 py-1 text-sm hover:bg-surface-secondary">
            <Briefcase class="size-3.5 shrink-0 text-muted" />
            <span class="min-w-0 flex-1 truncate">{{ deal.title }}</span>
            <span v-if="deal.stage" class="size-2 shrink-0 rounded-full" :style="{ background: deal.color ?? 'var(--accent)' }" :title="deal.stage" />
            <span v-if="deal.amount" class="shrink-0 text-xs text-muted tabular-nums">{{ money(deal.amount) }}</span>
          </a>
        </li>
        <li v-if="one.deals.length > 3" class="px-2 text-xs text-muted">и ещё {{ one.deals.length - 3 }}</li>
      </ul>
    </article>
  </div>
</template>

<style scoped>
.call {
  padding: 0.875rem 1rem 1rem;
  border: 1px solid var(--separator);
  border-radius: 1.25rem;
  background: var(--surface);
  box-shadow: 0 12px 36px rgb(0 0 0 / 0.18);
}
.call__icon {
  display: grid;
  place-items: center;
  width: 2.5rem;
  height: 2.5rem;
  flex-shrink: 0;
  border-radius: 999px;
  color: var(--accent);
  background: color-mix(in oklab, var(--accent) 14%, transparent);
}
.call--ring .call__icon {
  color: white;
  background: var(--success);
  animation: ring 1.2s ease-in-out infinite;
}
.call--missed .call__icon {
  color: var(--danger);
  background: color-mix(in oklab, var(--danger) 12%, transparent);
}
@keyframes ring {
  0%, 100% { transform: rotate(0); }
  10%, 30% { transform: rotate(-12deg); }
  20%, 40% { transform: rotate(12deg); }
  50% { transform: rotate(0); }
}
@media (prefers-reduced-motion: reduce) {
  .call--ring .call__icon { animation: none; }
}
</style>
