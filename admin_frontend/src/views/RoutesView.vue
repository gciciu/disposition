<script setup>
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useToast } from 'vue-toastification'
import {
  mdiRoutes,
  mdiUpload,
  mdiPencil,
  mdiTrashCan,
  mdiMap,
  mdiLoading,
  mdiFilePdfBox,
} from '@mdi/js'
import SectionMain from '@/components/SectionMain.vue'
import CardBox from '@/components/CardBox.vue'
import CardBoxModal from '@/components/CardBoxModal.vue'
import CardBoxComponentEmpty from '@/components/CardBoxComponentEmpty.vue'
import LayoutAuthenticated from '@/layouts/LayoutAuthenticated.vue'
import SectionTitleLineWithButton from '@/components/SectionTitleLineWithButton.vue'
import BaseButton from '@/components/BaseButton.vue'
import BaseButtons from '@/components/BaseButtons.vue'
import BaseIcon from '@/components/BaseIcon.vue'
import FormField from '@/components/FormField.vue'
import FormControl from '@/components/FormControl.vue'
import RouteWeekCard from '@/components/RouteWeekCard.vue'
import RouteAssignModal from '@/components/RouteAssignModal.vue'
import api, { showApiError } from '@/api.js'
import { applyRouteListPatch, useRealtime } from '@/composables/useRealtime.js'

const WEEK_FILTER_ALL = 'all'

const { t } = useI18n()
const router = useRouter()
const toast = useToast()

const weeks = ref([])
const unscheduled = ref([])
const loading = ref(false)
const deleting = ref(false)
const downloadingPdfRouteId = ref(null)
/** @type {import('vue').Ref<null | { type: 'route', route: object } | { type: 'week', week: object, routes: object[] }>} */
const deleteTarget = ref(null)
const assignOpen = ref(false)
const assignMode = ref('import')
const assignRoute = ref(null)

const formatYmd = (date) => {
  const y = date.getFullYear()
  const m = String(date.getMonth() + 1).padStart(2, '0')
  const d = String(date.getDate()).padStart(2, '0')
  return `${y}-${m}-${d}`
}

const parseYmd = (value) => {
  const [y, m, d] = String(value).split('-').map(Number)
  return new Date(y, m - 1, d)
}

const addDaysYmd = (value, days) => {
  const date = parseYmd(value)
  date.setDate(date.getDate() + days)
  return formatYmd(date)
}

/** Monday (ISO) of the week containing `date`, as Y-m-d. */
const mondayOf = (date = new Date()) => {
  const day = date.getDay() // 0=Sun … 6=Sat
  const offset = day === 0 ? -6 : 1 - day
  const monday = new Date(date.getFullYear(), date.getMonth(), date.getDate() + offset)
  return formatYmd(monday)
}

/** ISO-8601 week number for a Y-m-d date. */
const isoWeekNumber = (ymd) => {
  const date = parseYmd(ymd)
  const utc = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()))
  const dayNum = utc.getUTCDay() || 7
  utc.setUTCDate(utc.getUTCDate() + 4 - dayNum)
  const yearStart = new Date(Date.UTC(utc.getUTCFullYear(), 0, 1))
  return Math.ceil(((utc - yearStart) / 86400000 + 1) / 7)
}

const formatDisplayDate = (ymd) => {
  if (!ymd) {
    return '—'
  }
  const date = parseYmd(ymd)
  const dd = String(date.getDate()).padStart(2, '0')
  const mm = String(date.getMonth() + 1).padStart(2, '0')
  return `${dd}.${mm}`
}

const weekOptionLabel = (weekStart, weekEnd, weekNumber) =>
  t('deliveryRoutes.weekFilterOption', {
    week: String(weekNumber).padStart(2, '0'),
    start: formatDisplayDate(weekStart),
    end: formatDisplayDate(weekEnd),
  })

const selectedWeekStart = ref(mondayOf())

const isDeleteModalActive = computed({
  get: () => !!deleteTarget.value,
  set: (value) => {
    if (!value) {
      deleteTarget.value = null
    }
  },
})

