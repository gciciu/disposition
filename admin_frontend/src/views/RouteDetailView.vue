<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import {
  mdiRoutes,
  mdiArrowLeft,
  mdiAlertCircle,
  mdiCheckCircle,
  mdiLoading,
  mdiGoogleMaps,
  mdiContentSave,
  mdiFilePdfBox,
  mdiCalculator,
  mdiEmail,
  mdiEmailOutline,
  mdiTrashCan,
  mdiPlus,
  mdiPencil,
} from '@mdi/js'
import { useToast } from 'vue-toastification'
import SectionMain from '@/components/SectionMain.vue'
import CardBox from '@/components/CardBox.vue'
import CardBoxModal from '@/components/CardBoxModal.vue'
import CardBoxComponentEmpty from '@/components/CardBoxComponentEmpty.vue'
import LayoutAuthenticated from '@/layouts/LayoutAuthenticated.vue'
import SectionTitleLineWithButton from '@/components/SectionTitleLineWithButton.vue'
import BaseButton from '@/components/BaseButton.vue'
import BaseIcon from '@/components/BaseIcon.vue'
import FormField from '@/components/FormField.vue'
import FormControl from '@/components/FormControl.vue'
import FormCheckRadio from '@/components/FormCheckRadio.vue'
import WeekdayDatePicker from '@/components/WeekdayDatePicker.vue'
import OrderCommentsModal from '@/components/OrderCommentsModal.vue'
import AddressAutocomplete from '@/components/AddressAutocomplete.vue'
import api, { showApiError } from '@/api.js'
import { useRealtime } from '@/composables/useRealtime.js'
import { withoutCountry } from '@/utils/address.js'
import { commentRowClass } from '@/utils/commentColors.js'
import { routeCompletionPdfFilename } from '@/utils/routePdfFilename.js'

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()

const detail = ref(null)
const loading = ref(false)
const saving = ref(false)
const deleting = ref(false)
const deleteModalOpen = ref(false)
const couriers = ref([])
const warehouses = ref([])
const selectedCourier = ref(null)
const selectedWarehouse = ref(null)
const scheduledDate = ref('')
const scheduledStartTime = ref('')
const occupiedDays = ref([])
const unloadDrafts = ref({})
const applyingUnloadId = ref(null)
const commentsModalOpen = ref(false)
const commentsOrder = ref(null)
const addressDrafts = ref({})
const savingAddressId = ref(null)
const sendingAnnouncementId = ref(null)
const savingReturnDestinationId = ref(null)
const editingReturnDestinationId = ref(null)
const addOrderModalOpen = ref(false)
const addingOrder = ref(false)
const showOnlyReturns = ref(false)

const UNLOAD_MIN = 1
const UNLOAD_MAX = 60
const UNLOAD_DEFAULT = 10

const addOrderForm = ref({
  position: 2,
  clientName: '',
  address: '',
  placeId: null,
  phone: '',
  email: '',
  unloadingDurationMinutes: UNLOAD_DEFAULT,
  weightKg: '',
  products: [''],
})

const title = computed(() => {
  if (!detail.value) {
    return t('deliveryRoutes.detailTitle')
  }
  return detail.value.name
})

const isRouteStarted = computed(() => Boolean(detail.value?.startedAt))

const actualStartTimeText = computed(() => {
  const routeData = detail.value
  if (!routeData) {
    return ''
  }
  if (routeData.actualStartTime) {
    return routeData.actualStartTime
  }
  if (!routeData.startedAt) {
    return ''
  }
  const date = new Date(routeData.startedAt)
  if (Number.isNaN(date.getTime())) {
    return ''
  }
  return date.toLocaleTimeString(locale.value, {
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  })
})

const actualStartLabel = computed(() =>
  actualStartTimeText.value
    ? t('deliveryRoutes.actualStartTime', { time: actualStartTimeText.value })
    : '',
)
const isRouteCompleted = computed(() => Boolean(detail.value?.completedAt))
const canEditAssignment = computed(() => !isRouteStarted.value)
const routeDelayMinutes = computed(() => Number(detail.value?.delayMinutes) || 0)
const nextPendingOrder = computed(() => {
  const orders = detail.value?.orders
  if (!Array.isArray(orders)) {
    return null
  }
  return orders.find((item) => item.status === 'pending') ?? null
})
const nextPendingOrderId = computed(() => nextPendingOrder.value?.id ?? null)
const isNextPendingOrder = (order) =>
  routeDelayMinutes.value > 0 && order?.id != null && order.id === nextPendingOrderId.value
/** For started routes: insert only after the next undelivered stop. */
const minAddOrderPosition = computed(() => {
  if (!isRouteStarted.value) {
    return 1
  }
  const next = nextPendingOrder.value
  const nextPos = Number(next?.position)
  if (!Number.isFinite(nextPos) || nextPos < 1) {
    return null
  }
  return nextPos + 1
})
const canAddOrder = computed(
  () => !isRouteCompleted.value && minAddOrderPosition.value != null,
)
const addOrderPositionHelp = computed(() => {
  const min = minAddOrderPosition.value
  if (isRouteStarted.value && min != null) {
    return t('deliveryRoutes.addOrderPositionHelpStarted', { min })
  }
  return t('deliveryRoutes.addOrderPositionHelp')
})
const canDownloadCompletionPdf = computed(
  () => Boolean(detail.value?.hasCompletionPdf) || isRouteCompleted.value,
)
const downloadingPdf = ref(false)

const routeStatusLabel = computed(() => {
  if (isRouteCompleted.value) {
    return t('deliveryRoutes.routeStatusCompleted')
  }
  if (isRouteStarted.value) {
    return t('deliveryRoutes.routeStatusInProgress')
  }
  return t('deliveryRoutes.routeStatusNotStarted')
})

const courierOptions = computed(() => [
  { id: null, label: t('deliveryRoutes.courierUnassigned') },
  ...couriers.value.map((courier) => ({
    id: courier.id,
    label: `${courier.name} (${courier.login})`,
  })),
])

const COURIER_LOCATION_ORIGIN = 'courier_location'

const warehouseOptions = computed(() => [
  { id: COURIER_LOCATION_ORIGIN, label: t('deliveryRoutes.warehouseCourierLocation') },
  ...warehouses.value.map((warehouse) => ({
    id: warehouse.id,
    label: warehouse.isDefault
      ? `${warehouse.name} (${t('deliveryRoutes.warehouseDefault')})`
      : warehouse.name,
  })),
])

const syncSelectedCourier = () => {
  const courierId = detail.value?.courier?.id ?? null
  selectedCourier.value =
    courierOptions.value.find((option) => option.id === courierId) ?? courierOptions.value[0]
}

const syncSelectedWarehouse = () => {
  let originId = COURIER_LOCATION_ORIGIN
  if (detail.value?.originType === 'warehouse' && detail.value?.warehouse?.id != null) {
    originId = detail.value.warehouse.id
  } else if (detail.value?.originType === COURIER_LOCATION_ORIGIN) {
    originId = COURIER_LOCATION_ORIGIN
  } else if (detail.value?.warehouse?.id != null) {
    originId = detail.value.warehouse.id
  }

  selectedWarehouse.value =
    warehouseOptions.value.find((option) => option.id === originId) ?? warehouseOptions.value[0]
}

