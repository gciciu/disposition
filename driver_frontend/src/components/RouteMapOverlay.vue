<script setup lang="ts">
import { importLibrary, setOptions } from "@googlemaps/js-api-loader";
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import { fetchMapsConfigRequest, type RouteOrder } from "../api";
import { dialPhone } from "../dialPhone";
import { type GeoPosition, watchPosition } from "../geolocation";
import { withoutCountry } from "../utils/address";

type OriginRect = {
  top: number;
  left: number;
  width: number;
  height: number;
};

const props = defineProps<{
  orders: RouteOrder[];
  nextOrder: RouteOrder | null;
  originRect: OriginRect | null;
}>();

const emit = defineEmits<{
  close: [];
  selectOrder: [order: RouteOrder];
}>();

const { t, locale } = useI18n();

const mapEl = ref<HTMLElement | null>(null);
const expanded = ref(false);
const closing = ref(false);
const loading = ref(true);
const loadError = ref("");
const currentPosition = ref<GeoPosition | null>(null);
const liveEtaTime = ref<string | null>(null);
const liveEtaDurationText = ref<string | null>(null);

let map: google.maps.Map | null = null;
let markers: google.maps.Marker[] = [];
let positionMarker: google.maps.Marker | null = null;
let directionsService: google.maps.DirectionsService | null = null;
let directionsRenderer: google.maps.DirectionsRenderer | null = null;
let expandTimer: number | null = null;
let closeTimer: number | null = null;
let routeTimer: number | null = null;
let stopWatchPosition: (() => void) | null = null;
let lastRouteKey = "";
let lastRouteAt = 0;

const ROUTE_MIN_INTERVAL_MS = 25000;
const ROUTE_MOVE_THRESHOLD_M = 45;

const pendingMappableOrders = computed(() =>
  props.orders.filter(
    (order) =>
      order.status === "pending" &&
      typeof order.lat === "number" &&
      typeof order.lng === "number" &&
      Number.isFinite(order.lat) &&
      Number.isFinite(order.lng),
  ),
);

const mappableOrders = computed(() =>
  props.orders.filter(
    (order) =>
      typeof order.lat === "number" &&
      typeof order.lng === "number" &&
      Number.isFinite(order.lat) &&
      Number.isFinite(order.lng),
  ),
);

const nextAddress = computed(() =>
  props.nextOrder
    ? withoutCountry(props.nextOrder.formattedAddress || props.nextOrder.address)
    : "",
);

const nextPhone = computed(() => props.nextOrder?.phone?.trim() || "");

const displayEtaTime = computed(
  () => liveEtaTime.value || props.nextOrder?.arrivalTime || null,
);

const displayEtaDuration = computed(
  () => liveEtaDurationText.value || props.nextOrder?.travelDurationText || null,
);

const originStyle = computed(() => {
  const rect = props.originRect;
  if (!rect) {
    return {
      top: "1rem",
      right: "1rem",
      width: "2.5rem",
      height: "2.5rem",
      borderRadius: "999px",
    };
  }
  return {
    top: `${rect.top}px`,
    left: `${rect.left}px`,
    width: `${rect.width}px`,
    height: `${rect.height}px`,
    borderRadius: "999px",
  };
});

function clearTimers() {
  if (expandTimer != null) {
    window.clearTimeout(expandTimer);
    expandTimer = null;
  }
  if (closeTimer != null) {
    window.clearTimeout(closeTimer);
    closeTimer = null;
  }
  if (routeTimer != null) {
    window.clearTimeout(routeTimer);
    routeTimer = null;
  }
}

function markerIcon(label: string, isNext: boolean): google.maps.Icon {
  const size = isNext ? 44 : 32;
  const fill = isNext ? "#ea580c" : "#1f6feb";
  const fontSize = isNext ? 16 : 13;
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 ${size} ${size}">
  <circle cx="${size / 2}" cy="${size / 2}" r="${size / 2 - 1.5}" fill="${fill}" stroke="#ffffff" stroke-width="2"/>
  <text x="50%" y="50%" dominant-baseline="central" text-anchor="middle" fill="#ffffff" font-family="Segoe UI, sans-serif" font-size="${fontSize}" font-weight="700">${label}</text>
</svg>`;

  return {
    url: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(svg)}`,
    scaledSize: new google.maps.Size(size, size),
    anchor: new google.maps.Point(size / 2, size / 2),
  };
}