const deleteModalTitle = computed(() =>
  deleteTarget.value?.type === 'week'
    ? t('deliveryRoutes.deleteWeekConfirmTitle')
    : t('deliveryRoutes.deleteConfirmTitle'),
)

const deleteModalBody = computed(() => {
  const target = deleteTarget.value
  if (!target) {
    return ''
  }
  if (target.type === 'week') {
    return t('deliveryRoutes.deleteWeekConfirmBody', {
      name: target.week?.title || target.routes[0]?.name || '',
      count: target.routes.length,
      weekStart: target.week?.weekStart || '—',
      weekEnd: target.week?.weekEnd || '—',
    })
  }
  return t('deliveryRoutes.deleteConfirmBody', {
    name: target.route?.name || '',
    date: target.route?.scheduledDate || '—',
  })
})

const weekFilterOptions = computed(() => {
  const byStart = new Map()

  for (const week of weeks.value) {
    const weekStart = week?.weekStart
    if (!weekStart || byStart.has(weekStart)) {
      continue
    }
    const weekEnd = week.weekEnd || addDaysYmd(weekStart, 4)
    const weekNumber = week.weekNumber ?? isoWeekNumber(weekStart)
    byStart.set(weekStart, {
      id: weekStart,
      label: weekOptionLabel(weekStart, weekEnd, weekNumber),
    })
  }

  const currentStart = mondayOf()
  if (!byStart.has(currentStart)) {
    const currentEnd = addDaysYmd(currentStart, 4)
    byStart.set(currentStart, {
      id: currentStart,
      label: weekOptionLabel(currentStart, currentEnd, isoWeekNumber(currentStart)),
    })
  }

  const options = [...byStart.values()].sort((a, b) => b.id.localeCompare(a.id))
  return [{ id: WEEK_FILTER_ALL, label: t('deliveryRoutes.weekFilterAll') }, ...options]
})

const selectedWeekOption = computed({
  get: () =>
    weekFilterOptions.value.find((option) => option.id === selectedWeekStart.value) ??
    weekFilterOptions.value.find((option) => option.id === mondayOf()) ??
    weekFilterOptions.value[0],
  set: (option) => {
    selectedWeekStart.value = option?.id ?? mondayOf()
  },
})

const filteredWeeks = computed(() => {
  if (selectedWeekStart.value === WEEK_FILTER_ALL) {
    return weeks.value
  }
  return weeks.value.filter((week) => week.weekStart === selectedWeekStart.value)
})

const showUnscheduled = computed(
  () => selectedWeekStart.value === WEEK_FILTER_ALL && unscheduled.value.length > 0,
)

const isWeekFilterEmpty = computed(
  () =>
    !loading.value &&
    selectedWeekStart.value !== WEEK_FILTER_ALL &&
    filteredWeeks.value.length === 0,
)

const isEmpty = computed(
  () =>
    !loading.value &&
    weeks.value.length === 0 &&
    unscheduled.value.length === 0 &&
    selectedWeekStart.value === WEEK_FILTER_ALL,
)

const loadRoutes = async () => {
  loading.value = true
  try {
    const { data } = await api.get('/api/admin/routes')
    weeks.value = data.weeks ?? []
    unscheduled.value = data.unscheduled ?? []
  } catch (e) {
    showApiError(toast, e, t('deliveryRoutes.loadFailed'))
  } finally {
    loading.value = false
  }
}

const openImport = () => {
  assignMode.value = 'import'
  assignRoute.value = null
  assignOpen.value = true
}

const openEdit = (route) => {
  assignMode.value = 'edit'
  assignRoute.value = route
  assignOpen.value = true
}

const openDetail = (id) => {
  router.push({ name: 'route-detail', params: { id } })
}

const openMaps = (route) => {
  if (route?.mapsUrl) {
    window.open(route.mapsUrl, '_blank', 'noopener,noreferrer')
  }
}

const canDownloadCompletionPdf = (route) =>
  Boolean(route?.completedAt) || Boolean(route?.hasCompletionPdf)

