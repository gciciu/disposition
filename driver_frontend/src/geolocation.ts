export type GeoPosition = {
  lat: number;
  lng: number;
};

export class GeolocationError extends Error {
  code: "unsupported" | "denied" | "unavailable" | "timeout";

  constructor(code: GeolocationError["code"], message: string) {
    super(message);
    this.name = "GeolocationError";
    this.code = code;
  }
}

function mapGeoError(error: GeolocationPositionError): GeolocationError {
  switch (error.code) {
    case error.PERMISSION_DENIED:
      return new GeolocationError("denied", "Location permission was denied");
    case error.TIMEOUT:
      return new GeolocationError("timeout", "Location request timed out");
    default:
      return new GeolocationError(
        "unavailable",
        "Could not determine current location",
      );
  }
}

export function getCurrentPosition(): Promise<GeoPosition> {
  if (typeof navigator === "undefined" || !navigator.geolocation) {
    return Promise.reject(
      new GeolocationError("unsupported", "Geolocation is not available"),
    );
  }

  return new Promise((resolve, reject) => {
    navigator.geolocation.getCurrentPosition(
      (position) => {
        resolve({
          lat: position.coords.latitude,
          lng: position.coords.longitude,
        });
      },
      (error) => {
        reject(mapGeoError(error));
      },
      {
        enableHighAccuracy: true,
        timeout: 20000,
        maximumAge: 0,
      },
    );
  });
}

/** Continuous GPS updates. Returns an unsubscribe function. */
export function watchPosition(
  onUpdate: (position: GeoPosition) => void,
  onError?: (error: GeolocationError) => void,
  options?: PositionOptions,
): () => void {
  if (typeof navigator === "undefined" || !navigator.geolocation) {
    onError?.(
      new GeolocationError("unsupported", "Geolocation is not available"),
    );
    return () => undefined;
  }

  const watchId = navigator.geolocation.watchPosition(
    (position) => {
      onUpdate({
        lat: position.coords.latitude,
        lng: position.coords.longitude,
      });
    },
    (error) => {
      onError?.(mapGeoError(error));
    },
    {
      enableHighAccuracy: true,
      timeout: 20000,
      maximumAge: 5000,
      ...options,
    },
  );

  return () => {
    navigator.geolocation.clearWatch(watchId);
  };
}
