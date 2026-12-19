<!--
  A page in a frame as wide as a real desktop, tablet or phone, scaled down to fit (never
  up), with buttons for the width above it. The desktop is 1280px at least and takes all the
  room past that, so a big screen draws the page as wide as a big monitor shows it, not 1280px
  beside an empty strip. The settings page's Preview tab and the pick
  screen's preview share it. A new address loads in a second, hidden frame and takes the
  shown one's place as soon as its page is there (parsed, its start-up scripts run and its
  stylesheets in; its pictures may still be coming), so a click never blanks the page; while
  it loads the shown one dims. A page from another origin can't be read, and takes the place
  once it has loaded. `fill` gives the whole component a height in pixels, the frame showing
  as much of the page as fits; without it the frame is as tall as the device. The slot `bar`
  adds to the row of buttons.
-->
<script setup>
import {computed, onBeforeUnmount, onMounted, ref, watch} from 'vue';
import {t} from '@craftcms/cp';

const props = defineProps({
    src: {type: String, default: ''},
    title: {type: String, required: true},
    fill: {type: Number, default: 0},
});

// `grow`: as wide as the room, from `width` up.
const sizes = [
    {key: 'desktop', label: 'Desktop', width: 1280, height: 900, grow: true},
    {key: 'tablet', label: 'Tablet', width: 768, height: 1024},
    {key: 'mobile', label: 'Mobile', width: 375, height: 812},
];
const size = ref(sizes[0]);
const viewport = ref(null);
const bar = ref(null);
const available = ref(0);
const barHeight = ref(0);
// The frame's width, in the page's pixels.
const width = computed(() => (size.value.grow ? Math.max(size.value.width, Math.floor(available.value)) : size.value.width));
// Never scaled up: a wide screen shows a phone at its real size.
const scale = computed(() => (available.value > 0 ? Math.min(1, available.value / width.value) : 1));
// The viewport's height on the screen: what `fill` leaves under the bar (its 8px margin too), or the device's own.
const shownHeight = computed(() => (props.fill > 0
    ? Math.max(240, props.fill - barHeight.value - 8)
    : Math.round(size.value.height * scale.value)));
// The frame's own height, in the page's pixels.
const frameHeight = computed(() => (props.fill > 0 ? Math.round(shownHeight.value / scale.value) : size.value.height));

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
    stopWatching(id);
    // An older address that loads after a newer one was asked for stays out of sight.
    const newest = frames.value[frames.value.length - 1];
    if (newest?.id !== id || newest.ready) {
        return;
    }
    frames.value = [{...newest, ready: true}];
}

// Each loading frame is looked at every 100 ms until its new page is there, and shows then, without waiting for its
// pictures (a site that makes image sizes on request sends them seconds later).
const watching = new Map();

function follow(id, element) {
    if (!element || watching.has(id) || frames.value.find((frame) => frame.id === id)?.ready) {
        return;
    }
    watching.set(id, setInterval(() => {
        // A newer click took its place.
        if (!frames.value.some((frame) => frame.id === id)) {
            stopWatching(id);
            return;
        }
        let there = false;
        try {
            there = parsed(element);
        } catch {
            // A page from another origin: its load event decides.
            stopWatching(id);
            return;
        }
        if (there) {
            loaded(id);
        }
    }, 100));
}

// Whether a frame's new page can show: parsed, its start-up scripts run (DOMContentLoaded handled) and its stylesheets
// in, so it shows as it will look. Throws for a page from another origin.
function parsed(element) {
    const view = element.contentWindow;
    if (!view || view.location.href === 'about:blank') {
        return false;
    }
    const page = view.document;
    const timing = view.performance?.getEntriesByType?.('navigation')?.[0];

    return page.readyState !== 'loading'
        && (timing ? timing.domContentLoadedEventEnd > 0 : page.readyState === 'complete')
        && [...page.querySelectorAll('link[rel~="stylesheet"]')].every((link) => link.sheet !== null || link.disabled);
}

function stopWatching(id) {
    clearInterval(watching.get(id));
    watching.delete(id);
}

const observers = [];
onMounted(() => {
    if (viewport.value) {
        const observer = new ResizeObserver(([entry]) => {
            available.value = entry.contentRect.width;
        });
        observer.observe(viewport.value);
        observers.push(observer);
    }
    if (bar.value) {
        const observer = new ResizeObserver(() => {
            barHeight.value = bar.value?.offsetHeight ?? 0;
        });
        observer.observe(bar.value);
        observers.push(observer);
    }
});

onBeforeUnmount(() => {
    observers.forEach((observer) => observer.disconnect());
    [...watching.keys()].forEach(stopWatching);
});
</script>

<template>
  <div class="df-device">
    <div ref="bar" class="df-preview__bar">
      <div class="df-preview__sizes" role="group" :aria-label="t('Preview width')">
        <button
          v-for="option in sizes"
          :key="option.key"
          type="button"
          class="df-preview__size"
          :class="{'df-preview__size--on': option.key === size.key}"
          :aria-pressed="option.key === size.key ? 'true' : 'false'"
          :title="`${option.width}${option.grow ? '+' : ''} × ${option.height}`"
          @click="size = option"
        >
          {{ t(option.label) }}
        </button>
      </div>
      <span class="df-preview__scale">{{ width }} px{{ scale < 1 ? ` · ${Math.round(scale * 100)}%` : '' }}</span>
      <slot name="bar" />
    </div>
    <div
      ref="viewport"
      class="df-preview__viewport"
      :data-loading="loading ? 'true' : 'false'"
      :aria-busy="loading ? 'true' : 'false'"
      :style="{height: `${shownHeight}px`}"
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
        :style="{width: `${width}px`, height: `${frameHeight}px`, transform: `scale(${scale})`}"
        :ref="(element) => follow(frame.id, element)"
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
