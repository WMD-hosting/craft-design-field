<!--
  A page in a frame as wide as a real desktop, tablet or phone, scaled down to fit (never
  up), with buttons for the width above it: the settings page's Preview tab and the pick
  screen's preview share it. A new address loads in a second, hidden frame and takes the
  shown one's place once it has loaded, so a click never blanks the page; while it loads the
  shown one dims. The slot `bar` adds to the row of buttons.
-->
<script setup>
import {computed, onBeforeUnmount, onMounted, ref, watch} from 'vue';
import {t} from '@craftcms/cp';

const props = defineProps({
    src: {type: String, default: ''},
    title: {type: String, required: true},
});

const sizes = [
    {key: 'desktop', label: 'Desktop', width: 1280, height: 900},
    {key: 'tablet', label: 'Tablet', width: 768, height: 1024},
    {key: 'mobile', label: 'Mobile', width: 375, height: 812},
];
const size = ref(sizes[0]);
const viewport = ref(null);
const available = ref(0);
// Never scaled up: a wide screen shows a phone at its real size.
const scale = computed(() => (available.value > 0 ? Math.min(1, available.value / size.value.width) : 1));

// The frames on the page: the one shown, and the newest while it loads.
let next = 0;
const frames = ref([]);
const loading = computed(() => frames.value.some((frame) => !frame.ready));

watch(() => props.src, (src) => {
    if (!src) {
        frames.value = [];
        return;
    }
    const shown = frames.value.filter((frame) => frame.ready).slice(-1);
    frames.value = [...shown, {id: ++next, src, ready: false}];
}, {immediate: true});

function loaded(id) {
    // An older address that loads after a newer one was asked for stays out of sight.
    const newest = frames.value[frames.value.length - 1];
    if (newest?.id !== id) {
        return;
    }
    frames.value = [{...newest, ready: true}];
}

let observer = null;
onMounted(() => {
    if (viewport.value) {
        observer = new ResizeObserver(([entry]) => {
            available.value = entry.contentRect.width;
        });
        observer.observe(viewport.value);
    }
});

onBeforeUnmount(() => observer?.disconnect());
</script>

<template>
  <div class="df-device">
    <div class="df-preview__bar">
      <div class="df-preview__sizes" role="group" :aria-label="t('Preview width')">
        <button
          v-for="option in sizes"
          :key="option.key"
          type="button"
          class="df-preview__size"
          :class="{'df-preview__size--on': option.key === size.key}"
          :aria-pressed="option.key === size.key ? 'true' : 'false'"
          :title="`${option.width} × ${option.height}`"
          @click="size = option"
        >
          {{ t(option.label) }}
        </button>
      </div>
      <span class="df-preview__scale">{{ size.width }} px{{ scale < 1 ? ` · ${Math.round(scale * 100)}%` : '' }}</span>
      <slot name="bar" />
    </div>
    <div
      ref="viewport"
      class="df-preview__viewport"
      :data-loading="loading ? 'true' : 'false'"
      :aria-busy="loading ? 'true' : 'false'"
      :style="{height: `${Math.round(size.height * scale)}px`}"
    >
      <iframe
        v-for="frame in frames"
        :key="frame.id"
        class="df-preview__frame"
        :class="{'df-preview__frame--next': !frame.ready && frames.length > 1}"
        :title="title"
        :src="frame.src"
        :tabindex="frame.ready || frames.length === 1 ? undefined : -1"
        :aria-hidden="frame.ready || frames.length === 1 ? undefined : 'true'"
        :style="{width: `${size.width}px`, height: `${size.height}px`, transform: `scale(${scale})`}"
        @load="loaded(frame.id)"
      />
    </div>
  </div>
</template>

<style>
.df-preview__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--c-spacing-sm, 8px) var(--c-spacing-md, 12px);
  margin-bottom: var(--c-spacing-sm, 8px);
}

.df-preview__sizes {
  display: inline-flex;
}

.df-preview__size {
  box-sizing: border-box;
  height: var(--c-size-control-sm, 1.875rem);
  margin: 0 -1px 0 0;
  padding: 0 0.75rem;
  border: 1px solid var(--c-form-control-border-color, #cdd5df);
  background: transparent;
  color: inherit;
  font: inherit;
  font-size: var(--c-text-sm, 0.875rem);
  cursor: pointer;
}

.df-preview__size:first-child {
  border-radius: var(--c-form-control-radius, 4px) 0 0 var(--c-form-control-radius, 4px);
}

.df-preview__size:last-child {
  border-radius: 0 var(--c-form-control-radius, 4px) var(--c-form-control-radius, 4px) 0;
}

.df-preview__size--on {
  border-color: var(--c-color-neutral-fill-loud, #5f6c7b);
  background: var(--c-color-neutral-fill-loud, #5f6c7b);
  color: var(--c-color-neutral-on-loud, #fff);
}

.df-preview__size:focus-visible {
  position: relative;
  outline: 2px solid var(--c-color-accent-border-loud, #2563eb);
  outline-offset: 2px;
}

.df-preview__scale {
  font-size: var(--c-text-sm, 0.875rem);
  opacity: 0.7;
}

.df-preview__viewport {
  position: relative;
  overflow: hidden;
  border: 1px solid var(--c-form-control-border-color, #cdd5df);
  border-radius: var(--c-form-control-radius, 4px);
  background: #fff;
}

.df-preview__frame {
  display: block;
  border: 0;
  transform-origin: 0 0;
  transition: opacity 0.15s;
}

/* The next page loads behind the shown one, out of sight. */
.df-preview__frame--next {
  position: absolute;
  inset: 0 auto auto 0;
  visibility: hidden;
}

.df-preview__viewport[data-loading='true'] .df-preview__frame:not(.df-preview__frame--next) {
  opacity: 0.55;
}

@media (prefers-reduced-motion: reduce) {
  .df-preview__frame {
    transition: none;
  }
}
</style>
