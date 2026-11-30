<!-- Аватар группы: картинка или буквы в цвете группы (квадрат со скруглением). -->
<script setup lang="ts">
import { computed } from "vue";
import { groupAvatar, groupHue, initialsOf } from "../../lib/groups";

const props = withDefaults(defineProps<{ group: { id: number; name: string; avatar: string | null }; size?: "sm" | "md" | "lg" | "xl" }>(), { size: "md" });
const SIZE = { sm: "size-8 text-xs rounded-lg", md: "size-11 text-sm rounded-xl", lg: "size-14 text-base rounded-2xl", xl: "size-20 text-2xl rounded-3xl" };
const src = computed(() => groupAvatar(props.group));
</script>

<template>
  <span class="relative inline-flex shrink-0 items-center justify-center overflow-hidden font-semibold select-none" :class="[SIZE[size], src ? '' : 'hue-face']" :style="{ '--hue': groupHue(group.id) }" role="img" :aria-label="group.name">
    <img v-if="src" :src="src" alt="" class="block size-full object-cover" loading="lazy" decoding="async" draggable="false" />
    <span v-else class="initials">{{ initialsOf(group.name) }}</span>
  </span>
</template>