const downloadCompletionPdf = async (route) => {
  if (!route?.id || downloadingPdfRouteId.value != null) {
    return
  }
  if (!canDownloadCompletionPdf(route)) {
    return
  }

  downloadingPdfRouteId.value = route.id
  try {
    const { data } = await api.get(`/api/admin/routes/${route.id}/completion-pdf`, {
      responseType: 'blob',
    })
    const url = URL.createObjectURL(data)
    const link = document.createElement('a')
    link.href = url
    link.download = `route_full_${route.id}.pdf`
    link.click()
    URL.revokeObjectURL(url)
  } catch (e) {
    showApiError(toast, e, t('deliveryRoutes.downloadPdfFailed'))
  } finally {
    downloadingPdfRouteId.value = null
  }
}

const askDelete = (route) => {
  deleteTarget.value = { type: 'route', route }
}

const askDeleteWeek = (week) => {
  const routes = (week?.days ?? [])
    .map((day) => day.route)
    .filter((route) => route?.id)
  if (!routes.length) {
    return
  }
  deleteTarget.value = { type: 'week', week, routes }
}

const confirmDelete = async () => {
  const target = deleteTarget.value
  if (!target) {
    return
  }

  deleting.value = true
  try {
    if (target.type === 'week') {
      await Promise.all(
        target.routes.map((route) => api.delete(`/api/admin/routes/${route.id}`)),
      )
      toast.success(t('deliveryRoutes.deletedWeek'))
    } else {
      await api.delete(`/api/admin/routes/${target.route.id}`)
      toast.success(t('deliveryRoutes.deleted'))
    }
    deleteTarget.value = null
    await loadRoutes()
  } catch (e) {
    showApiError(
      toast,
      e,
      target.type === 'week'
        ? t('deliveryRoutes.deleteWeekFailed')
        : t('deliveryRoutes.deleteFailed'),
    )
    deleteTarget.value = null
  } finally {
    deleting.value = false
  }
}

const recalculateWeekTotals = (week) => {
  let orderCount = 0
  let completedCount = 0
  for (const day of week.days ?? []) {
    if (!day.route) {
      continue
    }
    orderCount += day.route.orderCount ?? 0
    completedCount += day.route.completedCount ?? day.route.deliveredCount ?? 0
  }
  week.orderCount = orderCount
  week.completedCount = completedCount
}

const patchRouteFromEvent = (routePayload) => {
  if (!routePayload?.id) {
    return
  }

  for (const week of weeks.value) {
    for (const day of week.days ?? []) {
      if (day.route?.id === routePayload.id) {
        day.route = applyRouteListPatch(day.route, routePayload)
        recalculateWeekTotals(week)
        return
      }
    }
  }

  const index = unscheduled.value.findIndex((item) => item.id === routePayload.id)
  if (index !== -1) {
    unscheduled.value[index] = applyRouteListPatch(unscheduled.value[index], routePayload)
  }
}

const { start: startRealtime } = useRealtime({
  onEvent: (event, data) => {
    if (
      event === 'route.started' ||
      event === 'route.completed' ||
      event === 'route.continued' ||
      event === 'route.delayed' ||
      event === 'order.completed' ||
      event === 'order.refused' ||
      event === 'order.updated'
    ) {
      patchRouteFromEvent(data?.route)
    }
  },
})

onMounted(() => {
  void loadRoutes()
  startRealtime()
})
</script>