function positionIcon(): google.maps.Icon {
  const size = 22;
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 ${size} ${size}">
  <circle cx="11" cy="11" r="10" fill="rgba(31,111,235,0.22)"/>
  <circle cx="11" cy="11" r="6" fill="#1f6feb" stroke="#ffffff" stroke-width="2"/>
</svg>`;
  return {
    url: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(svg)}`,
    scaledSize: new google.maps.Size(size, size),
    anchor: new google.maps.Point(size / 2, size / 2),
  };
}

function clearMarkers() {
  for (const marker of markers) {
    marker.setMap(null);
  }
  markers = [];
}

function haversineMeters(a: GeoPosition, b: GeoPosition): number {
  const toRad = (deg: number) => (deg * Math.PI) / 180;
  const earth = 6371000;
  const dLat = toRad(b.lat - a.lat);
  const dLng = toRad(b.lng - a.lng);
  const lat1 = toRad(a.lat);
  const lat2 = toRad(b.lat);
  const h =
    Math.sin(dLat / 2) ** 2 +
    Math.cos(lat1) * Math.cos(lat2) * Math.sin(dLng / 2) ** 2;
  return 2 * earth * Math.asin(Math.sqrt(h));
}

function formatClockFromNow(durationSeconds: number): string {
  const date = new Date(Date.now() + durationSeconds * 1000);
  return new Intl.DateTimeFormat(locale.value || undefined, {
    hour: "2-digit",
    minute: "2-digit",
    hour12: false,
  }).format(date);
}

function fitMap(extra?: GeoPosition | null) {
  if (!map) {
    return;
  }
  const bounds = new google.maps.LatLngBounds();
  let count = 0;
  for (const marker of markers) {
    const position = marker.getPosition();
    if (position) {
      bounds.extend(position);
      count += 1;
    }
  }
  if (extra) {
    bounds.extend(extra);
    count += 1;
  }
  if (count === 0) {
    return;
  }
  if (count === 1) {
    map.setCenter(bounds.getCenter());
    map.setZoom(15);
    return;
  }
  map.fitBounds(bounds, 56);
}

function syncMarkers() {
  if (!map) {
    return;
  }
  clearMarkers();
  const nextId = props.nextOrder?.id ?? null;

  for (const order of mappableOrders.value) {
    const isNext = nextId === order.id;
    const marker = new google.maps.Marker({
      map,
      position: { lat: order.lat as number, lng: order.lng as number },
      title: `${order.position}. ${order.clientName}`,
      icon: markerIcon(String(order.position), isNext),
      zIndex: isNext ? 1000 : order.position,
      optimized: false,
    });
    marker.addListener("click", () => {
      emit("selectOrder", order);
    });
    markers.push(marker);
  }

  fitMap(currentPosition.value);
}

function syncPositionMarker() {
  if (!map || !currentPosition.value) {
    return;
  }
  const position = currentPosition.value;
  if (!positionMarker) {
    positionMarker = new google.maps.Marker({
      map,
      position,
      title: t("routes.mapsCurrentPosition"),
      icon: positionIcon(),
      zIndex: 2000,
      optimized: false,
    });
  } else {
    positionMarker.setPosition(position);
  }
}

function routeRequestKey(origin: GeoPosition, stops: RouteOrder[]): string {
  const stopKey = stops.map((order) => `${order.id}:${order.lat},${order.lng}`).join("|");
  return `${origin.lat.toFixed(4)},${origin.lng.toFixed(4)}>${stopKey}`;
}

