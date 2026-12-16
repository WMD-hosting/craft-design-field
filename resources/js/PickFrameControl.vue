<!--
  The `design-field:pick-frame` Control: the element itself, beside the choices of the pick
  screen (PickController). It loads the preview page with the choice the screen's option
  control holds, again after each click; the page in view stays until the next one is there.
  It holds no value of its own.

  The frame stays in view while the choices scroll, as tall as the screen's visible part. A
  handle on its right edge drags the line between it and the choices: the two fields' row of
  the screen's grid becomes two columns in that ratio, kept per browser for the next pick.
  Where the screen is too narrow for two columns, or the grid holds anything else, the
  fields stay as the screen lays them out and the handle is left out.
-->
<script setup>
import {computed, onBeforeUnmount, onMounted, ref} from 'vue';
import DeviceFrame from './DeviceFrame.vue';

const props = defineProps({
    control: {type: Object, required: true},
    values: {type: Object, required: true},
    // Taken so they do not land on the root as attributes; the frame has no use for them.
    value: {default: null},
    errors: {type: Array, default: () => []},
    touchedPaths: {type: Set, default: () => new Set()},
    editable: {type: Boolean, default: true},
    label: {type: String, default: undefined},
    invalid: {type: Boolean, default: false},
    required: {type: Boolean, default: false},
    uiScope: {type: Array, default: undefined},
    uiRefreshable: {type: Boolean, default: false},
});

defineEmits(['update:value', 'change']);

const url = computed(() => props.control.props?.url ?? '');
const option = computed(() => props.control.props?.option ?? '');
const title = computed(() => props.control.props?.title ?? '');
const resizeLabel = computed(() => props.control.props?.resize ?? '');
const key = computed(() => props.values?.[option.value]);

const src = computed(() => (url.value && key.value != null && key.value !== ''
    ? url.value.replace('{key}', encodeURIComponent(String(key.value)))
    : ''));

// The share of the row the frame takes: two thirds until an editor drags it.
const STORE = 'design-field:pick-split';
const MIN = 0.35;
const MAX = 0.85;
const DEFAULT = 2 / 3;
// Below this width the screen keeps its own layout (the fields one under the other in a narrow pane).
const NARROW = 640;
// Space kept above the stuck frame and below it.
const EDGE = 16;

const root = ref(null);
const split = ref(stored());
const columns = ref(false);
const fill = ref(0);

function stored() {
    try {
        const share = Number.parseFloat(localStorage.getItem(STORE) ?? '');
        return share >= MIN && share <= MAX ? share : DEFAULT;
    } catch {
        return DEFAULT;
    }
}

function keep() {
    try {
        localStorage.setItem(STORE, String(Math.round(split.value * 1000) / 1000));
    } catch {
        // A browser that keeps nothing starts at two thirds each time.
    }
}

let grid = null;
let fields = [];
let scroller = null;
const observers = [];

function scrollParent(element) {
    for (let node = element?.parentElement; node; node = node.parentElement) {
        if (/(auto|scroll)/.test(getComputedStyle(node).overflowY)) {
            return node;
        }
    }
    return null;
}

// The frame's field sticks, not the frame: inside the field's shadow root the frame's box is only as tall as the frame.
// At the top of its row it is as tall as the frame, and moves down the row while the choices scroll.
const STUCK = {alignSelf: 'start', position: 'sticky', top: `${EDGE}px`, zIndex: '1'};

function layout() {
    if (!grid) {
        return;
    }
    columns.value = grid.getBoundingClientRect().width >= NARROW;
    grid.style.gridTemplateColumns = columns.value ? `minmax(0, ${split.value}fr) minmax(0, ${1 - split.value}fr)` : '';
    fields.forEach((field) => { field.style.gridColumn = columns.value ? 'auto' : ''; });
    Object.keys(STUCK).forEach((property) => { fields[0].style[property] = columns.value ? STUCK[property] : ''; });
    fill.value = columns.value && scroller ? Math.round(scroller.clientHeight - 2 * EDGE) : 0;
}

function set(share) {
    split.value = Math.min(MAX, Math.max(MIN, share));
    layout();
}