<template>
  <LayoutAuthenticated>
    <SectionMain>
      <SectionTitleLineWithButton :icon="mdiRoutes" :title="t('deliveryRoutes.title')" main>
        <BaseButton
          :label="t('deliveryRoutes.import')"
          :icon="mdiUpload"
          color="info"
          @click="openImport"
        />
      </SectionTitleLineWithButton>

      <CardBox class="mb-6">
        <div class="max-w-xs p-4 lg:px-6">
          <FormField :label="t('deliveryRoutes.weekFilter')" class="!mb-0">
            <FormControl v-model="selectedWeekOption" :options="weekFilterOptions" />
          </FormField>
        </div>
      </CardBox>

      <CardBox v-if="isEmpty">
        <CardBoxComponentEmpty />
      </CardBox>

      <CardBox v-else-if="loading" class="mb-6">
        <div class="flex items-center gap-2 p-4 text-gray-500">
          <BaseIcon :path="mdiLoading" class="animate-spin" size="20" />
          {{ t('deliveryRoutes.loading') }}
        </div>
      </CardBox>

      <CardBox v-else-if="isWeekFilterEmpty" class="mb-6">
        <div class="p-4 text-gray-500 dark:text-slate-400 lg:px-6">
          {{ t('deliveryRoutes.weekFilterEmpty') }}
        </div>
      </CardBox>

      <template v-else>
        <RouteWeekCard
          v-for="week in filteredWeeks"
          :key="`${week.courier?.id}-${week.weekStart}`"
          :week="week"
          :downloading-pdf-route-id="downloadingPdfRouteId"
          @edit="openEdit"
          @delete-week="askDeleteWeek"
          @open-maps="openMaps"
          @open-detail="openDetail"
          @download-pdf="downloadCompletionPdf"
        />

        <div v-if="showUnscheduled" class="mt-6 mb-2">
          <h3 class="mb-3 text-base font-semibold">{{ t('deliveryRoutes.unscheduledTitle') }}</h3>
          <CardBox
            v-for="route in unscheduled"
            :key="route.id"
            class="mb-4"
          >
            <div class="space-y-3 p-4 lg:px-6">
              <div class="text-lg font-semibold">{{ route.name }}</div>
              <div class="text-sm text-gray-600 dark:text-slate-300">
                {{
                  t('deliveryRoutes.completedCount', {
                    completed: route.completedCount ?? route.deliveredCount ?? 0,
                    total: route.orderCount ?? 0,
                  })
                }}
              </div>
              <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                <div v-if="route.subcontractor">
                  <span class="text-gray-500 dark:text-slate-400">{{ t('deliveryRoutes.subcontractor') }}:</span>
                  {{ route.subcontractor }}
                </div>
                <div>
                  <span class="text-gray-500 dark:text-slate-400">{{ t('deliveryRoutes.courier') }}:</span>
                  {{ route.courier?.name || t('deliveryRoutes.courierUnassigned') }}
                </div>
              </div>
              <BaseButtons type="justify-start" no-wrap>
                <BaseButton
                  :icon="mdiMap"
                  color="info"
                  small
                  outline
                  :title="t('deliveryRoutes.openMaps')"
                  :disabled="!route.mapsUrl"
                  @click="openMaps(route)"
                />
                <BaseButton
                  v-if="canDownloadCompletionPdf(route)"
                  :icon="
                    downloadingPdfRouteId === route.id ? mdiLoading : mdiFilePdfBox
                  "
                  color="info"
                  small
                  :title="
                    downloadingPdfRouteId === route.id
                      ? t('deliveryRoutes.downloadingPdf')
                      : t('deliveryRoutes.downloadPdf')
                  "
                  :disabled="downloadingPdfRouteId != null"
                  @click="downloadCompletionPdf(route)"
                />
                <BaseButton
                  :icon="mdiPencil"
                  color="info"
                  small
                  :title="t('deliveryRoutes.edit')"
                  :disabled="!!route.startedAt"
                  @click="openEdit(route)"
                />
                <BaseButton
                  :icon="mdiTrashCan"
                  color="danger"
                  small
                  :title="t('deliveryRoutes.delete')"
                  @click="askDelete(route)"
                />
              </BaseButtons>
            </div>
          </CardBox>
        </div>
      </template>

      <RouteAssignModal
        v-model="assignOpen"
        :mode="assignMode"
        :route="assignRoute"
        @saved="loadRoutes"
      />

      <CardBoxModal
        v-model="isDeleteModalActive"
        :title="deleteModalTitle"
        button="danger"
        :button-label="t('deliveryRoutes.delete')"
        has-cancel
        :is-processing="deleting"
        @confirm="confirmDelete"
      >
        <p>{{ deleteModalBody }}</p>
      </CardBoxModal>
    </SectionMain>
  </LayoutAuthenticated>
</template>