const syncScheduleFields = () => {
  scheduledDate.value = detail.value?.scheduledDate ?? ''
  scheduledStartTime.value = detail.value?.scheduledStartTime ?? ''
}

const syncUnloadDrafts = ({ preserveDirty = false } = {}) => {
  const next = {}
  for (const order of detail.value?.orders ?? []) {
    const saved = order.unloadingDurationMinutes ?? UNLOAD_DEFAULT
    if (
      preserveDirty &&
      isUnloadDirty(order.id) &&
      unloadDrafts.value[order.id] != null
    ) {
      next[order.id] = unloadDrafts.value[order.id]
    } else {
      next[order.id] = saved
    }
  }
  unloadDrafts.value = next
}

const savedUnloadMinutes = (order) => order?.unloadingDurationMinutes ?? UNLOAD_DEFAULT

const isUnloadDirty = (orderId) => {
  const order = detail.value?.orders?.find((item) => item.id === orderId)
  if (!order) {
    return false
  }
  return Number(unloadDrafts.value[orderId]) !== Number(savedUnloadMinutes(order))
}

const clampUnloadMinutes = (value) => {
  const parsed = Number.parseInt(String(value), 10)
  if (Number.isNaN(parsed)) {
    return UNLOAD_DEFAULT
  }
  return Math.min(UNLOAD_MAX, Math.max(UNLOAD_MIN, parsed))
}

const onUnloadDraftInput = (orderId, event) => {
  unloadDrafts.value = {
    ...unloadDrafts.value,
    [orderId]: event.target.value,
  }
}

const openCommentsModal = (order) => {
  commentsOrder.value = order
  commentsModalOpen.value = true
}

const onCommentsSaved = (routeData) => {
  applyRouteData(routeData, { preserveDirty: true })
}

const isOrderFinished = (order) =>
  order?.status === 'delivered' || order?.status === 'refused'

const returnDestinationOptions = computed(() => [
  { id: '', label: t('deliveryRoutes.returnDestinationUnset') },
  { id: 'warehouse_return', label: t('deliveryRoutes.returnDestinationWarehouseReturn') },
  { id: 'warehouse_shelf', label: t('deliveryRoutes.returnDestinationWarehouseShelf') },
  { id: 'container', label: t('deliveryRoutes.returnDestinationContainer') },
  { id: 'office', label: t('deliveryRoutes.returnDestinationOffice') },
])

const returnDestinationSelectValue = (order) => order?.returnDestination ?? ''

const returnDestinationOptionOf = (order) => {
  const value = returnDestinationSelectValue(order)
  return (
    returnDestinationOptions.value.find((option) => option.id === value) ??
    returnDestinationOptions.value[0]
  )
}

const patchOrderReturnDestination = (orderId, returnDestination) => {
  if (!detail.value?.orders) {
    return
  }
  const orderIndex = detail.value.orders.findIndex((item) => sameId(item.id, orderId))
  if (orderIndex === -1) {
    return
  }
  const nextOrders = [...detail.value.orders]
  nextOrders[orderIndex] = {
    ...nextOrders[orderIndex],
    returnDestination,
  }
  detail.value = { ...detail.value, orders: nextOrders }
}

const startEditReturnDestination = (order) => {
  if (!order?.id || savingReturnDestinationId.value != null) {
    return
  }
  editingReturnDestinationId.value = order.id
}

const saveReturnDestination = async (order, selectedId) => {
  if (!detail.value?.id || !order?.id || savingReturnDestinationId.value != null) {
    return
  }

  const nextValue = selectedId === '' || selectedId == null ? null : selectedId
  const previousValue = order.returnDestination ?? null
  if (nextValue === previousValue) {
    editingReturnDestinationId.value = null
    return
  }

  patchOrderReturnDestination(order.id, nextValue)
  editingReturnDestinationId.value = null
  savingReturnDestinationId.value = order.id
  try {
    const { data } = await api.put(`/api/admin/routes/${detail.value.id}`, {
      orders: [{ id: order.id, returnDestination: nextValue }],
    })
    applyRouteData(data.route, { preserveDirty: true })
    toast.success(t('deliveryRoutes.returnDestinationSaved'))
  } catch (e) {
    patchOrderReturnDestination(order.id, previousValue)
    showApiError(toast, e, t('deliveryRoutes.returnDestinationSaveFailed'))
  } finally {
    savingReturnDestinationId.value = null
  }
}

const applyUnload = async (order) => {
  if (
    !detail.value?.id ||
    !order?.id ||
    applyingUnloadId.value != null ||
    isOrderFinished(order)
  ) {
    return
  }

  const minutes = clampUnloadMinutes(unloadDrafts.value[order.id])
  unloadDrafts.value = {
    ...unloadDrafts.value,
    [order.id]: minutes,
  }

  if (minutes === Number(savedUnloadMinutes(order))) {
    return
  }

  applyingUnloadId.value = order.id
  try {
    const { data } = await api.put(`/api/admin/routes/${detail.value.id}`, {
      orders: [{ id: order.id, unloadingDurationMinutes: minutes }],
    })
    detail.value = data.route
    syncSelectedCourier()
    syncSelectedWarehouse()
    syncScheduleFields()
    syncUnloadDrafts()
    syncAddressDrafts()
    toast.success(t('deliveryRoutes.unloadApplied'))
  } catch (e) {
    showApiError(toast, e, t('deliveryRoutes.unloadApplyFailed'))
  } finally {
    applyingUnloadId.value = null
  }
}

const addressDraftOf = (order) => {
  if (!order?.id) {
    return { address: '', placeId: null }
  }
  return (
    addressDrafts.value[order.id] ?? {
      address: withoutCountry(order.formattedAddress || order.address) || '',
      placeId: order.placeId ?? null,
    }
  )
}

const setAddressDraft = (order, patch) => {
  if (!order?.id) {
    return
  }
  const current = addressDraftOf(order)
  addressDrafts.value = {
    ...addressDrafts.value,
    [order.id]: {
      address: Object.prototype.hasOwnProperty.call(patch, 'address')
        ? patch.address
        : current.address,
      placeId: Object.prototype.hasOwnProperty.call(patch, 'placeId')
        ? patch.placeId
        : current.placeId,
    },
  }
}

const syncAddressDrafts = () => {
  const next = {}
  for (const order of detail.value?.orders ?? []) {
    if (!order?.addressValid) {
      next[order.id] = {
        address: withoutCountry(order.formattedAddress || order.address) || '',
        placeId: order.placeId ?? null,
      }
    }
  }
  addressDrafts.value = next
}

const canSaveAddress = (order) => {
  if (!order?.id || order.addressValid || isOrderFinished(order) || savingAddressId.value != null) {
    return false
  }
  return Boolean(addressDraftOf(order).address?.trim())
}

