import { onUnmounted, ref } from 'vue'
import api from '@/api.js'

/**
 * Subscribe to admin realtime Mercure (SSE) events.
 *
 * @param {{
 *   routeId?: number|string|null|(() => number|string|null|undefined),
 *   onEvent: (event: string, data: any) => void,
 *   onResync?: () => void
 * }} options
 */
export function useRealtime(options = {}) {
  const connected = ref(false)
  let source = null
  let stopped = false
  let reconnectTimer = null
  let backoffMs = 1000
  let ticketExpiresAt = 0
  let hadOpenConnection = false
  let wasHidden = false

  const onEvent = typeof options.onEvent === 'function' ? options.onEvent : () => {}
  const onResync = typeof options.onResync === 'function' ? options.onResync : null

  const resolveRouteId = () => {
    const value = typeof options.routeId === 'function' ? options.routeId() : options.routeId
    if (value == null || value === '') {
      return null
    }
    return value
  }

  const clearReconnect = () => {
    if (reconnectTimer != null) {
      clearTimeout(reconnectTimer)
      reconnectTimer = null
    }
  }

  const closeSource = () => {
    if (source) {
      source.onopen = null
      source.onmessage = null
      source.onerror = null
      try {
        source.close()
      } catch {
        // ignore
      }
      source = null
    }
    connected.value = false
  }

  const scheduleReconnect = () => {
    if (stopped) {
      return
    }
    clearReconnect()
    const delay = backoffMs
    backoffMs = Math.min(backoffMs * 2, 15000)
    reconnectTimer = setTimeout(() => {
      void connect()
    }, delay)
  }

  const requestResync = () => {
    if (!onResync || stopped) {
      return
    }
    try {
      onResync()
    } catch {
      // ignore listener errors
    }
  }

  const fetchTicket = async () => {
    const params = {}
    const routeId = resolveRouteId()
    if (routeId != null) {
      params.routeId = routeId
    }
    const { data } = await api.get('/api/admin/realtime/ticket', { params })
    return data
  }

  const resolveHubBase = (ticketPayload) => {
    if (import.meta.env.VITE_MERCURE_URL) {
      return import.meta.env.VITE_MERCURE_URL
    }
    // Dev (Vite / LAN IP): always use the hub URL from the ticket.
    // Same-origin /.well-known/mercure only exists behind nginx in production.
    if (import.meta.env.DEV) {
      return ticketPayload?.hubUrl || 'http://localhost:3000/.well-known/mercure'
    }
    // Prod: same-origin via nginx /.well-known/mercure (avoids cross-subdomain CORS).
    if (typeof window !== 'undefined') {
      const host = window.location.hostname
      if (host && host !== 'localhost' && host !== '127.0.0.1') {
        return `${window.location.origin}/.well-known/mercure`
      }
    }
    return ticketPayload?.hubUrl || 'http://localhost:3000/.well-known/mercure'
  }

  const buildHubUrl = (ticketPayload) => {
    const hubBase = resolveHubBase(ticketPayload)
    const url = new URL(hubBase, typeof window !== 'undefined' ? window.location.origin : undefined)
    const topics = Array.isArray(ticketPayload?.topics) ? ticketPayload.topics : []
    for (const topic of topics) {
      if (typeof topic === 'string' && topic.length > 0) {
        url.searchParams.append('topic', topic)
      }
    }
    if (ticketPayload?.token) {
      url.searchParams.set('authorization', ticketPayload.token)
    }
    return url.toString()
  }

  const connect = async () => {
    if (stopped) {
      return
    }

    clearReconnect()
    closeSource()

    let ticketPayload
    try {
      ticketPayload = await fetchTicket()
    } catch {
      scheduleReconnect()
      return
    }

    if (!ticketPayload?.token) {
      scheduleReconnect()
      return
    }

    ticketExpiresAt = Number(ticketPayload.expiresAt) || 0

    try {
      source = new EventSource(buildHubUrl(ticketPayload))
    } catch {
      scheduleReconnect()
      return
    }

    source.onopen = () => {
      connected.value = true
      backoffMs = 1000
      // First open happens right after the initial HTTP load — skip.
      // Later opens mean we dropped the stream and may have missed events.
      if (hadOpenConnection) {
        requestResync()
      }
      hadOpenConnection = true
    }

    source.onmessage = (message) => {
      let payload
      try {
        payload = JSON.parse(message.data)
      } catch {
        return
      }
      if (!payload || typeof payload.event !== 'string') {
        return
      }
      onEvent(payload.event, payload.data ?? null)
    }

    source.onerror = () => {
      connected.value = false
      closeSource()
      if (ticketExpiresAt > 0 && ticketExpiresAt * 1000 - Date.now() < 5000) {
        backoffMs = Math.min(backoffMs, 1000)
      }
      scheduleReconnect()
    }
  }

  const onVisibilityChange = () => {
    if (typeof document === 'undefined') {
      return
    }
    if (document.hidden) {
      wasHidden = true
      return
    }
    if (wasHidden && !stopped) {
      wasHidden = false
      // Background tabs often drop SSE; refresh once we are visible again.
      requestResync()
    }
  }

  const stop = () => {
    stopped = true
    clearReconnect()
    closeSource()
    if (typeof document !== 'undefined') {
      document.removeEventListener('visibilitychange', onVisibilityChange)
    }
  }

  const start = () => {
    stopped = false
    backoffMs = 1000
    hadOpenConnection = false
    wasHidden = false
    if (typeof document !== 'undefined') {
      document.removeEventListener('visibilitychange', onVisibilityChange)
      document.addEventListener('visibilitychange', onVisibilityChange)
    }
    void connect()
  }

  onUnmounted(stop)

  return {
    connected,
    start,
    stop,
  }
}

/**
 * Merge list-level fields from a full route payload into an existing list row.
 */
export function applyRouteListPatch(existing, routePayload) {
  if (!routePayload || routePayload.id == null) {
    return existing
  }
  return {
    ...existing,
    progress: routePayload.progress ?? existing.progress,
    deliveredCount: routePayload.deliveredCount ?? existing.deliveredCount,
    completedCount: routePayload.completedCount ?? existing.completedCount,
    orderCount: routePayload.orderCount ?? existing.orderCount,
    startedAt: Object.prototype.hasOwnProperty.call(routePayload, 'startedAt')
      ? routePayload.startedAt
      : existing.startedAt,
    actualStartTime: Object.prototype.hasOwnProperty.call(routePayload, 'actualStartTime')
      ? routePayload.actualStartTime
      : existing.actualStartTime,
    completedAt: Object.prototype.hasOwnProperty.call(routePayload, 'completedAt')
      ? routePayload.completedAt
      : existing.completedAt,
    hasCompletionPdf: Object.prototype.hasOwnProperty.call(routePayload, 'hasCompletionPdf')
      ? routePayload.hasCompletionPdf
      : existing.hasCompletionPdf,
    totalDurationSeconds: routePayload.totalDurationSeconds ?? existing.totalDurationSeconds,
    totalDistanceMeters: routePayload.totalDistanceMeters ?? existing.totalDistanceMeters,
    totalDurationText: routePayload.totalDurationText ?? existing.totalDurationText,
    totalDistanceText: routePayload.totalDistanceText ?? existing.totalDistanceText,
    mapsUrl: routePayload.mapsUrl ?? existing.mapsUrl,
    scheduledDate: routePayload.scheduledDate ?? existing.scheduledDate,
    scheduledStartTime: routePayload.scheduledStartTime ?? existing.scheduledStartTime,
  }
}