async function updateRoute(force = false) {
  if (!map || !directionsService || !directionsRenderer) {
    return;
  }

  const stops = pendingMappableOrders.value;
  if (stops.length === 0) {
    directionsRenderer.set("directions", null);
    liveEtaTime.value = null;
    liveEtaDurationText.value = null;
    lastRouteKey = "";
    return;
  }

  const origin = currentPosition.value ?? {
    lat: stops[0].lat as number,
    lng: stops[0].lng as number,
  };
  const hasGps = Boolean(currentPosition.value);
  const pathStops = hasGps ? stops : stops.slice(1);
  if (!hasGps && pathStops.length === 0) {
    directionsRenderer.set("directions", null);
    liveEtaTime.value = null;
    liveEtaDurationText.value = props.nextOrder?.travelDurationText ?? null;
    return;
  }

  const destination = hasGps
    ? { lat: stops[stops.length - 1].lat as number, lng: stops[stops.length - 1].lng as number }
    : {
        lat: pathStops[pathStops.length - 1].lat as number,
        lng: pathStops[pathStops.length - 1].lng as number,
      };
  const waypointStops = hasGps ? stops.slice(0, -1) : pathStops.slice(0, -1);

  const key = routeRequestKey(origin, hasGps ? stops : [stops[0], ...pathStops]);
  const now = Date.now();
  if (!force && key === lastRouteKey && now - lastRouteAt < ROUTE_MIN_INTERVAL_MS) {
    return;
  }

  lastRouteKey = key;
  lastRouteAt = now;

  try {
    const result = await directionsService.route({
      origin,
      destination,
      waypoints: waypointStops.map((order) => ({
        location: { lat: order.lat as number, lng: order.lng as number },
        stopover: true,
      })),
      travelMode: google.maps.TravelMode.DRIVING,
      drivingOptions: {
        departureTime: new Date(),
      },
    });
    directionsRenderer.setDirections(result);

    const firstLeg = result.routes[0]?.legs?.[0];
    if (hasGps && firstLeg?.duration?.value != null) {
      liveEtaTime.value = formatClockFromNow(firstLeg.duration.value);
      liveEtaDurationText.value = firstLeg.duration.text || null;
    } else if (!hasGps) {
      liveEtaTime.value = props.nextOrder?.arrivalTime ?? null;
      liveEtaDurationText.value = props.nextOrder?.travelDurationText ?? null;
    }
  } catch {
    // Keep markers/ETA fallback; polyline may be unavailable if Directions API is blocked.
    if (!liveEtaTime.value) {
      liveEtaTime.value = props.nextOrder?.arrivalTime ?? null;
    }
    if (!liveEtaDurationText.value) {
      liveEtaDurationText.value = props.nextOrder?.travelDurationText ?? null;
    }
  }
}

function scheduleRouteUpdate(force = false) {
  if (routeTimer != null) {
    window.clearTimeout(routeTimer);
  }
  routeTimer = window.setTimeout(() => {
    routeTimer = null;
    void updateRoute(force);
  }, force ? 0 : 400);
}

async function initMap() {
  loading.value = true;
  loadError.value = "";
  try {
    const { apiKey } = await fetchMapsConfigRequest();
    setOptions({ key: apiKey, v: "weekly" });
    await importLibrary("maps");
    await nextTick();
    if (!mapEl.value) {
      throw new Error("map container missing");
    }
    map = new google.maps.Map(mapEl.value, {
      clickableIcons: false,
      disableDefaultUI: true,
      zoomControl: true,
      gestureHandling: "greedy",
      mapTypeControl: false,
      streetViewControl: false,
      fullscreenControl: false,
    });
    directionsService = new google.maps.DirectionsService();
    directionsRenderer = new google.maps.DirectionsRenderer({
      map,
      suppressMarkers: true,
      preserveViewport: true,
      polylineOptions: {
        strokeColor: "#1f6feb",
        strokeOpacity: 0.9,
        strokeWeight: 5,
      },
    });
    syncMarkers();
    scheduleRouteUpdate(true);
    startGeolocation();
  } catch {
    loadError.value = t("routes.mapsLoadFailed");
  } finally {
    loading.value = false;
  }
}

function startGeolocation() {
  stopWatchPosition?.();
  let previous: GeoPosition | null = null;
  stopWatchPosition = watchPosition((position) => {
    const movedFar =
      !previous || haversineMeters(previous, position) >= ROUTE_MOVE_THRESHOLD_M;
    previous = position;
    currentPosition.value = position;
    syncPositionMarker();
    if (movedFar) {
      scheduleRouteUpdate(true);
    } else {
      scheduleRouteUpdate(false);
    }
  });
}

function requestClose() {
  if (closing.value) {
    return;
  }
  closing.value = true;
  expanded.value = false;
  clearTimers();
  closeTimer = window.setTimeout(() => {
    emit("close");
  }, 320);
}

function onNextClick() {
  if (!props.nextOrder) {
    return;
  }
  emit("selectOrder", props.nextOrder);
}

