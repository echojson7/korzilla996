<!-- Кнопка рабочего дня в шапке, как в Битрикс24: «Начать день», идущий
     счётчик отработанного, перерыв. Щелчок — панель: начало, перерывы,
     опоздание, кнопки «Перерыв / Продолжить / Закончить день» и ссылка на
     историю и отчёт. -->
<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { Play, Pause, Square, Coffee, Timer, CalendarClock, TriangleAlert } from "@lucide/vue";
import Popover from "../components/Popover.vue";
import { href } from "../lib/router";
import { toast } from "../lib/toast";
import { ApiError } from "../lib/api";
import { tm, timemanEnabled, startTimeman, startDay, pauseDay, resumeDay, stopDay, liveWorked, liveBreaks, hm, clock } from "../lib/timeman";

watch(timemanEnabled, (on) => on && startTimeman(), { immediate: true });

const now = ref(Date.now());
const tick = setInterval(() => (now.value = Date.now()), 15_000);
onBeforeUnmount(() => clearInterval(tick));

const day = computed(() => tm.day);
/* Сегодняшний закрытый день — кнопка снова «Начать» (продолжить), но со сводкой. */
const state = computed(() => (!day.value ? "none" : day.value.status));
const worked = computed(() => liveWorked(day.value, now.value));
const breaks = computed(() => liveBreaks(day.value, now.value));
const norm = computed(() => tm.schedule.hours * 3600);
const percent = computed(() => Math.min(100, Math.round((worked.value / norm.value) * 100)));
const dateFmt = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "long" });

const pop = ref<{ close: () => void } | null>(null);
async function run(fn: () => Promise<void>, done: string) {
  try {
    await fn();
    now.value = Date.now();
    toast(done, "success");
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
  }
}
const begin = () => run(startDay, "Рабочий день начат");
const pause = () => run(pauseDay, "Перерыв");
const resume = () => run(resumeDay, "С возвращением!");
function finish() {
  if (!confirm(day.value?.stale ? "Закончить прошлый рабочий день? Конец запишется концом тех суток — время потом поправит руководитель." : "Закончить рабочий день?")) return;
  run(stopDay, "Рабочий день закончен").then(() => pop.value?.close());
}
</script>

<template>
  <Popover v-if="timemanEnabled && tm.loaded && (tm.can.use || day)" ref="pop" width="w-80">
    <template #trigger="{ toggle }">
      <button
        type="button"
        class="glass-light flex h-9 items-center gap-1.5 rounded-xl px-2.5 text-sm font-medium tabular-nums"
        :class="{ 'workday--late': day?.stale }"
        :title="state === 'none' ? 'Начать рабочий день' : 'Рабочий день'"
        @click="toggle"
      >
        <TriangleAlert v-if="day?.stale" class="size-4" />
        <Timer v-else-if="state === 'open'" class="size-4" />
        <Coffee v-else-if="state === 'paused'" class="size-4" />
        <Play v-else class="size-4" />
        <span v-if="state === 'none'" class="hidden sm:inline">Начать день</span>
        <span v-else-if="state === 'paused'" class="hidden sm:inline">Перерыв</span>
        <span v-else>{{ hm(worked) }}</span>
      </button>
    </template>

    <div class="flex flex-col gap-3 p-3">
      <div class="flex items-center gap-2">
        <CalendarClock class="size-4 text-muted" />
        <p class="flex-1 text-sm font-semibold">
          <template v-if="!day">Рабочий день не начат</template>
          <template v-else>Рабочий день {{ dateFmt.format(new Date(day.date + "T12:00")) }}</template>
        </p>
        <span v-if="day" class="chip chip--sm" :class="day.status === 'open' ? 'chip--success' : day.status === 'paused' ? 'chip--warning' : 'chip--default'">
          {{ day.status === "open" ? "идёт" : day.status === "paused" ? "перерыв" : "закончен" }}
        </span>
      </div>

      <p v-if="day?.stale" class="rounded-xl bg-danger/10 px-3 py-2 text-sm text-danger">Прошлый рабочий день не закончен. Закончите его, чтобы начать новый.</p>

      <template v-if="day">
        <div>
          <div class="flex items-baseline justify-between">
            <span class="text-3xl font-light tabular-nums">{{ hm(worked) }}</span>
            <span class="text-xs text-muted">из {{ tm.schedule.hours }} ч по графику</span>
          </div>
          <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-default"><div class="h-full rounded-full bg-accent transition-[width]" :style="{ width: `${percent}%` }" /></div>
        </div>
        <dl class="grid grid-cols-2 gap-x-3 gap-y-1 text-sm">
          <dt class="text-muted">Начало</dt>
          <dd class="tabular-nums">{{ clock(day.startedAt) }}<span v-if="day.late" class="ml-1 text-danger">опоздание {{ hm(day.late * 60) }}</span></dd>
          <dt class="text-muted">Перерывы</dt>
          <dd class="tabular-nums">{{ hm(breaks) }}<span v-if="day.status === 'paused'" class="ml-1 text-muted">с {{ clock(day.pausedAt) }}</span></dd>
          <template v-if="day.endedAt">
            <dt class="text-muted">Конец</dt>
            <dd class="tabular-nums">{{ clock(day.endedAt) }}</dd>
          </template>
        </dl>
      </template>
      <p v-else class="text-sm text-muted">По графику начало в {{ tm.schedule.start }}, {{ tm.schedule.hours }} ч в день.</p>

      <div v-if="tm.can.use" class="flex flex-wrap gap-2">
        <button v-if="!day || (day.status === 'closed' && !day.stale)" type="button" class="button button--primary button--sm flex-1" :disabled="tm.busy" @click="begin">
          <Play class="size-4" />{{ day ? "Продолжить день" : "Начать рабочий день" }}
        </button>
        <template v-else>
          <button v-if="day.status === 'open' && !day.stale" type="button" class="button button--secondary button--sm flex-1" :disabled="tm.busy" @click="pause"><Pause class="size-4" />Перерыв</button>
          <button v-if="day.status === 'paused' && !day.stale" type="button" class="button button--primary button--sm flex-1" :disabled="tm.busy" @click="resume"><Play class="size-4" />Продолжить</button>
          <button v-if="day.status !== 'closed'" type="button" class="button button--danger-soft button--sm flex-1" :disabled="tm.busy" @click="finish"><Square class="size-4" />Закончить день</button>
        </template>
      </div>
      <a :href="href('/worktime')" class="text-center text-sm text-accent hover:underline" @click="pop?.close()">История и отчёт</a>
    </div>
  </Popover>
</template>

<style scoped>
.workday--late { background: color-mix(in oklab, var(--danger) 70%, transparent); }
</style>