const saveOrderAddress = async (order) => {
  if (!detail.value?.id || !canSaveAddress(order)) {
    return
  }

  const draft = addressDraftOf(order)
  savingAddressId.value = order.id
  try {
    const payload = {
      id: order.id,
      address: draft.address.trim(),
    }
    if (draft.placeId) {
      payload.placeId = draft.placeId
    }
    const { data } = await api.put(`/api/admin/routes/${detail.value.id}`, {
      orders: [payload],
    })
    detail.value = data.route
    syncSelectedCourier()
    syncSelectedWarehouse()
    syncScheduleFields()
    syncUnloadDrafts({ preserveDirty: true })
    syncAddressDrafts()
    toast.success(t('deliveryRoutes.addressSaved'))
  } catch (e) {
    showApiError(toast, e, t('deliveryRoutes.addressSaveFailed'))
  } finally {
    savingAddressId.value = null
  }
}


const loadCouriers = async () => {
  try {
    const { data } = await api.get('/api/admin/couriers')
    couriers.value = data.couriers ?? []
  } catch {
    couriers.value = []
  }
}

const loadWarehouses = async () => {
  try {
    const { data } = await api.get('/api/admin/warehouses')
    warehouses.value = data.warehouses ?? []
  } catch {
    warehouses.value = []
  }
}

const scheduleRange = () => {
  const now = new Date()
  const from = new Date(now.getFullYear(), now.getMonth() - 1, 1)
  const to = new Date(now.getFullYear(), now.getMonth() + 4, 0)
  const fmt = (d) => {
    const y = d.getFullYear()
    const m = String(d.getMonth() + 1).padStart(2, '0')
    const day = String(d.getDate()).padStart(2, '0')
    return `${y}-${m}-${day}`
  }
  return { from: fmt(from), to: fmt(to) }
}

const loadSchedule = async () => {
  const courierId = selectedCourier.value?.id
  if (!courierId) {
    occupiedDays.value = []
    return
  }
  const { from, to } = scheduleRange()
  try {
    const params = { from, to }
    if (detail.value?.id) {
      params.excludeRouteId = detail.value.id
    }
    const { data } = await api.get(`/api/admin/couriers/${courierId}/schedule`, { params })
    occupiedDays.value = data.days ?? []
  } catch {
    occupiedDays.value = []
  }
}

const sameId = (left, right) =>
  left != null && right != null && Number(left) === Number(right)

const applyRouteData = (routeData, { preserveDirty = false } = {}) => {
  if (!routeData) {
    return
  }
  detail.value = routeData
  syncSelectedCourier()
  syncSelectedWarehouse()
  syncScheduleFields()
  syncUnloadDrafts({ preserveDirty })
  syncAddressDrafts()
  if (commentsOrder.value?.id != null) {
    commentsOrder.value =
      routeData.orders?.find((item) => sameId(item.id, commentsOrder.value.id)) ?? null
  }
}

const loadRoute = async ({ silent = false } = {}) => {
  if (!silent) {
    loading.value = true
    detail.value = null
  }
  try {
    const { data } = await api.get(`/api/admin/routes/${route.params.id}`)
    applyRouteData(data.route, { preserveDirty: silent })
    if (!silent) {
      await loadSchedule()
    }
  } catch (e) {
    if (!silent) {
      showApiError(toast, e, t('deliveryRoutes.loadDetailFailed'))
    }
  } finally {
    if (!silent) {
      loading.value = false
    }
  }
}

const saveRoute = async () => {
  if (!detail.value || !canEditAssignment.value) {
    return
  }

  if (!selectedCourier.value?.id || !scheduledDate.value) {
    toast.error(t('deliveryRoutes.scheduleRequired'))
    return
  }

  saving.value = true
  try {
    const originId = selectedWarehouse.value?.id ?? COURIER_LOCATION_ORIGIN
    const payload = {
      courierId: selectedCourier.value.id,
      scheduledDate: scheduledDate.value,
      scheduledStartTime: scheduledStartTime.value || null,
    }

    if (originId === COURIER_LOCATION_ORIGIN) {
      payload.originType = COURIER_LOCATION_ORIGIN
      payload.warehouseId = null
    } else {
      payload.originType = 'warehouse'
      payload.warehouseId = originId
    }

    const { data } = await api.put(`/api/admin/routes/${detail.value.id}`, payload)
    detail.value = data.route
    syncSelectedCourier()
    syncSelectedWarehouse()
    syncScheduleFields()
    syncUnloadDrafts({ preserveDirty: true })
    syncAddressDrafts()
    toast.success(t('deliveryRoutes.saved'))
  } catch (e) {
    showApiError(toast, e, t('deliveryRoutes.saveFailed'))
  } finally {
    saving.value = false
  }
}

const askDelete = () => {
  if (!detail.value?.id) {
    return
  }
  deleteModalOpen.value = true
}

const defaultAddOrderPosition = () => {
  const orders = detail.value?.orders
  let max = 0
  if (Array.isArray(orders)) {
    for (const order of orders) {
      const pos = Number(order?.position) || 0
      if (pos > max) {
        max = pos
      }
    }
  }
  const preferred = max > 0 ? max + 1 : 2
  const min = minAddOrderPosition.value
  if (min != null && preferred < min) {
    return min
  }
  return preferred
}

const openAddOrderModal = () => {
  if (!detail.value?.id || !canAddOrder.value) {
    return
  }
  addOrderForm.value = {
    position: defaultAddOrderPosition(),
    clientName: '',
    address: '',
    placeId: null,
    phone: '',
    email: '',
    unloadingDurationMinutes: UNLOAD_DEFAULT,
    weightKg: '',
    products: [''],
  }
  addOrderModalOpen.value = true
}

const addOrderProductRow = () => {
  addOrderForm.value.products = [...addOrderForm.value.products, '']
}

const removeOrderProductRow = (index) => {
  const next = addOrderForm.value.products.filter((_, i) => i !== index)
  addOrderForm.value.products = next.length > 0 ? next : ['']
}