function onNextPhoneClick(event: Event) {
  event.preventDefault();
  event.stopPropagation();
  if (!nextPhone.value) {
    return;
  }
  void dialPhone(nextPhone.value);
}

onMounted(async () => {
  await nextTick();
  expandTimer = window.setTimeout(() => {
    expanded.value = true;
  }, 20);
  await initMap();
});

onBeforeUnmount(() => {
  clearTimers();
  stopWatchPosition?.();
  stopWatchPosition = null;
  clearMarkers();
  positionMarker?.setMap(null);
  positionMarker = null;
  directionsRenderer?.setMap(null);
  directionsRenderer = null;
  directionsService = null;
  map = null;
});

watch(
  () => [mappableOrders.value, props.nextOrder?.id] as const,
  () => {
    syncMarkers();
    scheduleRouteUpdate(true);
    if (!liveEtaTime.value) {
      liveEtaTime.value = props.nextOrder?.arrivalTime ?? null;
    }
    if (!liveEtaDurationText.value) {
      liveEtaDurationText.value = props.nextOrder?.travelDurationText ?? null;
    }
  },
);
</script>

<template>
  <div class="route-map-overlay" role="dialog" aria-modal="true" :aria-label="t('routes.openMaps')">
    <div
      class="route-map-overlay__shell"
      :class="{
        'route-map-overlay__shell--expanded': expanded,
        'route-map-overlay__shell--closing': closing,
      }"
      :style="expanded ? undefined : originStyle"
    >
      <button
        class="route-map-overlay__close"
        type="button"
        :aria-label="t('routes.closeMaps')"
        :title="t('routes.closeMaps')"
        @click="requestClose"
      >
        <svg viewBox="0 0 24 24" aria-hidden="true" fill="none">
          <path
            d="M6 6l12 12M18 6L6 18"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
          />
        </svg>
      </button>

      <div class="route-map-overlay__map-wrap">
        <div ref="mapEl" class="route-map-overlay__map" />
        <div v-if="loading" class="route-map-overlay__status">
          {{ t("common.loading") }}
        </div>
        <div v-else-if="loadError" class="route-map-overlay__status route-map-overlay__status--error">
          {{ loadError }}
        </div>
      </div>

      <div v-if="nextOrder" class="route-map-overlay__next">
        <p class="route-map-overlay__next-label">{{ t("routes.mapsNextDelivery") }}</p>
        <div
          class="route-map-overlay__next-card"
          role="button"
          tabindex="0"
          @click="onNextClick"
          @keydown.enter.prevent="onNextClick"
        >
          <span class="stop-card__index">{{ nextOrder.position }}</span>
          <div class="route-map-overlay__next-body">
            <span class="route-map-overlay__next-name">{{ nextOrder.clientName }}</span>
            <span v-if="nextAddress" class="route-map-overlay__next-address">{{ nextAddress }}</span>
            <a
              v-if="nextPhone"
              class="route-map-overlay__next-phone"
              :href="`tel:${nextPhone}`"
              @click="onNextPhoneClick"
            >
              <svg viewBox="0 0 24 24" aria-hidden="true" fill="none">
                <path
                  d="M6.6 10.8c1.4 2.8 3.8 5.1 6.6 6.6l2.2-2.2c.3-.3.7-.4 1.1-.2 1.2.4 2.5.6 3.8.6.6 0 1 .4 1 1V20c0 .6-.4 1-1 1C10.4 21 3 13.6 3 4c0-.6.4-1 1-1h3.5c.6 0 1 .4 1 1 0 1.3.2 2.6.6 3.8.1.4 0 .8-.3 1.1l-2.2 2.2z"
                  stroke="currentColor"
                  stroke-width="1.8"
                  stroke-linejoin="round"
                />
              </svg>
              <span>{{ nextPhone }}</span>
            </a>
            <div v-if="displayEtaTime || displayEtaDuration" class="route-map-overlay__next-eta">
              <span v-if="displayEtaTime" class="route-map-overlay__next-arrival">
                {{ t("routes.arrivalTime", { time: displayEtaTime }) }}
              </span>
              <span v-if="displayEtaDuration" class="route-map-overlay__next-duration">
                {{ displayEtaDuration }}
              </span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.route-map-overlay {
  position: fixed;
  inset: 0;
  z-index: 45;
  pointer-events: none;
}

