<script setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  mdiFilePdfBox,
  mdiLoading,
} from '@mdi/js'
import CardBox from '@/components/CardBox.vue'
import BaseButton from '@/components/BaseButton.vue'
import BaseButtons from '@/components/BaseButtons.vue'

const props = defineProps({
  week: {
    type: Object,
    required: true,
  },
  downloadingPdfRouteId: {
    type: [Number, String],
    default: null,
  },
})

const emit = defineEmits(['open-detail', 'download-pdf'])

const { t } = useI18n()

const daysWithRoute = computed(() =>
  (props.week.days ?? []).filter((day) => day.route?.id),
)

const todayKey = () => {
  const now = new Date()
  const y = now.getFullYear()
  const m = String(now.getMonth() + 1).padStart(2, '0')
  const d = String(now.getDate()).padStart(2, '0')
  return `${y}-${m}-${d}`
}

/** Route used by card actions: today if present, otherwise first day with a route. */
const actionRoute = computed(() => {
  const today = todayKey()
  const todayDay = daysWithRoute.value.find((day) => day.date === today)
  return todayDay?.route ?? daysWithRoute.value[0]?.route ?? null
})

const isPdfReady = (route) =>
  Boolean(route?.completedAt) || Boolean(route?.hasCompletionPdf)

/** Prefer today's/action route when finished; otherwise the latest finished day. */
const pdfRoute = computed(() => {
  if (isPdfReady(actionRoute.value)) {
    return actionRoute.value
  }
  for (let i = daysWithRoute.value.length - 1; i >= 0; i -= 1) {
    const route = daysWithRoute.value[i]?.route
    if (isPdfReady(route)) {
      return route
    }
  }
  return null
})

const isDownloadingPdf = computed(
  () =>
    pdfRoute.value?.id != null &&
    String(props.downloadingPdfRouteId) === String(pdfRoute.value.id),
)

const cardTitle = computed(() => props.week.title || actionRoute.value?.name || '')

const weekdayLabel = (day) => {
  const map = {
    1: t('deliveryRoutes.weekdayShort.mon'),
    2: t('deliveryRoutes.weekdayShort.tue'),
    3: t('deliveryRoutes.weekdayShort.wed'),
    4: t('deliveryRoutes.weekdayShort.thu'),
    5: t('deliveryRoutes.weekdayShort.fri'),
  }
  return map[day.weekday] || day.label
}

/** Calendar day + numeric month, e.g. "1.12". */
const dayMonthLabel = (day) => {
  const parts = String(day?.date ?? '').split('-')
  if (parts.length < 3) {
    return ''
  }
  const month = Number(parts[1])
  const date = Number(parts[2])
  if (!Number.isFinite(month) || !Number.isFinite(date)) {
    return ''
  }
  return `${date}.${month}`
}

/** Trailing Roman from route name ("KW 26/45 S. Mustermann II" → "II"). */
const dayRomanNumber = (day) => {
  const name = String(day?.route?.name ?? '').trim()
  if (!name) {
    return ''
  }
  const match = name.match(/\s([IVXLCDM]+)\s*$/u)
  return match?.[1] ?? ''
}

const dayMetaText = (day) => {
  const route = day?.route
  if (!route) {
    return ''
  }
  return [route.totalWeightText, route.totalDurationText].filter(Boolean).join(' · ')
}

const segmentTrackClass = (day) => {
  if (!day.route) {
    return 'bg-gray-200 opacity-40 dark:bg-slate-700'
  }
  if (day.route.completedAt) {
    // Undelivered / refused remainder on a finished route.
    return 'bg-red-200 dark:bg-red-900/45'
  }
  if (day.route.startedAt) {
    return 'bg-green-100 dark:bg-green-900/40'
  }
  return 'bg-sky-100 dark:bg-sky-900/40'
}

/** Green fill: delivered share. On a finished route this leaves refused stops as light red. */
const segmentProgress = (day) => {
  const route = day.route
  if (!route) {
    return 0
  }

  const total = route.orderCount ?? 0
  if (total <= 0) {
    return 0
  }

  if (route.completedAt) {
    const delivered = route.deliveredCount ?? 0
    return Math.min(100, Math.round((delivered / total) * 100))
  }

  return route.progress ?? 0
}