const submitAddOrder = async () => {
  if (!detail.value?.id || addingOrder.value || !canAddOrder.value) {
    return
  }

  const position = Number.parseInt(String(addOrderForm.value.position), 10)
  const minPosition = minAddOrderPosition.value ?? 1
  if (!Number.isFinite(position) || position < minPosition) {
    toast.error(
      isRouteStarted.value
        ? t('deliveryRoutes.addOrderPositionInvalidStarted', { min: minPosition })
        : t('deliveryRoutes.addOrderPositionInvalid'),
    )
    return
  }

  const clientName = String(addOrderForm.value.clientName ?? '').trim()
  if (!clientName) {
    toast.error(t('deliveryRoutes.addOrderClientRequired'))
    return
  }

  const address = String(addOrderForm.value.address ?? '').trim()
  if (!address) {
    toast.error(t('deliveryRoutes.addOrderAddressRequired'))
    return
  }

  const products = (addOrderForm.value.products ?? [])
    .map((line) => String(line ?? '').trim())
    .filter(Boolean)

  const payload = {
    position,
    clientName,
    address,
    unloadingDurationMinutes: clampUnloadMinutes(addOrderForm.value.unloadingDurationMinutes),
    products,
  }

  if (addOrderForm.value.placeId) {
    payload.placeId = addOrderForm.value.placeId
  }

  const phone = String(addOrderForm.value.phone ?? '').trim()
  if (phone) {
    payload.phone = phone
  }

  const email = String(addOrderForm.value.email ?? '').trim()
  if (email) {
    payload.email = email
  }

  const weightRaw = String(addOrderForm.value.weightKg ?? '').trim()
  if (weightRaw !== '') {
    const weightKg = Number(weightRaw)
    if (!Number.isFinite(weightKg) || weightKg < 0) {
      toast.error(t('deliveryRoutes.addOrderFailed'))
      return
    }
    payload.weightKg = weightKg
  }

  addingOrder.value = true
  try {
    const { data } = await api.post(`/api/admin/routes/${detail.value.id}/orders`, payload)
    applyRouteData(data.route)
    addOrderModalOpen.value = false
    toast.success(t('deliveryRoutes.addOrderSuccess'))
  } catch (e) {
    showApiError(toast, e, t('deliveryRoutes.addOrderFailed'))
  } finally {
    addingOrder.value = false
  }
}

const confirmDelete = async () => {
  if (!detail.value?.id || deleting.value) {
    return
  }

  deleting.value = true
  try {
    await api.delete(`/api/admin/routes/${detail.value.id}`)
    toast.success(t('deliveryRoutes.deleted'))
    deleteModalOpen.value = false
    router.push({ name: 'routes' })
  } catch (e) {
    showApiError(toast, e, t('deliveryRoutes.deleteFailed'))
    deleteModalOpen.value = false
  } finally {
    deleting.value = false
  }
}

const formatDate = (value) => {
  if (!value) {
    return '—'
  }
  try {
    return new Date(value).toLocaleString(locale.value)
  } catch {
    return value
  }
}

const WEEKDAY_KEYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat']

const formatScheduledDateWithWeekday = (value) => {
  if (!value) {
    return '—'
  }
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value))
  if (!match) {
    return value
  }
  const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
  return t(`deliveryRoutes.weekdayFull.${WEEKDAY_KEYS[date.getDay()]}`)
}

const displayAddress = (order) =>
  withoutCountry(order.formattedAddress || order.address)

const accessoryIndexSet = (order) =>
  new Set(
    (order?.accessoryProductIndexes ?? [])
      .map((index) => Number(index))
      .filter((index) => Number.isInteger(index) && index >= 0),
  )

const regularProductsOf = (order) => {
  const products = order?.products ?? []
  const accessories = accessoryIndexSet(order)
  return products
    .map((product, index) => ({ product, index }))
    .filter(({ index }) => !accessories.has(index))
}

const accessoryProductsOf = (order) => {
  const products = order?.products ?? []
  const accessories = accessoryIndexSet(order)
  return products
    .map((product, index) => ({ product, index }))
    .filter(({ index }) => accessories.has(index))
}

const productBackgroundStyle = (order, index) => {
  const color = order?.productBackgroundColors?.[index]
  if (!color || typeof color !== 'string') {
    return undefined
  }
  return { backgroundColor: color }
}

const isProductDelivered = (order, index) => {
  if (order.status !== 'delivered') {
    return false
  }
  // Legacy completions before per-product tracking: treat all as delivered.
  if (order.deliveredProductIndexes == null) {
    return true
  }
  return order.deliveredProductIndexes.includes(index)
}

/** Delivered stop where at least one product was not handed over. */
const isPartialDelivery = (order) => {
  if (order.deliveryMethod === 'partial') {
    return true
  }
  if (order.status !== 'delivered') {
    return false
  }
  const products = order.products ?? []
  if (products.length === 0 || order.deliveredProductIndexes == null) {
    return false
  }
  return products.some((_, index) => !isProductDelivered(order, index))
}

const needsReturnDestination = (order) =>
  Boolean(order?.isExchange) ||
  Boolean(order?.isPickupOnly) ||
  order?.status === 'refused' ||
  isPartialDelivery(order)

const filteredOrders = computed(() => {
  const orders = detail.value?.orders ?? []
  if (!showOnlyReturns.value) {
    return orders
  }
  return orders.filter((order) => needsReturnDestination(order))
})

const positionBadgeClass = (order) => {
  if (needsReturnDestination(order)) {
    return order.returnDestination
      ? 'border border-yellow-700 bg-yellow-500 text-white'
      : 'border border-red-800 bg-red-600 text-white'
  }
  if (order.status === 'delivered') {
    return 'border border-emerald-800 bg-emerald-600 text-white'
  }
  return 'border border-gray-400 bg-gray-100 text-gray-700 dark:border-slate-500 dark:bg-slate-700 dark:text-slate-200'
}

const deliveryMethodLabel = (order) => {
  switch (order.deliveryMethod) {
    case 'personal':
      return t('deliveryRoutes.methodPersonal')
    case 'left_on_site':
      return t('deliveryRoutes.methodLeftOnSite')
    case 'neighbor':
      return t('deliveryRoutes.methodNeighbor')
    case 'partial':
      return t('deliveryRoutes.methodPartial')
    case 'not_delivered':
      return t('deliveryRoutes.methodNotDelivered')
    default:
      return null
  }
}

const orderStatusBadgeLabel = (order) => {
  const methodLabel = deliveryMethodLabel(order)
  if (methodLabel) {
    return methodLabel
  }
  if (order.status === 'refused') {
    return t('deliveryRoutes.statusRefused')
  }
  if (isPartialDelivery(order)) {
    return t('deliveryRoutes.statusPartial')
  }
  if (order.status === 'delivered') {
    return t('deliveryRoutes.statusDelivered')
  }
  return null
}

const openOrderDetail = (order) => {
  if (!detail.value?.id || !order?.id) {
    return
  }
  router.push({
    name: 'route-order-detail',
    params: { id: detail.value.id, orderId: order.id },
  })
}

const announcementEmailFailed = (order) =>
  Boolean(order?.email) &&
  !order?.announcementEmailSentAt &&
  Boolean(order?.announcementEmailFailedAt)

const announcementEmailTitle = (order) => {
  if (!order?.email) {
    return t('deliveryRoutes.emailNotifyMissing')
  }
  if (sendingAnnouncementId.value === order?.id) {
    return t('deliveryRoutes.emailNotifySending')
  }
  if (order.announcementEmailSentAt) {
    return t('deliveryRoutes.emailNotifySent')
  }
  if (announcementEmailFailed(order)) {
    return t('deliveryRoutes.emailNotifyFailed')
  }
  return t('deliveryRoutes.emailNotifyTitle', { email: order.email })
}

