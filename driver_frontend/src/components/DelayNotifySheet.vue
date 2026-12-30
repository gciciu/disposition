<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import type { DelayNotifyOrder } from "../api";

const props = defineProps<{
  delayMinutes?: number;
  orders: DelayNotifyOrder[];
  submitting?: boolean;
  title?: string;
  subtitle?: string | ((count: number) => string);
  confirmLabel?: string;
  sendingLabel?: string;
  cancelLabel?: string;
  selectAllLabel?: string;
}>();

const emit = defineEmits<{
  confirm: [orderIds: number[]];
  cancel: [];
}>();

const { t } = useI18n();

const selectedIds = ref<number[]>([]);

watch(
  () => props.orders,
  (orders) => {
    selectedIds.value = orders.map((order) => order.id);
  },
  { immediate: true },
);

const selectedCount = computed(() => selectedIds.value.length);
const allSelected = computed(
  () => props.orders.length > 0 && selectedCount.value === props.orders.length,
);
const someSelected = computed(
  () => selectedCount.value > 0 && !allSelected.value,
);

const isSelected = (orderId: number) => selectedIds.value.includes(orderId);

const toggleOrder = (orderId: number) => {
  if (props.submitting) {
    return;
  }
  if (isSelected(orderId)) {
    selectedIds.value = selectedIds.value.filter((id) => id !== orderId);
    return;
  }
  selectedIds.value = [...selectedIds.value, orderId];
};

const toggleAll = () => {
  if (props.submitting) {
    return;
  }
  if (allSelected.value) {
    selectedIds.value = [];
    return;
  }
  selectedIds.value = props.orders.map((order) => order.id);
};

const canConfirm = computed(
  () => !props.submitting && selectedCount.value > 0,
);

const titleText = computed(
  () => props.title || t("delivery.delayNotifyTitle"),
);
const subtitleText = computed(() => {
  if (typeof props.subtitle === "function") {
    return props.subtitle(selectedCount.value);
  }
  if (props.subtitle) {
    return props.subtitle;
  }
  return t("delivery.delayNotifySubtitle", {
    minutes: props.delayMinutes ?? 0,
    count: selectedCount.value,
  });
});
const confirmText = computed(
  () => props.confirmLabel || t("delivery.delayNotifyConfirm"),
);
const sendingText = computed(
  () => props.sendingLabel || t("delivery.delayNotifySending"),
);
const cancelText = computed(
  () => props.cancelLabel || t("delivery.delayNotifySkip"),
);
const selectAllText = computed(
  () => props.selectAllLabel || t("delivery.delayNotifySelectAll"),
);

const onConfirm = () => {
  if (!canConfirm.value) {
    return;
  }
  emit("confirm", [...selectedIds.value]);
};
</script>

<template>
  <div class="sheet-backdrop" @click.self="!submitting && emit('cancel')">
    <div class="sheet" role="dialog" aria-modal="true">
      <p class="sheet__title">{{ titleText }}</p>
      <p class="sheet__subtitle">{{ subtitleText }}</p>

      <ul class="delay-notify-list">
        <li>
          <label class="delay-notify-list__item delay-notify-list__item--header">
            <input
              class="delay-notify-list__check"
              type="checkbox"
              :checked="allSelected"
              :indeterminate.prop="someSelected"
              :disabled="submitting || orders.length === 0"
              :aria-label="selectAllText"
              @change="toggleAll"
            />
            <span class="delay-notify-list__header-label">
              {{ selectAllText }}
            </span>
          </label>
        </li>
        <li v-for="order in orders" :key="order.id">
          <label class="delay-notify-list__item">
            <input
              class="delay-notify-list__check"
              type="checkbox"
              :checked="isSelected(order.id)"
              :disabled="submitting"
              @change="toggleOrder(order.id)"
            />
            <span class="delay-notify-list__position">{{ order.position }}</span>
            <span class="delay-notify-list__body">
              <span class="delay-notify-list__name">{{ order.clientName }}</span>
              <span class="delay-notify-list__meta">
                {{ order.arrivalTime || "—" }}
                ·
                {{ order.address }}
              </span>
            </span>
          </label>
        </li>
      </ul>

      <button
        class="btn btn--primary sheet__action"
        type="button"
        :disabled="!canConfirm"
        @click="onConfirm"
      >
        {{ submitting ? sendingText : confirmText }}
      </button>
      <button
        class="btn btn--ghost sheet__action"
        type="button"
        :disabled="submitting"
        @click="emit('cancel')"
      >
        {{ cancelText }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.delay-notify-list {
  list-style: none;
  margin: 0 0 0.75rem;
  padding: 0;
  max-height: 40vh;
  overflow: auto;
  display: grid;
  gap: 0.55rem;
}

.delay-notify-list__item {
  display: flex;
  align-items: flex-start;
  gap: 0.65rem;
  padding: 0.55rem 0.65rem;
  border-radius: 10px;
  background: color-mix(in srgb, var(--muted) 12%, transparent);
  cursor: pointer;
}

.delay-notify-list__item--header {
  align-items: center;
  background: transparent;
  padding-top: 0.15rem;
  padding-bottom: 0.15rem;
}

.delay-notify-list__header-label {
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--muted);
}

.delay-notify-list__check {
  width: 1.15rem;
  height: 1.15rem;
  margin-top: 0.15rem;
  flex-shrink: 0;
  accent-color: var(--accent);
}

.delay-notify-list__position {
  flex-shrink: 0;
  min-width: 1.6rem;
  margin-top: 0.05rem;
  padding: 0.15rem 0.4rem;
  border-radius: 999px;
  background: color-mix(in srgb, var(--accent) 16%, transparent);
  color: var(--accent);
  font-size: 0.8rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  line-height: 1.2;
  text-align: center;
}

.delay-notify-list__body {
  display: grid;
  gap: 0.15rem;
  min-width: 0;
}

.delay-notify-list__name {
  font-weight: 600;
  font-size: 0.95rem;
}

.delay-notify-list__meta {
  font-size: 0.8rem;
  color: var(--muted);
  word-break: break-word;
}
</style>