function drag(event) {
    if (!grid || event.button !== 0) {
        return;
    }
    const handle = event.currentTarget;
    handle.setPointerCapture(event.pointerId);
    const move = (moved) => {
        const box = grid.getBoundingClientRect();
        set((moved.clientX - box.left) / box.width);
    };
    const end = () => {
        handle.removeEventListener('pointermove', move);
        handle.removeEventListener('pointerup', end);
        handle.removeEventListener('pointercancel', end);
        keep();
    };
    handle.addEventListener('pointermove', move);
    handle.addEventListener('pointerup', end);
    handle.addEventListener('pointercancel', end);
}

function nudge(event) {
    const steps = {ArrowLeft: -0.02, ArrowRight: 0.02};
    if (event.key in steps) {
        set(split.value + steps[event.key]);
    } else if (event.key === 'Home') {
        set(MIN);
    } else if (event.key === 'End') {
        set(MAX);
    } else {
        return;
    }
    event.preventDefault();
    keep();
}

function reset() {
    set(DEFAULT);
    keep();
}

onMounted(() => {
    const field = root.value?.closest('craft-field');
    const parent = field?.parentElement;
    const others = parent ? [...parent.children].filter((child) => child.tagName === 'CRAFT-FIELD') : [];
    // Only the screen this control is made for: the frame's field and the choices' field, side by side.
    if (others.length === 2 && others[0] === field) {
        grid = parent;
        fields = others;
    }
    scroller = scrollParent(root.value);
    layout();
    for (const target of [grid, scroller]) {
        if (target) {
            const observer = new ResizeObserver(layout);
            observer.observe(target);
            observers.push(observer);
        }
    }
});

onBeforeUnmount(() => {
    observers.forEach((observer) => observer.disconnect());
    if (grid) {
        grid.style.gridTemplateColumns = '';
        fields.forEach((field) => { field.style.gridColumn = ''; });
        Object.keys(STUCK).forEach((property) => { fields[0].style[property] = ''; });
    }
});
</script>

<template>
  <!-- The root's class stays static: the field adds its own after mount. -->
  <div ref="root" class="df-pick-frame">
    <DeviceFrame :src="src" :title="title" :fill="fill" />
    <div
      v-if="columns"
      class="df-pick-frame__handle"
      role="separator"
      tabindex="0"
      aria-orientation="vertical"
      :aria-label="resizeLabel || undefined"
      :title="resizeLabel || undefined"
      aria-valuemin="35"
      aria-valuemax="85"
      :aria-valuenow="Math.round(split * 100)"
      @pointerdown="drag"
      @keydown="nudge"
      @dblclick="reset"
    />
  </div>
</template>

<style>
.df-pick-frame {
  position: relative;
}

/* Over the gap between the frame and the choices (8px): a line that shows on hover, focus and while dragged. */
.df-pick-frame__handle {
  position: absolute;
  top: 0;
  right: -10px;
  bottom: 0;
  width: 12px;
  cursor: col-resize;
  touch-action: none;
}

.df-pick-frame__handle::after {
  content: '';
  position: absolute;
  top: 0;
  bottom: 0;
  left: 5px;
  width: 2px;
  border-radius: 1px;
  background: var(--c-form-control-border-color, #cdd5df);
  transition: background-color 0.15s;
}

/* A grip half way down, so the line reads as something to drag. */
.df-pick-frame__handle::before {
  content: '';
  position: absolute;
  z-index: 1;
  top: calc(50% - 20px);
  left: 3px;
  width: 6px;
  height: 40px;
  border-radius: 3px;
  background: var(--c-color-neutral-fill-loud, #5f6c7b);
  transition: background-color 0.15s;
}

.df-pick-frame__handle:hover::after,
.df-pick-frame__handle:active::after,
.df-pick-frame__handle:focus-visible::after,
.df-pick-frame__handle:hover::before,
.df-pick-frame__handle:active::before,
.df-pick-frame__handle:focus-visible::before {
  background: var(--c-color-accent-border-loud, #2563eb);
}

.df-pick-frame__handle:focus-visible {
  outline: none;
}

@media (prefers-reduced-motion: reduce) {
  .df-pick-frame__handle::before,
  .df-pick-frame__handle::after {
    transition: none;
  }
}
</style>