const patchAnnouncementOrder = (nextOrder) => {
  if (!nextOrder?.id || !detail.value?.orders) {
    return
  }
  const orderIndex = detail.value.orders.findIndex((item) => sameId(item.id, nextOrder.id))
  if (orderIndex === -1) {
    return
  }
  const nextOrders = [...detail.value.orders]
  nextOrders[orderIndex] = { ...nextOrders[orderIndex], ...nextOrder }
  detail.value = { ...detail.value, orders: nextOrders }
}

const sendAnnouncementEmail = async (order) => {
  if (!detail.value?.id || !order?.id || !order.email || order.announcementEmailSentAt) {
    return
  }
  if (sendingAnnouncementId.value === order.id) {
    return
  }

  sendingAnnouncementId.value = order.id
  try {
    const { data } = await api.post(
      `/api/admin/routes/${detail.value.id}/orders/${order.id}/send-announcement`,
    )
    if (data?.route?.orders) {
      applyRouteData(data.route, { preserveDirty: true })
    } else if (data?.order) {
      patchAnnouncementOrder(data.order)
    }
    toast.success(t('deliveryRoutes.emailNotifySentSuccess'))
  } catch (e) {
    const payload = e?.response?.data
    if (payload?.order) {
      patchAnnouncementOrder(payload.order)
    } else {
      patchAnnouncementOrder({
        ...order,
        announcementEmailFailedAt: new Date().toISOString(),
      })
    }
    showApiError(toast, e, t('deliveryRoutes.emailNotifySendFailed'))
  } finally {
    sendingAnnouncementId.value = null
  }
}

const downloadCompletionPdf = async () => {
  if (!detail.value?.id || downloadingPdf.value) {
    return
  }

  downloadingPdf.value = true
  try {
    const { data } = await api.get(`/api/admin/routes/${detail.value.id}/completion-pdf`, {
      responseType: 'blob',
    })
    const url = URL.createObjectURL(data)
    const link = document.createElement('a')
    link.href = url
    link.download = routeCompletionPdfFilename(detail.value.name, detail.value.id)
    link.click()
    URL.revokeObjectURL(url)
  } catch (e) {
    showApiError(toast, e, t('deliveryRoutes.downloadPdfFailed'))
  } finally {
    downloadingPdf.value = false
  }
}

const applyRealtimePayload = (event, data) => {
  if (!detail.value || !data?.route) {
    return
  }
  if (data.route.id != null && !sameId(data.route.id, detail.value.id)) {
    return
  }

  if (
    event === 'route.started' ||
    event === 'route.completed' ||
    event === 'route.continued' ||
    event === 'route.delayed'
  ) {
    applyRouteData(data.route, { preserveDirty: true })
    return
  }

  if (
    event === 'order.completed' ||
    event === 'order.refused' ||
    event === 'order.updated'
  ) {
    const currentOrders = Array.isArray(detail.value.orders) ? detail.value.orders : []
    const nextOrders = Array.isArray(data.route.orders)
      ? [...data.route.orders]
      : [...currentOrders]
    if (data.order?.id != null) {
      const orderIndex = nextOrders.findIndex((item) => sameId(item.id, data.order.id))
      if (orderIndex !== -1) {
        nextOrders[orderIndex] = {
          ...nextOrders[orderIndex],
          ...data.order,
        }
      }
    }
    applyRouteData(
      {
        ...detail.value,
        ...data.route,
        orders: nextOrders,
      },
      { preserveDirty: true },
    )
  }
}

const { start: startRealtime, stop: stopRealtime } = useRealtime({
  routeId: () => route.params.id,
  onEvent: applyRealtimePayload,
  onResync: () => {
    void loadRoute({ silent: true })
  },
})

onMounted(async () => {
  await Promise.all([loadCouriers(), loadWarehouses()])
  await loadRoute()
  startRealtime()
})

watch(
  () => route.params.id,
  async () => {
    showOnlyReturns.value = false
    stopRealtime()
    await loadRoute()
    startRealtime()
  },
)

watch(courierOptions, () => {
  if (detail.value) {
    syncSelectedCourier()
  }
})

watch(warehouseOptions, () => {
  if (detail.value) {
    syncSelectedWarehouse()
  }
})

watch(
  () => selectedCourier.value?.id,
  () => {
    if (canEditAssignment.value) {
      void loadSchedule()
    }
  },
)
</script>