.route-map-overlay__shell {
  position: fixed;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  background: var(--surface-solid, #fff);
  box-shadow: var(--shadow);
  border: 1px solid var(--border);
  pointer-events: auto;
  transition:
    top 0.32s cubic-bezier(0.22, 1, 0.36, 1),
    left 0.32s cubic-bezier(0.22, 1, 0.36, 1),
    right 0.32s cubic-bezier(0.22, 1, 0.36, 1),
    bottom 0.32s cubic-bezier(0.22, 1, 0.36, 1),
    width 0.32s cubic-bezier(0.22, 1, 0.36, 1),
    height 0.32s cubic-bezier(0.22, 1, 0.36, 1),
    border-radius 0.32s cubic-bezier(0.22, 1, 0.36, 1),
    opacity 0.2s ease;
}

.route-map-overlay__shell--expanded {
  top: env(safe-area-inset-top, 0px);
  left: env(safe-area-inset-left, 0px);
  right: env(safe-area-inset-right, 0px);
  bottom: env(safe-area-inset-bottom, 0px);
  width: auto;
  height: auto;
  border-radius: 0;
}

.route-map-overlay__close {
  position: absolute;
  top: max(0.75rem, env(safe-area-inset-top, 0px));
  right: max(0.75rem, env(safe-area-inset-right, 0px));
  z-index: 2;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.5rem;
  height: 2.5rem;
  border: 1px solid var(--border);
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.96);
  color: var(--ink);
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12);
  cursor: pointer;
}

.route-map-overlay__close svg {
  width: 1.15rem;
  height: 1.15rem;
}

.route-map-overlay__map-wrap {
  position: relative;
  flex: 1 1 auto;
  min-height: 0;
  background: #dbe7f5;
}

.route-map-overlay__map {
  width: 100%;
  height: 100%;
}

.route-map-overlay__status {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1.5rem;
  text-align: center;
  background: rgba(245, 247, 251, 0.88);
  color: var(--muted);
  font-weight: 600;
}

.route-map-overlay__status--error {
  color: var(--danger-text);
}

.route-map-overlay__next {
  flex: 0 0 auto;
  padding: 0.85rem 1rem calc(0.85rem + env(safe-area-inset-bottom, 0px));
  border-top: 1px solid var(--border);
  background: var(--surface-solid, #fff);
}

.route-map-overlay__next-label {
  margin: 0 0 0.45rem;
  font-size: 0.75rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--muted);
}

.route-map-overlay__next-card {
  width: 100%;
  display: flex;
  align-items: flex-start;
  gap: 0.75rem;
  padding: 0.85rem 0.9rem;
  border: 2px solid var(--accent, #1f6feb);
  border-radius: var(--radius);
  background: color-mix(in srgb, var(--accent-soft) 65%, #fff);
  text-align: left;
  cursor: pointer;
}

.route-map-overlay__next-body {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  min-width: 0;
}

.route-map-overlay__next-name {
  font-weight: 700;
  font-size: 1rem;
  color: var(--ink);
}

.route-map-overlay__next-address {
  color: var(--muted);
  font-size: 0.88rem;
  line-height: 1.35;
}

.route-map-overlay__next-phone {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  margin-top: 0.15rem;
  color: var(--accent, #1f6feb);
  font-size: 1.1rem;
  font-weight: 700;
  line-height: 1.2;
  text-decoration: none;
  width: fit-content;
}

.route-map-overlay__next-phone svg {
  width: 0.95em;
  height: 0.95em;
  flex-shrink: 0;
}

.route-map-overlay__next-phone:hover {
  text-decoration: underline;
}

.route-map-overlay__next-eta {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.35rem 0.75rem;
  margin-top: 0.25rem;
}

.route-map-overlay__next-arrival {
  color: var(--ink);
  font-size: 1.05rem;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
  line-height: 1.2;
}

.route-map-overlay__next-duration {
  color: var(--muted);
  font-size: 0.9rem;
  font-weight: 600;
}

.route-map-overlay__shell:not(.route-map-overlay__shell--expanded) .route-map-overlay__close,
.route-map-overlay__shell:not(.route-map-overlay__shell--expanded) .route-map-overlay__map-wrap,
.route-map-overlay__shell:not(.route-map-overlay__shell--expanded) .route-map-overlay__next {
  opacity: 0;
}
</style>
