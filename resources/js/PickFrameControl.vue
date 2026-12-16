<!--
  The `design-field:pick-frame` Control: the element itself, beside the choices of the pick
  screen (PickController). It loads the preview page with the choice the screen's option
  control holds, again after each click; the page in view stays until the next one has
  loaded. It holds no value of its own.
-->
<script setup>
import {computed} from 'vue';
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
const key = computed(() => props.values?.[option.value]);

const src = computed(() => (url.value && key.value != null && key.value !== ''
    ? url.value.replace('{key}', encodeURIComponent(String(key.value)))
    : ''));
</script>

<template>
  <!-- The root's class stays static: the field adds its own after mount. -->
  <div class="df-pick-frame">
    <DeviceFrame :src="src" :title="title" />
  </div>
</template>