<template>
  <LayoutAuthenticated>
    <SectionMain>
      <SectionTitleLineWithButton :icon="mdiRoutes" :title="title" main>
        <div class="flex flex-wrap items-center justify-end gap-2">
          <BaseButton
            :label="t('deliveryRoutes.backToList')"
            :icon="mdiArrowLeft"
            color="whiteDark"
            @click="router.push({ name: 'routes' })"
          />
          <BaseButton
            v-if="detail && canEditAssignment"
            :label="saving ? t('deliveryRoutes.saving') : t('deliveryRoutes.save')"
            :icon="saving ? mdiLoading : mdiContentSave"
            color="info"
            :disabled="saving || loading || deleting"
            @click="saveRoute"
          />
          <BaseButton
            v-if="detail"
            :label="t('deliveryRoutes.delete')"
            :icon="mdiTrashCan"
            color="danger"
            :disabled="loading || deleting || saving"
            @click="askDelete"
          />
        </div>
      </SectionTitleLineWithButton>

      <CardBox v-if="loading" class="mb-6">
        <div class="flex items-center gap-2 p-4 text-gray-500">
          <BaseIcon :path="mdiLoading" class="animate-spin" size="20" />
          {{ t('deliveryRoutes.loading') }}
        </div>
      </CardBox>

      <template v-else-if="detail">
        <CardBox class="mb-6">
          <div class="flex flex-wrap items-end justify-between gap-3">
            <div class="grid flex-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
              <div>
                <div class="text-xs text-gray-500 uppercase">{{ t('deliveryRoutes.orders') }}</div>
                <div>{{ detail.orderCount }}</div>
              </div>
              <div>
                <div class="text-xs text-gray-500 uppercase">{{ t('deliveryRoutes.created') }}</div>
                <div>{{ formatDate(detail.createdAt) }}</div>
              </div>
              <div v-if="detail.totalDurationText">
                <div class="text-xs text-gray-500 uppercase">{{ t('deliveryRoutes.total') }}</div>
                <div>{{ detail.totalDurationText }} · {{ detail.totalDistanceText }}</div>
              </div>
              <div>
                <div class="text-xs text-gray-500 uppercase">{{ t('deliveryRoutes.routeStatus') }}</div>
                <div>{{ routeStatusLabel }}</div>
              </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <BaseButton
                v-if="detail.mapsUrl"
                color="success"
                :icon="mdiGoogleMaps"
                :label="t('deliveryRoutes.openMaps')"
                :href="detail.mapsUrl"
                target="_blank"
              />
              <BaseButton
                v-if="canDownloadCompletionPdf"
                color="info"
                :icon="downloadingPdf ? mdiLoading : mdiFilePdfBox"
                :label="
                  downloadingPdf
                    ? t('deliveryRoutes.downloadingPdf')
                    : t('deliveryRoutes.downloadPdf')
                "
                :disabled="downloadingPdf || loading"
                @click="downloadCompletionPdf"
              />
            </div>
          </div>
        </CardBox>

        <CardBox class="mb-6">
          <div class="grid gap-4 md:grid-cols-2">
            <template v-if="canEditAssignment">
              <FormField :label="t('deliveryRoutes.courier')" :help="t('deliveryRoutes.courierHelp')">
                <FormControl v-model="selectedCourier" :options="courierOptions" />
              </FormField>
              <FormField
                :label="t('deliveryRoutes.warehouse')"
                :help="t('deliveryRoutes.warehouseHelp')"
              >
                <FormControl v-model="selectedWarehouse" :options="warehouseOptions" />
              </FormField>
              <FormField :label="t('deliveryRoutes.scheduledDate')">
                <WeekdayDatePicker
                  v-model="scheduledDate"
                  :occupied-days="occupiedDays"
                  :allow-date="detail?.scheduledDate"
                  block-occupied
                  :disabled="saving"
                />
              </FormField>
            </template>
            <template v-else>
              <div>
                <div class="text-xs text-gray-500 uppercase">{{ t('deliveryRoutes.courier') }}</div>
                <div>{{ detail.courier?.name || t('deliveryRoutes.courierUnassigned') }}</div>
              </div>
              <div>
                <div class="text-xs text-gray-500 uppercase">{{ t('deliveryRoutes.warehouse') }}</div>
                <div>
                  {{
                    detail.originType === 'courier_location' || !detail.warehouse?.name
                      ? t('deliveryRoutes.warehouseCourierLocation')
                      : detail.warehouse.name
                  }}
                </div>
              </div>
              <div>
                <div class="text-xs text-gray-500 uppercase">{{ t('deliveryRoutes.scheduledDate') }}</div>
                <div>{{ formatScheduledDateWithWeekday(detail.scheduledDate) }}</div>
              </div>
            </template>
            <FormField
              :label="t('deliveryRoutes.scheduledStartTime')"
              :help="actualStartLabel ? undefined : t('deliveryRoutes.scheduledStartTimeHelp')"
            >
              <div>
                <FormControl
                  v-model="scheduledStartTime"
                  type="time"
                  :disabled="!canEditAssignment || saving"
                />
                <p
                  v-if="actualStartLabel"
                  class="mt-1 text-xs text-gray-500 dark:text-slate-400"
                >
                  {{ actualStartLabel }}
                </p>
              </div>
            </FormField>
          </div>
        </CardBox>

        <div
          v-if="detail.orders?.length || canAddOrder"
          class="mb-4 flex flex-wrap items-center justify-between gap-3"
        >
          <FormCheckRadio
            v-if="detail.orders?.length"
            v-model="showOnlyReturns"
            name="showOnlyReturns"
            type="checkbox"
            :input-value="true"
            :label="t('deliveryRoutes.filterReturnsOnly')"
          />
          <BaseButton
            v-if="canAddOrder"
            class="ml-auto"
            color="info"
            :icon="mdiPlus"
            :label="t('deliveryRoutes.addOrder')"
            :disabled="loading || addingOrder || saving"
            @click="openAddOrderModal"
          />
        </div>

        <CardBox v-if="!detail.orders?.length || !filteredOrders.length">
          <CardBoxComponentEmpty />
        </CardBox>

        <CardBox v-else has-table>
          <table>
            <thead>
              <tr>
                <th>#</th>
                <th>{{ t('deliveryRoutes.clientName') }}</th>
                <th>{{ t('deliveryRoutes.duration') }}</th>
                <th>{{ t('deliveryRoutes.arrivalTime') }}</th>
                <th>
                  {{ t('deliveryRoutes.unloadTime') }}
                  <span class="ml-1 text-xs font-normal normal-case text-gray-500 dark:text-slate-400">
                    {{ t('deliveryRoutes.unloadMinutesUnit') }}
                  </span>
                </th>
                <th>{{ t('deliveryRoutes.comment') }}</th>
                <th class="w-12 text-center">
                  <span class="sr-only">{{ t('deliveryRoutes.emailNotify') }}</span>
                  <BaseIcon :path="mdiEmailOutline" size="18" class="inline-block text-gray-500" />
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="order in filteredOrders"
                :key="order.id"
                class="cursor-pointer hover:bg-gray-50 dark:hover:bg-slate-800/60"
                @click="openOrderDetail(order)"
              >
                <td class="lg:align-top" :data-label="'#'">
                  <span
                    class="inline-flex h-8 w-8 items-center justify-center rounded-full text-sm font-bold"
                    :class="positionBadgeClass(order)"
                  >
                    {{ order.position }}
                  </span>
                </td>
                <td :data-label="t('deliveryRoutes.clientName')">
                  <div class="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium">
                    <span>{{ order.clientName }}</span>
                    <span
                      v-if="order.isExchange"
                      class="whitespace-nowrap text-xs font-bold uppercase text-violet-700 dark:text-violet-300"
                    >
                      {{ t('deliveryRoutes.statusExchange') }}
                    </span>
                    <span
                      v-if="orderStatusBadgeLabel(order)"
                      class="whitespace-nowrap text-xs font-bold uppercase"
                      :class="{
                        'text-red-600':
                          order.status === 'refused' ||
                          order.deliveryMethod === 'not_delivered',
                        'text-yellow-600': isPartialDelivery(order),
                        'text-emerald-600':
                          order.status === 'delivered' && !isPartialDelivery(order),
                      }"
                    >
                      {{ orderStatusBadgeLabel(order) }}
                    </span>
                  </div>
                  <div
                    v-if="needsReturnDestination(order)"
                    class="mt-2 max-w-xs"
                    @click.stop
                  >
                    <div class="mb-1 text-sm font-semibold text-gray-500 uppercase dark:text-slate-400">
                      {{ t('deliveryRoutes.returnDestination') }}
                    </div>
                    <FormControl
                      v-if="editingReturnDestinationId === order.id"
                      :model-value="returnDestinationSelectValue(order)"
                      :options="returnDestinationOptions"
                      value-key="id"
                      :disabled="savingReturnDestinationId === order.id"
                      @update:model-value="saveReturnDestination(order, $event)"
                    />
                    <div
                      v-else
                      class="flex items-center gap-1.5"
                    >
                      <span
                        class="inline-flex whitespace-nowrap rounded-full px-3 py-1 text-sm font-semibold"
                        :class="
                          order.returnDestination
                            ? 'bg-yellow-100 text-yellow-800 dark:bg-yellow-950/50 dark:text-yellow-200'
                            : 'bg-red-100 text-red-700 dark:bg-red-950/50 dark:text-red-300'
                        "
                      >
                        {{
                          order.returnDestination
                            ? returnDestinationOptionOf(order).label
                            : '—'
                        }}
                      </span>
                      <button
                        type="button"
                        class="rounded p-1 text-gray-500 hover:bg-black/5 hover:text-gray-800 dark:text-slate-400 dark:hover:bg-white/10 dark:hover:text-slate-200"
                        :title="t('deliveryRoutes.edit')"
                        :aria-label="t('deliveryRoutes.edit')"
                        :disabled="savingReturnDestinationId === order.id"
                        @click="startEditReturnDestination(order)"
                      >
                        <BaseIcon :path="mdiPencil" size="16" />
                      </button>
                    </div>
                  </div>
                  <div
                    v-if="order.addressValid"
                    class="mt-1 flex items-center gap-1.5 text-sm"
                  >
                    <BaseIcon
                      :path="mdiCheckCircle"
                      class="shrink-0 text-emerald-600"
                      size="16"
                    />
                    <span>{{ displayAddress(order) }}</span>
                  </div>
                  <div
                    v-else
                    class="mt-1 space-y-1.5"
                  >
                    <div class="flex items-start gap-1.5 text-xs text-red-600">
                      <BaseIcon
                        :path="mdiAlertCircle"
                        class="mt-0.5 shrink-0"
                        size="16"
                      />
                      <span>{{ t('deliveryRoutes.addressMissingHelp') }}</span>
                    </div>
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start">
                      <div class="min-w-0 flex-1">
                        <AddressAutocomplete
                          :model-value="addressDraftOf(order).address"
                          :place-id="addressDraftOf(order).placeId"
                          :placeholder="t('deliveryRoutes.addressPlaceholder')"
                          :disabled="isOrderFinished(order) || savingAddressId === order.id"
                          @update:model-value="setAddressDraft(order, { address: $event })"
                          @update:place-id="setAddressDraft(order, { placeId: $event })"
                        />
                      </div>
                      <BaseButton
                        color="info"
                        :label="t('deliveryRoutes.addressSave')"
                        :icon="savingAddressId === order.id ? mdiLoading : mdiContentSave"
                        :disabled="!canSaveAddress(order)"
                        small
                        @click="saveOrderAddress(order)"
                      />
                    </div>
                  </div>
                  <div
                    v-if="order.weightKg != null"
                    class="mt-1 text-xs text-gray-500 dark:text-slate-400"
                  >
                    {{
                      t('deliveryRoutes.weightValue', {
                        value: Number(order.weightKg).toLocaleString(locale, {
                          minimumFractionDigits: 1,
                          maximumFractionDigits: 1,
                        }),
                      })
                    }}
                  </div>
                  <div
                    v-if="regularProductsOf(order).length"
                    class="mt-2 space-y-0.5 text-xs text-gray-600 dark:text-slate-300"
                  >
                    <div
                      v-for="{ product, index } in regularProductsOf(order)"
                      :key="`p-${order.id}-${index}`"
                      class="rounded px-1"
                      :style="productBackgroundStyle(order, index)"
                    >
                      {{ product }}
                    </div>
                  </div>
                  <div
                    v-if="accessoryProductsOf(order).length"
                    class="mt-2 space-y-0.5 text-xs"
                  >
                    <div class="font-semibold tracking-wide text-gray-500 uppercase dark:text-slate-400">
                      {{ t('deliveryRoutes.accessories') }}
                    </div>
                    <div
                      v-for="{ product, index } in accessoryProductsOf(order)"
                      :key="`a-${order.id}-${index}`"
                      class="rounded px-1 text-gray-600 dark:text-slate-300"
                      :style="productBackgroundStyle(order, index)"
                    >
                      {{ product }}
                    </div>
                  </div>
                </td>
                <td
                  :data-label="t('deliveryRoutes.duration')"
                  class="whitespace-nowrap font-semibold"
                >
                  <div>{{ order.travelDurationText || '—' }}</div>
                  <div
                    v-if="order.travelDistanceText"
                    class="mt-0.5 text-xs font-normal text-gray-500 dark:text-slate-400"
                  >
                    {{ order.travelDistanceText }}
                  </div>
                  <div
                    v-if="isNextPendingOrder(order)"
                    class="mt-0.5 text-xs font-normal text-red-600"
                  >
                    {{
                      t('deliveryRoutes.delayMinutesValue', {
                        minutes: routeDelayMinutes,
                      })
                    }}
                  </div>
                </td>
                <td
                  :data-label="t('deliveryRoutes.arrivalTime')"
                  class="whitespace-nowrap font-semibold"
                >
                  {{ order.arrivalTime || '—' }}
                </td>
                <td
                  :data-label="t('deliveryRoutes.unloadTime')"
                  class="whitespace-nowrap"
                  @click.stop
                >
                  <div class="flex items-center gap-0.5">
                    <input
                      class="w-12 rounded border border-gray-300 px-1.5 py-1 text-sm dark:border-slate-600 dark:bg-slate-800 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-500 dark:disabled:bg-slate-900 dark:disabled:text-slate-500"
                      type="number"
                      :min="UNLOAD_MIN"
                      :max="UNLOAD_MAX"
                      :value="unloadDrafts[order.id] ?? savedUnloadMinutes(order)"
                      :disabled="
                        isOrderFinished(order) || applyingUnloadId === order.id
                      "
                      :aria-label="`${t('deliveryRoutes.unloadTime')} (${t('deliveryRoutes.unloadMinutesUnit')})`"
                      @input="onUnloadDraftInput(order.id, $event)"
                    />
                    <button
                      v-if="!isOrderFinished(order)"
                      type="button"
                      class="inline-flex items-center justify-center rounded p-1 transition-colors"
                      :class="
                        isUnloadDirty(order.id)
                          ? 'text-blue-600 hover:bg-blue-50 dark:text-blue-400 dark:hover:bg-slate-700'
                          : 'cursor-default text-gray-300 dark:text-slate-600'
                      "
                      :disabled="
                        applyingUnloadId != null || !isUnloadDirty(order.id)
                      "
                      :title="t('deliveryRoutes.unloadApply')"
                      :aria-label="t('deliveryRoutes.unloadApply')"
                      @click="applyUnload(order)"
                    >
                      <BaseIcon
                        :path="
                          applyingUnloadId === order.id ? mdiLoading : mdiCalculator
                        "
                        :class="{ 'animate-spin': applyingUnloadId === order.id }"
                        size="20"
                      />
                    </button>
                  </div>
                </td>
                <td
                  :data-label="t('deliveryRoutes.comment')"
                  class="max-w-xs cursor-pointer text-sm"
                  :title="t('deliveryRoutes.commentsAddHint')"
                  @click.stop="openCommentsModal(order)"
                >
                  <div
                    v-if="
                      order.comments?.length ||
                      order.courierComments?.length ||
                      order.courierComment
                    "
                    class="space-y-1"
                  >
                    <div
                      v-for="comment in order.comments"
                      :key="comment.id"
                      class="rounded border-l-4 px-2 py-1 text-xs"
                      :class="commentRowClass(comment.color)"
                    >
                      {{ comment.text }}
                    </div>
                    <template v-if="order.courierComments?.length">
                      <div
                        v-for="comment in order.courierComments"
                        :key="`courier-${comment.id}`"
                        class="rounded border border-slate-200 bg-slate-50 px-2 py-1 text-xs text-slate-700 dark:border-slate-600 dark:bg-slate-800/60 dark:text-slate-200"
                        :title="t('deliveryRoutes.courierComment')"
                      >
                        {{ comment.text }}
                      </div>
                    </template>
                    <div
                      v-else-if="order.courierComment"
                      class="rounded border border-slate-200 bg-slate-50 px-2 py-1 text-xs text-slate-700 dark:border-slate-600 dark:bg-slate-800/60 dark:text-slate-200"
                      :title="t('deliveryRoutes.courierComment')"
                    >
                      {{ order.courierComment }}
                    </div>
                  </div>
                  <span v-else class="text-gray-400">—</span>
                </td>
                <td
                  :data-label="t('deliveryRoutes.emailNotify')"
                  class="text-center"
                  @click.stop
                >
                  <button
                    type="button"
                    class="inline-flex items-center justify-center rounded p-1.5 transition-colors"
                    :class="{
                      'cursor-default text-gray-300 dark:text-slate-600': !order.email,
                      'cursor-default text-green-600 dark:text-green-400':
                        order.email && order.announcementEmailSentAt,
                      'cursor-pointer text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-slate-700':
                        announcementEmailFailed(order) &&
                        sendingAnnouncementId !== order.id,
                      'cursor-wait text-blue-600 dark:text-blue-400':
                        order.email &&
                        !order.announcementEmailSentAt &&
                        sendingAnnouncementId === order.id,
                      'cursor-pointer text-blue-600 hover:bg-blue-50 dark:text-blue-400 dark:hover:bg-slate-700':
                        order.email &&
                        !order.announcementEmailSentAt &&
                        !announcementEmailFailed(order) &&
                        sendingAnnouncementId !== order.id,
                    }"
                    :disabled="
                      !order.email ||
                      Boolean(order.announcementEmailSentAt) ||
                      sendingAnnouncementId === order.id
                    "
                    :title="announcementEmailTitle(order)"
                    :aria-label="announcementEmailTitle(order)"
                    @click="sendAnnouncementEmail(order)"
                  >
                    <BaseIcon
                      :path="
                        sendingAnnouncementId === order.id
                          ? mdiLoading
                          : order.announcementEmailSentAt || announcementEmailFailed(order)
                            ? mdiEmail
                            : mdiEmailOutline
                      "
                      size="20"
                      :class="{ 'animate-spin': sendingAnnouncementId === order.id }"
                    />
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </CardBox>

        <OrderCommentsModal
          v-model="commentsModalOpen"
          :route-id="detail?.id"
          :order-id="commentsOrder?.id"
          :comments="commentsOrder?.comments ?? []"
          :courier-comment="commentsOrder?.courierComment ?? ''"
          :courier-comments="commentsOrder?.courierComments ?? []"
          :client-name="commentsOrder?.clientName ?? ''"
          @saved="onCommentsSaved"
        />

        <CardBoxModal
          v-model="addOrderModalOpen"
          :title="t('deliveryRoutes.addOrderTitle')"
          button="info"
          :button-label="
            addingOrder ? t('deliveryRoutes.saving') : t('deliveryRoutes.addOrderSubmit')
          "
          has-cancel
          is-form
          wide
          :is-processing="addingOrder"
          @confirm="submitAddOrder"
        >
          <div class="grid gap-4">
            <FormField
              :label="t('deliveryRoutes.addOrderPosition')"
              :help="addOrderPositionHelp"
            >
              <FormControl
                v-model="addOrderForm.position"
                type="number"
                :disabled="addingOrder"
                :min="minAddOrderPosition ?? 1"
                step="1"
                required
              />
            </FormField>
            <FormField :label="t('deliveryRoutes.clientName')">
              <FormControl
                v-model="addOrderForm.clientName"
                :disabled="addingOrder"
                required
              />
            </FormField>
            <FormField :label="t('deliveryRoutes.address')">
              <AddressAutocomplete
                v-model="addOrderForm.address"
                v-model:place-id="addOrderForm.placeId"
                :placeholder="t('deliveryRoutes.addressPlaceholder')"
                :disabled="addingOrder"
                required
              />
            </FormField>
            <div class="grid gap-4 md:grid-cols-2">
              <FormField :label="t('deliveryRoutes.phone')">
                <FormControl v-model="addOrderForm.phone" :disabled="addingOrder" />
              </FormField>
              <FormField :label="t('deliveryRoutes.clientEmail')">
                <FormControl
                  v-model="addOrderForm.email"
                  type="email"
                  :disabled="addingOrder"
                />
              </FormField>
            </div>
            <div class="grid gap-4 md:grid-cols-2">
              <FormField :label="t('deliveryRoutes.unloadTime')">
                <FormControl
                  v-model="addOrderForm.unloadingDurationMinutes"
                  type="number"
                  :min="UNLOAD_MIN"
                  :max="UNLOAD_MAX"
                  :disabled="addingOrder"
                />
              </FormField>
              <FormField :label="t('deliveryRoutes.weight')">
                <FormControl
                  v-model="addOrderForm.weightKg"
                  type="number"
                  min="0"
                  step="0.1"
                  :disabled="addingOrder"
                />
              </FormField>
            </div>
            <FormField :label="t('deliveryRoutes.products')">
              <div class="grid gap-2">
                <div
                  v-for="(_, index) in addOrderForm.products"
                  :key="index"
                  class="flex items-center gap-2"
                >
                  <FormControl
                    v-model="addOrderForm.products[index]"
                    :placeholder="t('deliveryRoutes.addOrderProductPlaceholder')"
                    :disabled="addingOrder"
                    class="min-w-0 flex-1"
                  />
                  <BaseButton
                    v-if="addOrderForm.products.length > 1"
                    color="danger"
                    outline
                    small
                    :icon="mdiTrashCan"
                    :disabled="addingOrder"
                    :title="t('deliveryRoutes.addOrderProductRemove')"
                    @click="removeOrderProductRow(index)"
                  />
                </div>
                <div>
                  <BaseButton
                    color="info"
                    outline
                    small
                    :icon="mdiPlus"
                    :label="t('deliveryRoutes.addOrderProduct')"
                    :disabled="addingOrder"
                    @click="addOrderProductRow"
                  />
                </div>
              </div>
            </FormField>
          </div>
        </CardBoxModal>

        <CardBoxModal
          v-model="deleteModalOpen"
          :title="t('deliveryRoutes.deleteConfirmTitle')"
          button="danger"
          :button-label="t('deliveryRoutes.delete')"
          has-cancel
          :is-processing="deleting"
          @confirm="confirmDelete"
        >
          <p>
            {{
              t('deliveryRoutes.deleteConfirmBody', {
                name: detail?.name || '',
                date: detail?.scheduledDate || '—',
              })
            }}
          </p>
        </CardBoxModal>
      </template>
    </SectionMain>
  </LayoutAuthenticated>
</template>