const openDetail = (routeId = actionRoute.value?.id) => {
  if (routeId) {
    emit('open-detail', routeId)
  }
}

const openDayDetail = (day) => {
  if (day.route?.id) {
    openDetail(day.route.id)
  }
}

const downloadPdf = () => {
  if (pdfRoute.value && !isDownloadingPdf.value) {
    emit('download-pdf', pdfRoute.value)
  }
}
</script>

<template>
  <CardBox class="mb-4">
    <div class="space-y-4 p-4 lg:px-6">
      <button
        type="button"
        class="text-left text-lg font-semibold hover:underline"
        :disabled="!actionRoute"
        @click="openDetail"
      >
        {{ cardTitle }}
      </button>

      <div>
        <div class="mb-1 grid grid-cols-5 gap-6 text-left text-xs font-medium text-gray-500 dark:text-slate-400">
          <button
            v-for="day in week.days"
            :key="`lbl-${day.date}`"
            type="button"
            class="flex min-h-6 min-w-0 items-center text-left"
            :class="
              day.route
                ? 'cursor-pointer text-gray-900 hover:underline dark:text-slate-100'
                : 'cursor-default'
            "
            :disabled="!day.route"
            :title="day.route?.name || ''"
            @click="openDayDetail(day)"
          >
            <span class="flex w-full min-w-0 items-center gap-1 whitespace-nowrap leading-none">
              <span class="shrink-0">{{ weekdayLabel(day) }} {{ dayMonthLabel(day) }}</span>
              <span
                v-if="dayRomanNumber(day)"
                class="mx-2 shrink-0 font-semibold text-gray-700 dark:text-slate-200"
              >
                {{ dayRomanNumber(day) }}
              </span>
              <span
                v-if="day.route"
                class="ml-auto flex min-w-0 items-center justify-end gap-1"
              >
                <span
                  v-if="dayMetaText(day)"
                  class="min-w-0 truncate font-normal text-gray-500 no-underline dark:text-slate-400"
                >
                  {{ dayMetaText(day) }}
                </span>
                <span
                  class="inline-flex h-4 shrink-0 items-center rounded-full bg-gray-100 px-1.5 text-[10px] font-semibold leading-none text-gray-700 no-underline dark:bg-slate-700 dark:text-slate-200"
                >
                  {{ day.route.orderCount ?? 0 }}
                </span>
              </span>
            </span>
          </button>
        </div>
        <div class="grid grid-cols-5 gap-6">
          <button
            v-for="day in week.days"
            :key="day.date"
            type="button"
            class="relative h-3 overflow-hidden rounded-sm"
            :class="[
              segmentTrackClass(day),
              day.route ? 'cursor-pointer' : 'cursor-default',
            ]"
            :disabled="!day.route"
            :title="day.route?.name || ''"
            @click="openDayDetail(day)"
          >
            <span
              v-if="day.route"
              class="absolute inset-y-0 left-0 transition-[width]"
              :class="day.route.startedAt ? 'bg-green-400 dark:bg-green-500' : 'bg-sky-500'"
              :style="{ width: `${segmentProgress(day)}%` }"
            />
          </button>
        </div>
      </div>

      <div class="text-sm text-gray-600 dark:text-slate-300">
        {{
          t('deliveryRoutes.completedCount', {
            completed: week.completedCount ?? 0,
            total: week.orderCount ?? 0,
          })
        }}
      </div>

      <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
        <div v-if="week.subcontractor">
          <span class="text-gray-500 dark:text-slate-400">{{ t('deliveryRoutes.subcontractor') }}:</span>
          {{ week.subcontractor }}
        </div>
        <div>
          <span class="text-gray-500 dark:text-slate-400">{{ t('deliveryRoutes.courier') }}:</span>
          {{ week.courier?.name || t('deliveryRoutes.courierUnassigned') }}
        </div>
      </div>

      <BaseButtons v-if="pdfRoute" type="justify-start" no-wrap>
        <BaseButton
          :icon="isDownloadingPdf ? mdiLoading : mdiFilePdfBox"
          color="info"
          small
          :title="
            isDownloadingPdf
              ? t('deliveryRoutes.downloadingPdf')
              : t('deliveryRoutes.downloadPdf')
          "
          :disabled="isDownloadingPdf"
          @click="downloadPdf"
        />
      </BaseButtons>
    </div>
  </CardBox>
</template>
