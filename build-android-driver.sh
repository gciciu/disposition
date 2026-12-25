#!/usr/bin/env bash
# Build a signed Android APK of the driver app against the production API.
#
# Intended for a clean Ubuntu machine that already runs this project.
# Interactive dialog collects API URL, signing keystore, version and publish options.
# Stages and errors are written to build-android-driver.log in the project root
# (the log is truncated on every start).
#
# Usage:
#   bash build-android-driver.sh
#   chmod +x build-android-driver.sh && ./build-android-driver.sh
#
# Do not run the build itself as root. If started with sudo, the script
# re-executes as the project owner. sudo is used only for apt packages
# and for fixing ownership of files this build must write.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LOG_FILE="$ROOT/build-android-driver.log"
DRIVER_DIR="$ROOT/driver_frontend"
ANDROID_DIR="$DRIVER_DIR/src-tauri/gen/android"
TAURI_CONF="$DRIVER_DIR/src-tauri/tauri.conf.json"
ENV_LOCAL="$ROOT/backend/.env.local"
ENV_PROD_LOCAL="$DRIVER_DIR/.env.production.local"
KEYSTORE_PROPS="$ANDROID_DIR/keystore.properties"
DEFAULT_KEYSTORE="$DRIVER_DIR/src-tauri/android-release.jks"
APK_PUBLISH_PATH="$ROOT/backend/var/driver/driver.apk"
DIST_ANDROID_DIR="$DRIVER_DIR/dist-android"

TAURI_NDK_VERSION="29.0.13846066"
TAURI_SDK_PLATFORM="37"
TAURI_SDK_PLATFORM_PKG="platforms;android-37.0"
TAURI_BUILD_TOOLS="36.0.0"
CMDLINE_TOOLS_URL="https://dl.google.com/android/repository/commandlinetools-linux-13114758_latest.zip"
RUST_ANDROID_TARGETS=(
  aarch64-linux-android
  armv7-linux-androideabi
  i686-linux-android
  x86_64-linux-android
)

API_URL=""
MERCURE_URL=""
APP_VERSION=""
APP_VERSION_CODE=""
APP_CHANGELOG=""
FORCE_UPDATE="0"
ANDROID_HOME_DIR=""
KEYSTORE_PATH=""
KEY_ALIAS="upload"
KEYSTORE_PASSWORD=""
KEYSTORE_MODE=""
KEYSTORE_DN_CN="Delivery Driver"
KEYSTORE_DN_O="Delivery"
KEYSTORE_DN_C="DE"
PUBLISH_APK="1"
UPDATE_BACKEND_ENV="1"
INSTALL_MISSING="1"
RESTORE_WEB_SPA="0"
WROTE_ENV_PROD_LOCAL="0"
ORIGINAL_TAURI_VERSION=""
JAVA_HOME_DIR=""
NDK_HOME_DIR=""
MISSING_ITEMS=()

umask 022

# ---------------------------------------------------------------------------
# Logging
# ---------------------------------------------------------------------------

log() {
  local line
  line="$(printf '[%s] %s' "$(date '+%Y-%m-%d %H:%M:%S')" "$*")"
  printf '%s\n' "$line"
  if [[ -n "${LOG_FILE:-}" && -w "$(dirname "$LOG_FILE")" ]]; then
    printf '%s\n' "$line" >>"$LOG_FILE" || true
  fi
}

log_cmd_output() {
  # stdin → console + log
  if [[ -n "${LOG_FILE:-}" ]]; then
    tee -a "$LOG_FILE"
  else
    cat
  fi
}

die() {
  log "ERROR: $*"
  exit 1
}

on_err() {
  local rc=$?
  # Honour set +e / guarded commands: ERR still fires while errexit is off.
  case $- in
    *e*) ;;
    *) return 0 ;;
  esac
  log "ERROR: command failed with exit ${rc} at line ${BASH_LINENO[0]}: ${BASH_COMMAND}"
  exit "$rc"
}

cleanup() {
  local rc=$?
  if [[ "${WROTE_ENV_PROD_LOCAL}" -eq 1 && -f "$ENV_PROD_LOCAL" ]]; then
    rm -f "$ENV_PROD_LOCAL"
    log "Removed temporary ${ENV_PROD_LOCAL}"
  fi
  if [[ "${RESTORE_WEB_SPA}" -eq 1 && -d "$DRIVER_DIR" ]]; then
    log "Restoring driver web SPA build (same-origin production API)"
    if (cd "$DRIVER_DIR" && npm run build) >>"$LOG_FILE" 2>&1; then
      log "Driver web SPA restored"
    else
      log "WARNING: failed to restore driver web SPA — run: cd driver_frontend && npm run build"
    fi
  fi
  if [[ "$rc" -ne 0 ]]; then
    log "Build finished with errors (exit ${rc}). See ${LOG_FILE}"
  fi
}

# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------

have_cmd() { command -v "$1" >/dev/null 2>&1; }

file_owner() {
  stat -c '%U' "$1" 2>/dev/null || stat -f '%Su' "$1"
}

detect_owner() {
  local path u
  for path in "$ROOT" "$ROOT/backend" "$DRIVER_DIR" "$ROOT/.git"; do
    [[ -e "$path" ]] || continue
    u="$(file_owner "$path")"
    if [[ -n "$u" && "$u" != "root" ]]; then
      printf '%s' "$u"
      return
    fi
  done
  if [[ $EUID -ne 0 ]]; then
    id -un
    return
  fi
  printf 'root'
}

can_sudo() {
  if [[ $EUID -eq 0 ]]; then
    return 0
  fi
  sudo -n true 2>/dev/null || sudo -v
}

run_sudo() {
  if [[ $EUID -eq 0 ]]; then
    "$@"
    return
  fi
  sudo "$@"
}

run_logged() {
  log "RUN: $*"
  set +e
  "$@" 2>&1 | log_cmd_output
  local rc=${PIPESTATUS[0]}
  set -e
  if [[ "$rc" -ne 0 ]]; then
    die "Command failed (${rc}): $*"
  fi
}

trim() {
  local s="$1"
  s="${s#"${s%%[![:space:]]*}"}"
  s="${s%"${s##*[![:space:]]}"}"
  printf '%s' "$s"
}

env_get() {
  local file="$1" key="$2" line val
  [[ -f "$file" ]] || return 0
  line="$(grep -E "^${key}=" "$file" | tail -n1 || true)"
  [[ -n "$line" ]] || return 0
  val="${line#*=}"
  val="${val%$'\r'}"
  if [[ "$val" == \"*\" ]]; then
    val="${val:1:${#val}-2}"
  elif [[ "$val" == \'*\' ]]; then
    val="${val:1:${#val}-2}"
  fi
  printf '%s' "$val"
}

env_set() {
  local file="$1" key="$2" value="$3"
  local tmp
  mkdir -p "$(dirname "$file")"
  if [[ ! -f "$file" ]]; then
    touch "$file"
  fi
  if [[ ! -w "$file" ]]; then
    die "Cannot write ${file} (permission denied). Run as the project owner."
  fi
  tmp="$(mktemp)"
  if grep -qE "^${key}=" "$file"; then
    awk -v k="$key" -v v="$value" '
      BEGIN { done=0 }
      $0 ~ "^" k "=" {
        if (!done) { print k "=" v; done=1; next }
      }
      { print }
    ' "$file" >"$tmp"
  else
    cat "$file" >"$tmp"
    printf '%s=%s\n' "$key" "$value" >>"$tmp"
  fi
  cat "$tmp" >"$file"
  rm -f "$tmp"
}

json_get_version() {
  if have_cmd python3; then
    python3 -c 'import json,sys; print(json.load(open(sys.argv[1], encoding="utf-8"))["version"])' "$TAURI_CONF"
  elif have_cmd node; then
    node -e 'const fs=require("fs"); console.log(JSON.parse(fs.readFileSync(process.argv[1],"utf8")).version)' "$TAURI_CONF"
  else
    grep -oE '"version"[[:space:]]*:[[:space:]]*"[^"]+"' "$TAURI_CONF" | head -n1 | sed -E 's/.*"([^"]+)".*/\1/'
  fi
}

json_set_version() {
  local version="$1"
  local version_code="${2:-}"
  if have_cmd python3; then
    python3 - "$TAURI_CONF" "$version" "$version_code" <<'PY'
import json, sys
path, version, version_code = sys.argv[1], sys.argv[2], sys.argv[3]
with open(path, encoding="utf-8") as f:
    data = json.load(f)
data["version"] = version
if version_code:
    bundle = data.setdefault("bundle", {})
    android = bundle.setdefault("android", {})
    android["versionCode"] = int(version_code)
with open(path, "w", encoding="utf-8", newline="\n") as f:
    json.dump(data, f, indent=2)
    f.write("\n")
PY
  elif have_cmd node; then
    node -e '
      const fs = require("fs");
      const path = process.argv[1];
      const version = process.argv[2];
      const versionCode = process.argv[3];
      const data = JSON.parse(fs.readFileSync(path, "utf8"));
      data.version = version;
      if (versionCode) {
        data.bundle = data.bundle || {};
        data.bundle.android = data.bundle.android || {};
        data.bundle.android.versionCode = Number(versionCode);
      }
      fs.writeFileSync(path, JSON.stringify(data, null, 2) + "\n");
    ' "$TAURI_CONF" "$version" "$version_code"
  else
    die "Need python3 or node to update version in tauri.conf.json"
  fi
  if [[ -f "$DRIVER_DIR/src-tauri/Cargo.toml" ]]; then
    sed -i -E "0,/^version = \".*\"/s//version = \"${version}\"/" "$DRIVER_DIR/src-tauri/Cargo.toml"
  fi
  if [[ -f "$DRIVER_DIR/package.json" ]] && have_cmd python3; then
    python3 - "$DRIVER_DIR/package.json" "$version" <<'PY'
import json, sys
path, version = sys.argv[1], sys.argv[2]
with open(path, encoding="utf-8") as f:
    data = json.load(f)
data["version"] = version
with open(path, "w", encoding="utf-8", newline="\n") as f:
    json.dump(data, f, indent=2)
    f.write("\n")
PY
  fi
}

# Tauri 2: versionCode = major * 1_000_000 + minor * 1_000 + patch
compute_version_code() {
  local version="$1"
  local major minor patch
  IFS='.' read -r major minor patch <<<"${version%%[-+]*}"
  major="${major:-0}"
  minor="${minor:-0}"
  patch="${patch:-0}"
  major="${major//[^0-9]/}"
  minor="${minor//[^0-9]/}"
  patch="${patch//[^0-9]/}"
  printf '%s' "$((10#${major:-0} * 1000000 + 10#${minor:-0} * 1000 + 10#${patch:-0}))"
}

normalize_url() {
  local url
  url="$(trim "$1")"
  url="${url%/}"
  if [[ "$url" == */api ]]; then
    url="${url%/api}"
  fi
  printf '%s' "$url"
}

is_http_url() {
  [[ "$1" =~ ^https?://[^[:space:]]+$ ]]
}

url_origin() {
  local url="$1"
  printf '%s' "$url" | sed -E 's#(https?://[^/]+).*#\1#'
}

escape_prop() {
  printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/:/\\:/g' -e 's/=/\\=/g'
}

java_major() {
  local home="${1:-}"
  local ver=""
  if [[ -n "$home" && -f "$home/release" ]]; then
    ver="$(grep -E '^JAVA_VERSION=' "$home/release" | head -n1 | cut -d= -f2- | tr -d '"')"
  elif have_cmd java; then
    ver="$(java -version 2>&1 | head -n1)"
  fi
  ver="${ver#\"}"
  ver="${ver%\"}"
  # Legacy 1.8.x must be matched from the start: "21.0.13". contains "1." too.
  if [[ "$ver" =~ ^1\.([0-9]+) ]]; then
    printf '%s' "${BASH_REMATCH[1]}"
  elif [[ "$ver" =~ ^([0-9]+) ]]; then
    printf '%s' "${BASH_REMATCH[1]}"
  else
    printf '0'
  fi
}

detect_java_home() {
  local candidate major
  if [[ -n "${JAVA_HOME:-}" && -x "${JAVA_HOME}/bin/java" ]]; then
    major="$(java_major "$JAVA_HOME")"
    if [[ "$major" -ge 17 && "$major" -le 26 ]]; then
      printf '%s' "$JAVA_HOME"
      return
    fi
  fi
  for candidate in \
    /usr/lib/jvm/java-21-openjdk-amd64 \
    /usr/lib/jvm/java-21-openjdk-arm64 \
    /usr/lib/jvm/java-17-openjdk-amd64 \
    /usr/lib/jvm/java-17-openjdk-arm64 \
    /usr/lib/jvm/java-21-openjdk \
    /usr/lib/jvm/java-17-openjdk
  do
    if [[ -x "$candidate/bin/java" ]]; then
      printf '%s' "$candidate"
      return
    fi
  done
  if have_cmd java; then
    candidate="$(dirname "$(dirname "$(readlink -f "$(command -v java)")")")"
    if [[ -x "$candidate/bin/javac" ]]; then
      printf '%s' "$candidate"
      return
    fi
  fi
  local jvm
  for jvm in /usr/lib/jvm/*; do
    [[ -x "$jvm/bin/javac" ]] || continue
    major="$(java_major "$jvm")"
    if [[ "$major" -ge 17 && "$major" -le 26 ]]; then
      printf '%s' "$jvm"
      return
    fi
  done
}

find_sdkmanager() {
  local home="$1"
  local p
  for p in \
    "$home/cmdline-tools/latest/bin/sdkmanager" \
    "$home/cmdline-tools/bin/sdkmanager"
  do
    if [[ -x "$p" ]]; then
      printf '%s' "$p"
      return
    fi
  done
}

detect_android_home() {
  local candidate
  for candidate in \
    "${ANDROID_HOME:-}" \
    "${ANDROID_SDK_ROOT:-}" \
    "$HOME/Android/Sdk" \
    "$HOME/Android/sdk"
  do
    [[ -n "$candidate" && -d "$candidate" ]] || continue
    printf '%s' "$candidate"
    return
  done
  printf '%s' "$HOME/Android/Sdk"
}

android_platform_dir() {
  local sdk="$1"
  local candidate
  for candidate in \
    "$sdk/platforms/android-${TAURI_SDK_PLATFORM}" \
    "$sdk/platforms/android-${TAURI_SDK_PLATFORM}.0"
  do
    if [[ -d "$candidate" ]]; then
      printf '%s' "$candidate"
      return
    fi
  done
}

detect_ndk_home() {
  local sdk="$1"
  if [[ -n "${NDK_HOME:-}" && -d "$NDK_HOME" ]]; then
    printf '%s' "$NDK_HOME"
    return
  fi
  if [[ -d "$sdk/ndk/$TAURI_NDK_VERSION" ]]; then
    printf '%s' "$sdk/ndk/$TAURI_NDK_VERSION"
    return
  fi
  local latest=""
  if [[ -d "$sdk/ndk" ]]; then
    latest="$(find "$sdk/ndk" -mindepth 1 -maxdepth 1 -type d | sort | tail -n1 || true)"
  fi
  printf '%s' "$latest"
}

ensure_writable_dir() {
  local dir="$1"
  mkdir -p "$dir"
  if [[ -w "$dir" ]]; then
    return 0
  fi
  log "Directory not writable: $dir — fixing ownership"
  can_sudo || die "Need sudo to fix permissions on $dir"
  run_sudo chown -R "$(id -un):$(id -gn)" "$dir"
  [[ -w "$dir" ]] || die "Still cannot write $dir"
}

ensure_executable() {
  local path="$1"
  [[ -e "$path" ]] || return 0
  if [[ ! -x "$path" ]]; then
    log "Adding execute permission: $path"
    chmod +x "$path" || {
      can_sudo || die "Cannot chmod +x $path"
      run_sudo chmod +x "$path"
    }
  fi
}

# ---------------------------------------------------------------------------
# Dialog
# ---------------------------------------------------------------------------

require_tty() {
  if [[ ! -t 0 || ! -t 1 ]]; then
    die "Interactive dialog requires a terminal (TTY). Run the script from an SSH/console session."
  fi
}

ask() {
  local var="$1" prompt="$2" default="${3:-}"
  local value=""
  if [[ -n "$default" ]]; then
    read -r -p "$prompt [$default]: " value || true
    value="$(trim "${value:-$default}")"
  else
    while true; do
      read -r -p "$prompt: " value || true
      value="$(trim "$value")"
      [[ -n "$value" ]] && break
      echo "Value is required."
    done
  fi
  printf -v "$var" '%s' "$value"
}

ask_secret() {
  local var="$1" prompt="$2"
  local value=""
  while true; do
    read -r -s -p "$prompt: " value || true
    echo
    if [[ -n "$value" ]]; then
      printf -v "$var" '%s' "$value"
      return
    fi
    echo "Password is required."
  done
}

ask_secret_confirm() {
  local var="$1" prompt="$2"
  local first="" second=""
  while true; do
    read -r -s -p "$prompt: " first || true
    echo
    read -r -s -p "Repeat password: " second || true
    echo
    if [[ -z "$first" ]]; then
      echo "Password is required."
      continue
    fi
    if [[ "$first" == "$second" ]]; then
      printf -v "$var" '%s' "$first"
      return
    fi
    echo "Passwords do not match, try again."
  done
}

confirm() {
  local var="$1" prompt="$2" default="${3:-y}"
  local reply=""
  if [[ "$default" == "y" ]]; then
    read -r -p "$prompt [Y/n]: " reply || true
    reply="${reply:-y}"
  else
    read -r -p "$prompt [y/N]: " reply || true
    reply="${reply:-n}"
  fi
  case "$reply" in
    y|Y|yes|YES|д|Д|да|Да) printf -v "$var" '%s' "1" ;;
    *) printf -v "$var" '%s' "0" ;;
  esac
}

collect_dialog() {
  local default_api="" default_mercure="" default_version="" default_code=""
  local driver_host admin_host mercure_public
  local yn=""

  require_tty

  driver_host="$(env_get "$ENV_LOCAL" DRIVER_HOST)"
  admin_host="$(env_get "$ENV_LOCAL" ADMIN_HOST)"
  mercure_public="$(env_get "$ENV_LOCAL" MERCURE_PUBLIC_URL)"

  if [[ -n "$driver_host" && "$driver_host" != "localhost" && "$driver_host" != "driver.localhost" ]]; then
    default_api="https://${driver_host}"
  elif [[ -n "$admin_host" && "$admin_host" != "localhost" ]]; then
    default_api="https://${admin_host}"
  fi
  if [[ -n "$mercure_public" && "$mercure_public" != *localhost* ]]; then
    default_mercure="$mercure_public"
  elif [[ -n "$default_api" ]]; then
    default_mercure="$(url_origin "$default_api")/.well-known/mercure"
  fi

  default_version="$(json_get_version)"
  ORIGINAL_TAURI_VERSION="$default_version"
  default_code="$(compute_version_code "$default_version")"

  echo
  echo "============================================================"
  echo "  Delivery Driver — Android production build"
  echo "  Project: $ROOT"
  echo "  Log:     $LOG_FILE"
  echo "============================================================"
  echo "The APK is a native app, so it must call the production API"
  echo "by absolute URL (same-origin /api works only for the website)."
  echo

  while true; do
    ask API_URL "Production API base URL (https://host, without /api)" "$default_api"
    API_URL="$(normalize_url "$API_URL")"
    if is_http_url "$API_URL"; then
      break
    fi
    echo "Enter a full URL, e.g. https://driver.example.com"
  done

  if [[ "$API_URL" == http://* ]]; then
    echo "WARNING: release APK blocks cleartext HTTP. Prefer HTTPS."
    confirm yn "Continue with HTTP anyway?" "n"
    [[ "$yn" -eq 1 ]] || die "Aborted: production API must use HTTPS"
  fi

  if [[ -z "$default_mercure" ]]; then
    default_mercure="$(url_origin "$API_URL")/.well-known/mercure"
  fi
  while true; do
    ask MERCURE_URL "Production Mercure URL" "$default_mercure"
    MERCURE_URL="$(normalize_url "$MERCURE_URL")"
    if is_http_url "$MERCURE_URL"; then
      break
    fi
    echo "Enter a full Mercure URL, e.g. https://delivery.example.com/.well-known/mercure"
  done

  ask APP_VERSION "App version name (tauri.conf.json)" "$default_version"
  default_code="$(compute_version_code "$APP_VERSION")"
  ask APP_VERSION_CODE "Android versionCode" "$default_code"
  ask APP_CHANGELOG "Changelog for in-app update (optional)" "$(env_get "$ENV_LOCAL" DRIVER_APP_CHANGELOG)"
  confirm FORCE_UPDATE "Force drivers to install this update?" "n"

  echo
  echo "--- Signing keystore ---"
  echo "Every release must be signed with the SAME keystore, or Android"
  echo "will refuse the in-place self-update."
  if [[ -f "$DEFAULT_KEYSTORE" ]]; then
    KEYSTORE_PATH="$DEFAULT_KEYSTORE"
    echo "Found existing keystore: $KEYSTORE_PATH"
    confirm yn "Use this keystore?" "y"
    if [[ "$yn" -eq 1 ]]; then
      KEYSTORE_MODE="existing"
    else
      KEYSTORE_MODE=""
    fi
  fi
  if [[ -z "$KEYSTORE_MODE" ]]; then
    echo "1) Use an existing keystore file"
    echo "2) Create a new keystore"
    local choice=""
    ask choice "Choice" "2"
    if [[ "$choice" == "1" ]]; then
      KEYSTORE_MODE="existing"
      ask KEYSTORE_PATH "Path to existing .jks / .keystore" "$DEFAULT_KEYSTORE"
    else
      KEYSTORE_MODE="create"
      ask KEYSTORE_PATH "Where to save the new keystore" "$DEFAULT_KEYSTORE"
    fi
  fi
  ask KEY_ALIAS "Key alias" "$KEY_ALIAS"
  if [[ "$KEYSTORE_MODE" == "create" ]]; then
    ask KEYSTORE_DN_CN "Certificate CN" "$KEYSTORE_DN_CN"
    ask KEYSTORE_DN_O "Certificate O" "$KEYSTORE_DN_O"
    ask KEYSTORE_DN_C "Certificate C (2 letters)" "$KEYSTORE_DN_C"
    echo "Gradle signing in this project uses one password for store and key."
    ask_secret_confirm KEYSTORE_PASSWORD "New keystore password"
  else
    [[ -f "$KEYSTORE_PATH" ]] || die "Keystore not found: $KEYSTORE_PATH"
    ask_secret KEYSTORE_PASSWORD "Keystore password"
  fi

  echo
  echo "--- Publish ---"
  confirm PUBLISH_APK "Copy signed APK to backend/var/driver/driver.apk?" "y"
  if [[ "$PUBLISH_APK" -eq 1 ]]; then
    confirm UPDATE_BACKEND_ENV "Update DRIVER_APP_* in backend/.env.local and clear Symfony cache?" "y"
  else
    UPDATE_BACKEND_ENV="0"
  fi

  ANDROID_HOME_DIR="$(detect_android_home)"
  ask ANDROID_HOME_DIR "Android SDK directory" "$ANDROID_HOME_DIR"

  echo
  echo "--- Summary ---"
  echo "  API URL:        $API_URL"
  echo "  Mercure URL:    $MERCURE_URL"
  echo "  Version:        $APP_VERSION  (versionCode $APP_VERSION_CODE)"
  echo "  Changelog:      ${APP_CHANGELOG:-<empty>}"
  echo "  Force update:   $FORCE_UPDATE"
  echo "  Keystore:       $KEYSTORE_PATH  ($KEYSTORE_MODE, alias $KEY_ALIAS)"
  echo "  Publish APK:    $PUBLISH_APK"
  echo "  Update backend: $UPDATE_BACKEND_ENV"
  echo "  ANDROID_HOME:   $ANDROID_HOME_DIR"
  echo
  confirm yn "Start dependency check and build?" "y"
  [[ "$yn" -eq 1 ]] || die "Aborted by user"

  log "Dialog completed"
  log "API_URL=$API_URL"
  log "MERCURE_URL=$MERCURE_URL"
  log "APP_VERSION=$APP_VERSION versionCode=$APP_VERSION_CODE"
  log "KEYSTORE_PATH=$KEYSTORE_PATH mode=$KEYSTORE_MODE alias=$KEY_ALIAS"
  log "PUBLISH_APK=$PUBLISH_APK UPDATE_BACKEND_ENV=$UPDATE_BACKEND_ENV"
  log "ANDROID_HOME=$ANDROID_HOME_DIR"
}

# ---------------------------------------------------------------------------
# Permissions / environment
# ---------------------------------------------------------------------------

prepare_runtime() {
  log "=== Prepare runtime and permissions ==="

  if [[ "$(uname -s)" != "Linux" ]]; then
    die "This script is for Ubuntu/Linux"
  fi
  if [[ -f /etc/os-release ]]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    log "OS: ${PRETTY_NAME:-unknown}"
  fi

  [[ -f "$DRIVER_DIR/package.json" ]] || die "driver_frontend/package.json not found — run from the project root"
  [[ -f "$TAURI_CONF" ]] || die "Missing $TAURI_CONF"
  [[ -f "$ROOT/backend/bin/console" ]] || die "backend/bin/console not found"

  if [[ ! -w "$ROOT" ]]; then
    die "Project root is not writable by $(id -un): $ROOT"
  fi

  # Log already truncated at start; ensure we can keep writing it.
  touch "$LOG_FILE"
  chmod 640 "$LOG_FILE" || true

  ensure_writable_dir "$DRIVER_DIR"
  ensure_writable_dir "$DRIVER_DIR/src-tauri"
  mkdir -p "$DIST_ANDROID_DIR"
  ensure_writable_dir "$DIST_ANDROID_DIR"

  if [[ -d "$DRIVER_DIR/node_modules" && ! -w "$DRIVER_DIR/node_modules" ]]; then
    log "node_modules is not writable — fixing ownership"
    can_sudo || die "Need sudo to fix driver_frontend/node_modules"
    run_sudo chown -R "$(id -un):$(id -gn)" "$DRIVER_DIR/node_modules"
  fi
  if [[ -d "$DRIVER_DIR/src-tauri/target" && ! -w "$DRIVER_DIR/src-tauri/target" ]]; then
    can_sudo || die "Need sudo to fix src-tauri/target"
    run_sudo chown -R "$(id -un):$(id -gn)" "$DRIVER_DIR/src-tauri/target"
  fi
  if [[ -d "$ANDROID_DIR" && ! -w "$ANDROID_DIR" ]]; then
    can_sudo || die "Need sudo to fix gen/android"
    run_sudo chown -R "$(id -un):$(id -gn)" "$ANDROID_DIR"
  fi

  ensure_executable "$ROOT/build-android-driver.sh"
  ensure_executable "$ANDROID_DIR/gradlew"

  if [[ ! -x "$HOME/.cargo/bin/rustc" && -d "$HOME/.cargo/bin" ]]; then
    export PATH="$HOME/.cargo/bin:$PATH"
  elif [[ -d "$HOME/.cargo/bin" ]]; then
    export PATH="$HOME/.cargo/bin:$PATH"
  fi
}

# ---------------------------------------------------------------------------
# Dependency check / install
# ---------------------------------------------------------------------------

add_missing() {
  MISSING_ITEMS+=("$1")
  log "MISSING: $1"
}

check_dependencies() {
  log "=== Check build dependencies ==="
  MISSING_ITEMS=()

  local pkg
  for pkg in curl unzip zip tar git file python3; do
    if have_cmd "$pkg"; then
      log "OK command: $pkg"
    else
      add_missing "command:$pkg"
    fi
  done

  if have_cmd gcc && have_cmd make; then
    log "OK build-essential (gcc/make)"
  else
    add_missing "apt:build-essential"
  fi
  if have_cmd pkg-config; then
    log "OK pkg-config"
  else
    add_missing "apt:pkg-config"
  fi
  if [[ -f /usr/include/openssl/ssl.h ]] || pkg-config --exists openssl 2>/dev/null; then
    log "OK libssl headers"
  else
    add_missing "apt:libssl-dev"
  fi

  JAVA_HOME_DIR="$(detect_java_home || true)"
  if [[ -n "$JAVA_HOME_DIR" ]]; then
    local jmajor
    jmajor="$(java_major "$JAVA_HOME_DIR")"
    if [[ "$jmajor" -ge 17 && "$jmajor" -le 26 && -x "$JAVA_HOME_DIR/bin/javac" ]]; then
      log "OK JDK $jmajor at $JAVA_HOME_DIR"
    else
      add_missing "jdk:17+"
      log "Found Java at $JAVA_HOME_DIR but need JDK 17–26 with javac (got major=$jmajor)"
    fi
  else
    add_missing "jdk:17+"
  fi

  if have_cmd node && have_cmd npm; then
    local node_major
    node_major="$(node -v | sed 's/^v//; s/\..*$//')"
    if [[ "$node_major" -ge 20 ]]; then
      log "OK Node $(node -v) / npm $(npm -v)"
    else
      add_missing "node:20+"
      log "Node $(node -v) is too old (need 20+)"
    fi
  else
    add_missing "node:20+"
  fi

  if have_cmd rustup && have_cmd rustc && have_cmd cargo; then
    log "OK Rust $(rustc --version)"
    local t
    for t in "${RUST_ANDROID_TARGETS[@]}"; do
      if rustup target list --installed | grep -qx "$t"; then
        log "OK rust target $t"
      else
        add_missing "rust-target:$t"
      fi
    done
  else
    add_missing "rustup"
  fi

  if [[ -d "$ANDROID_HOME_DIR" ]]; then
    log "Android SDK dir exists: $ANDROID_HOME_DIR"
  else
    add_missing "android-sdk"
  fi
  if [[ -n "$(find_sdkmanager "$ANDROID_HOME_DIR" || true)" ]]; then
    log "OK sdkmanager"
  else
    add_missing "android-cmdline-tools"
  fi
  if [[ -n "$(android_platform_dir "$ANDROID_HOME_DIR")" ]]; then
    log "OK Android platform ${TAURI_SDK_PLATFORM} ($(android_platform_dir "$ANDROID_HOME_DIR"))"
  else
    add_missing "android-platform:${TAURI_SDK_PLATFORM}"
  fi
  if [[ -d "$ANDROID_HOME_DIR/build-tools" ]] && find "$ANDROID_HOME_DIR/build-tools" -mindepth 1 -maxdepth 1 -type d | grep -q .; then
    log "OK Android build-tools"
  else
    add_missing "android-build-tools"
  fi
  if [[ -x "$ANDROID_HOME_DIR/platform-tools/adb" ]] || [[ -d "$ANDROID_HOME_DIR/platform-tools" ]]; then
    log "OK platform-tools"
  else
    add_missing "android-platform-tools"
  fi
  NDK_HOME_DIR="$(detect_ndk_home "$ANDROID_HOME_DIR")"
  if [[ -n "$NDK_HOME_DIR" && -d "$NDK_HOME_DIR" ]]; then
    log "OK NDK at $NDK_HOME_DIR"
    if [[ "$NDK_HOME_DIR" != *"$TAURI_NDK_VERSION"* ]]; then
      log "WARNING: Tauri prefers NDK ${TAURI_NDK_VERSION}; found $NDK_HOME_DIR"
    fi
  else
    add_missing "android-ndk:${TAURI_NDK_VERSION}"
  fi

  if [[ ${#MISSING_ITEMS[@]} -eq 0 ]]; then
    log "All required build dependencies are installed"
    return 0
  fi

  echo
  echo "Missing dependencies:"
  local item
  for item in "${MISSING_ITEMS[@]}"; do
    echo "  - $item"
  done
  echo
  confirm INSTALL_MISSING "Install missing dependencies now? (sudo/apt + downloads)" "y"
  if [[ "$INSTALL_MISSING" -ne 1 ]]; then
    die "Cannot build until dependencies are installed"
  fi
}

install_apt_packages() {
  local packages=("$@")
  [[ ${#packages[@]} -gt 0 ]] || return 0
  can_sudo || die "sudo is required to install packages: ${packages[*]}"
  log "Installing apt packages: ${packages[*]}"
  run_sudo env DEBIAN_FRONTEND=noninteractive apt-get update -y
  run_logged run_sudo env DEBIAN_FRONTEND=noninteractive apt-get install -y "${packages[@]}"
}

install_node() {
  log "Installing Node.js 22.x"
  can_sudo || die "sudo is required to install Node.js"
  curl -fsSL https://deb.nodesource.com/setup_22.x | run_sudo bash -
  install_apt_packages nodejs
}

install_rust() {
  log "Installing Rust via rustup (user-local, not root)"
  curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh -s -- -y --default-toolchain stable
  # shellcheck disable=SC1091
  source "$HOME/.cargo/env"
  export PATH="$HOME/.cargo/bin:$PATH"
}

install_android_sdk() {
  log "Installing Android SDK command-line tools into $ANDROID_HOME_DIR"
  mkdir -p "$ANDROID_HOME_DIR"
  [[ -w "$ANDROID_HOME_DIR" ]] || {
    can_sudo || die "Need write access to $ANDROID_HOME_DIR"
    run_sudo chown -R "$(id -un):$(id -gn)" "$ANDROID_HOME_DIR"
  }

  local tmp zip
  tmp="$(mktemp -d)"
  zip="$tmp/cmdline-tools.zip"
  run_logged curl -fL --retry 3 -o "$zip" "$CMDLINE_TOOLS_URL"
  run_logged unzip -q "$zip" -d "$tmp"
  mkdir -p "$ANDROID_HOME_DIR/cmdline-tools"
  rm -rf "$ANDROID_HOME_DIR/cmdline-tools/latest"
  mv "$tmp/cmdline-tools" "$ANDROID_HOME_DIR/cmdline-tools/latest"
  # Tauri CLI looks for cmdline-tools/bin/sdkmanager
  mkdir -p "$ANDROID_HOME_DIR/cmdline-tools/bin"
  ln -sfn ../latest/bin/sdkmanager "$ANDROID_HOME_DIR/cmdline-tools/bin/sdkmanager"
  ln -sfn ../latest/bin/avdmanager "$ANDROID_HOME_DIR/cmdline-tools/bin/avdmanager" || true
  chmod +x "$ANDROID_HOME_DIR/cmdline-tools/latest/bin/"* || true
  rm -rf "$tmp"
}

accept_android_licenses() {
  local sdkmanager="$1"
  local rc=0
  log "Accepting Android SDK licenses"
  # `yes` gets SIGPIPE when sdkmanager closes stdin; with pipefail that is exit 141
  # even after licenses were accepted. Judge sdkmanager itself (PIPESTATUS[1]).
  set +e
  trap - ERR
  yes | "$sdkmanager" --sdk_root="$ANDROID_HOME_DIR" --licenses >/dev/null
  rc=${PIPESTATUS[1]}
  trap on_err ERR
  set -e
  if [[ "$rc" -ne 0 ]]; then
    die "Failed to accept Android SDK licenses (sdkmanager exit ${rc})"
  fi
}

sdk_install() {
  local sdkmanager
  sdkmanager="$(find_sdkmanager "$ANDROID_HOME_DIR")"
  [[ -n "$sdkmanager" ]] || die "sdkmanager not found under $ANDROID_HOME_DIR"
  export JAVA_HOME="$JAVA_HOME_DIR"
  export PATH="$JAVA_HOME/bin:$PATH"
  accept_android_licenses "$sdkmanager"
  log "sdkmanager install: $*"
  run_logged "$sdkmanager" --sdk_root="$ANDROID_HOME_DIR" --install "$@"
}

install_missing_dependencies() {
  log "=== Install missing dependencies ==="
  local apt_needed=()
  local item

  for item in "${MISSING_ITEMS[@]}"; do
    case "$item" in
      command:curl) apt_needed+=(curl) ;;
      command:unzip) apt_needed+=(unzip) ;;
      command:zip) apt_needed+=(zip) ;;
      command:tar) apt_needed+=(tar) ;;
      command:git) apt_needed+=(git) ;;
      command:file) apt_needed+=(file) ;;
      command:python3) apt_needed+=(python3) ;;
      apt:build-essential) apt_needed+=(build-essential) ;;
      apt:pkg-config) apt_needed+=(pkg-config) ;;
      apt:libssl-dev) apt_needed+=(libssl-dev) ;;
    esac
  done
  apt_needed+=(ca-certificates)
  if [[ ${#apt_needed[@]} -gt 0 ]]; then
    install_apt_packages "${apt_needed[@]}"
  fi

  JAVA_HOME_DIR="$(detect_java_home || true)"
  if [[ -z "$JAVA_HOME_DIR" ]] || [[ "$(java_major "$JAVA_HOME_DIR")" -lt 17 ]] || [[ ! -x "${JAVA_HOME_DIR}/bin/javac" ]]; then
    if apt-cache show openjdk-21-jdk-headless >/dev/null 2>&1; then
      install_apt_packages openjdk-21-jdk-headless
    else
      install_apt_packages openjdk-17-jdk-headless
    fi
    JAVA_HOME_DIR="$(detect_java_home || true)"
    [[ -n "$JAVA_HOME_DIR" ]] || die "JDK installation failed"
  fi

  if ! have_cmd node || ! have_cmd npm || [[ "$(node -v | sed 's/^v//; s/\..*$//')" -lt 20 ]]; then
    install_node
  fi

  if ! have_cmd rustup; then
    install_apt_packages build-essential pkg-config libssl-dev
    install_rust
  fi
  # shellcheck disable=SC1091
  [[ -f "$HOME/.cargo/env" ]] && source "$HOME/.cargo/env"
  export PATH="$HOME/.cargo/bin:$PATH"
  run_logged rustup target add "${RUST_ANDROID_TARGETS[@]}"

  if [[ ! -d "$ANDROID_HOME_DIR" ]] || [[ -z "$(find_sdkmanager "$ANDROID_HOME_DIR" || true)" ]]; then
    have_cmd unzip || install_apt_packages unzip
    install_android_sdk
  fi

  local sdk_pkgs=()
  [[ -d "$ANDROID_HOME_DIR/platform-tools" ]] || sdk_pkgs+=("platform-tools")
  [[ -n "$(android_platform_dir "$ANDROID_HOME_DIR")" ]] || sdk_pkgs+=("$TAURI_SDK_PLATFORM_PKG")
  if ! { [[ -d "$ANDROID_HOME_DIR/build-tools" ]] && find "$ANDROID_HOME_DIR/build-tools" -mindepth 1 -maxdepth 1 -type d | grep -q .; }; then
    sdk_pkgs+=("build-tools;${TAURI_BUILD_TOOLS}")
  fi
  if [[ ! -d "$ANDROID_HOME_DIR/ndk/$TAURI_NDK_VERSION" ]]; then
    sdk_pkgs+=("ndk;${TAURI_NDK_VERSION}")
  fi
  if [[ ${#sdk_pkgs[@]} -gt 0 ]]; then
    JAVA_HOME_DIR="$(detect_java_home)"
    sdk_install "${sdk_pkgs[@]}"
  else
    JAVA_HOME_DIR="$(detect_java_home)"
    export JAVA_HOME="$JAVA_HOME_DIR"
    accept_android_licenses "$(find_sdkmanager "$ANDROID_HOME_DIR")"
  fi

  log "Re-checking dependencies after install"
  check_dependencies_strict
}

check_dependencies_strict() {
  MISSING_ITEMS=()
  have_cmd curl || add_missing "command:curl"
  have_cmd unzip || add_missing "command:unzip"
  JAVA_HOME_DIR="$(detect_java_home || true)"
  [[ -n "$JAVA_HOME_DIR" && -x "$JAVA_HOME_DIR/bin/javac" ]] || add_missing "jdk:17+"
  have_cmd node && have_cmd npm || add_missing "node:20+"
  have_cmd rustup && have_cmd cargo || add_missing "rustup"
  local t
  if have_cmd rustup; then
    for t in "${RUST_ANDROID_TARGETS[@]}"; do
      rustup target list --installed | grep -qx "$t" || add_missing "rust-target:$t"
    done
  fi
  [[ -n "$(find_sdkmanager "$ANDROID_HOME_DIR" || true)" ]] || add_missing "android-cmdline-tools"
  [[ -n "$(android_platform_dir "$ANDROID_HOME_DIR")" ]] || add_missing "android-platform:${TAURI_SDK_PLATFORM}"
  NDK_HOME_DIR="$(detect_ndk_home "$ANDROID_HOME_DIR")"
  [[ -n "$NDK_HOME_DIR" && -d "$NDK_HOME_DIR" ]] || add_missing "android-ndk"
  if [[ ${#MISSING_ITEMS[@]} -gt 0 ]]; then
    printf 'Still missing:\n'
    printf '  - %s\n' "${MISSING_ITEMS[@]}"
    die "Dependencies are still missing after install"
  fi
  log "Dependency re-check passed"
}

export_build_env() {
  log "=== Export build environment ==="
  JAVA_HOME_DIR="$(detect_java_home)"
  NDK_HOME_DIR="$(detect_ndk_home "$ANDROID_HOME_DIR")"
  [[ -n "$JAVA_HOME_DIR" ]] || die "JAVA_HOME could not be resolved"
  [[ -d "$ANDROID_HOME_DIR" ]] || die "ANDROID_HOME does not exist: $ANDROID_HOME_DIR"
  [[ -n "$NDK_HOME_DIR" && -d "$NDK_HOME_DIR" ]] || die "NDK_HOME could not be resolved"

  export JAVA_HOME="$JAVA_HOME_DIR"
  export ANDROID_HOME="$ANDROID_HOME_DIR"
  export ANDROID_SDK_ROOT="$ANDROID_HOME_DIR"
  export NDK_HOME="$NDK_HOME_DIR"
  export ANDROID_NDK_HOME="$NDK_HOME_DIR"
  export PATH="$JAVA_HOME/bin:$HOME/.cargo/bin:$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/cmdline-tools/bin:$ANDROID_HOME/platform-tools:$PATH"
  export CI=1

  log "JAVA_HOME=$JAVA_HOME"
  log "ANDROID_HOME=$ANDROID_HOME"
  log "NDK_HOME=$NDK_HOME"
  java -version 2>&1 | log_cmd_output
  rustc --version | log_cmd_output
  node -v | log_cmd_output

  mkdir -p "$ANDROID_DIR"
  printf 'sdk.dir=%s\n' "$ANDROID_HOME" >"$ANDROID_DIR/local.properties"
  chmod 644 "$ANDROID_DIR/local.properties"
}

# ---------------------------------------------------------------------------
# Android project / signing
# ---------------------------------------------------------------------------

ensure_android_project() {
  log "=== Ensure Android project ==="
  cd "$DRIVER_DIR"
  if [[ ! -d node_modules ]]; then
    run_logged npm install --no-fund --no-audit
  elif [[ ! -x node_modules/.bin/tauri ]]; then
    run_logged npm install --no-fund --no-audit
  else
    log "node_modules already present"
  fi

  if [[ ! -f "$ANDROID_DIR/app/build.gradle.kts" ]]; then
    log "Android project not generated yet — running tauri android init"
    run_logged npm run tauri -- android init --ci
  else
    log "Android project already present"
  fi

  ensure_executable "$ANDROID_DIR/gradlew"
  apply_android_customizations
}

apply_android_customizations() {
  log "Applying driver Android customizations if missing"

  local manifest="$ANDROID_DIR/app/src/main/AndroidManifest.xml"
  local activity="$ANDROID_DIR/app/src/main/java/com/delivery/driver/MainActivity.kt"
  local gradle="$ANDROID_DIR/app/build.gradle.kts"

  if [[ -f "$manifest" ]] && ! grep -q 'android.permission.CAMERA' "$manifest"; then
    log "Writing AndroidManifest.xml with camera/location permissions"
    cat >"$manifest" <<'EOF'
<?xml version="1.0" encoding="utf-8"?>
<manifest xmlns:android="http://schemas.android.com/apk/res/android">
    <uses-permission android:name="android.permission.INTERNET" />
    <uses-permission android:name="android.permission.CAMERA" />
    <uses-permission android:name="android.permission.ACCESS_COARSE_LOCATION" />
    <uses-permission android:name="android.permission.ACCESS_FINE_LOCATION" />
    <uses-feature android:name="android.hardware.camera" android:required="false" />
    <uses-feature android:name="android.hardware.telephony" android:required="false" />
    <uses-feature android:name="android.hardware.location.gps" android:required="false" />

    <uses-feature android:name="android.software.leanback" android:required="false" />

    <queries>
        <intent>
            <action android:name="android.intent.action.DIAL" />
            <data android:scheme="tel" />
        </intent>
        <intent>
            <action android:name="android.intent.action.VIEW" />
            <data android:scheme="tel" />
        </intent>
    </queries>

    <application
        android:icon="@mipmap/ic_launcher"
        android:label="@string/app_name"
        android:theme="@style/Theme.driver_frontend"
        android:usesCleartextTraffic="${usesCleartextTraffic}">
        <activity
            android:configChanges="orientation|keyboardHidden|keyboard|screenSize|locale|smallestScreenSize|screenLayout|uiMode"
            android:launchMode="singleTask"
            android:label="@string/main_activity_title"
            android:name=".MainActivity"
            android:exported="true">
            <intent-filter>
                <action android:name="android.intent.action.MAIN" />
                <category android:name="android.intent.category.LAUNCHER" />
                <category android:name="android.intent.category.LEANBACK_LAUNCHER" />
            </intent-filter>
        </activity>

        <provider
          android:name="androidx.core.content.FileProvider"
          android:authorities="${applicationId}.fileprovider"
          android:exported="false"
          android:grantUriPermissions="true">
          <meta-data
            android:name="android.support.FILE_PROVIDER_PATHS"
            android:resource="@xml/file_paths" />
        </provider>
    </application>
</manifest>
EOF
  fi

  if [[ -f "$activity" ]] && ! grep -q 'applySystemBarAppearance' "$activity"; then
    log "Writing MainActivity.kt with system bar insets"
    cat >"$activity" <<'EOF'
package com.delivery.driver

import android.content.res.Configuration
import android.os.Bundle
import android.view.View
import androidx.activity.enableEdgeToEdge
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat

class MainActivity : TauriActivity() {
  override fun onCreate(savedInstanceState: Bundle?) {
    enableEdgeToEdge()
    super.onCreate(savedInstanceState)
    applySystemBarAppearance(resources.configuration)

    val content = findViewById<View>(android.R.id.content)
    ViewCompat.setOnApplyWindowInsetsListener(content) { view, windowInsets ->
      val insets = windowInsets.getInsets(
        WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout()
      )
      view.setPadding(insets.left, insets.top, insets.right, insets.bottom)
      WindowInsetsCompat.CONSUMED
    }
    ViewCompat.requestApplyInsets(content)
  }

  override fun onConfigurationChanged(newConfig: Configuration) {
    super.onConfigurationChanged(newConfig)
    applySystemBarAppearance(newConfig)
  }

  private fun applySystemBarAppearance(config: Configuration) {
    val nightMode =
      (config.uiMode and Configuration.UI_MODE_NIGHT_MASK) == Configuration.UI_MODE_NIGHT_YES
    val controller = WindowCompat.getInsetsController(window, window.decorView)
    controller.isAppearanceLightStatusBars = !nightMode
    controller.isAppearanceLightNavigationBars = !nightMode
  }
}
EOF
  fi

  if [[ -f "$gradle" ]] && ! grep -q 'signingConfigs' "$gradle"; then
    log "Injecting release signingConfigs into app/build.gradle.kts"
    python3 - "$gradle" <<'PY'
from pathlib import Path
import sys
path = Path(sys.argv[1])
text = path.read_text(encoding="utf-8")
if "signingConfigs" in text:
    raise SystemExit(0)
if "import java.util.Properties" not in text:
    text = "import java.io.FileInputStream\nimport java.util.Properties\n" + text
signing = '''
    signingConfigs {
        create("release") {
            val keystorePropertiesFile = rootProject.file("keystore.properties")
            val keystoreProperties = Properties()
            if (keystorePropertiesFile.exists()) {
                keystoreProperties.load(FileInputStream(keystorePropertiesFile))
                keyAlias = keystoreProperties["keyAlias"] as String
                keyPassword = keystoreProperties["password"] as String
                storeFile = file(keystoreProperties["storeFile"] as String)
                storePassword = keystoreProperties["password"] as String
            }
        }
    }
'''
if "buildTypes {" not in text:
    raise SystemExit("buildTypes block not found in build.gradle.kts")
text = text.replace("    buildTypes {", signing + "    buildTypes {", 1)
old = '        getByName("release") {\n'
new = '        getByName("release") {\n            signingConfig = signingConfigs.getByName("release")\n'
if old not in text:
    raise SystemExit("release buildType not found")
if "signingConfig = signingConfigs.getByName(\"release\")" not in text:
    text = text.replace(old, new, 1)
path.write_text(text, encoding="utf-8")
PY
  fi
}

prepare_keystore() {
  log "=== Prepare signing keystore ==="
  mkdir -p "$(dirname "$KEYSTORE_PATH")"
  if [[ ! -w "$(dirname "$KEYSTORE_PATH")" ]]; then
    die "Cannot write keystore directory: $(dirname "$KEYSTORE_PATH")"
  fi

  if [[ "$KEYSTORE_MODE" == "create" ]]; then
    if [[ -f "$KEYSTORE_PATH" ]]; then
      die "Keystore already exists: $KEYSTORE_PATH (choose existing or another path)"
    fi
    log "Creating keystore $KEYSTORE_PATH alias=$KEY_ALIAS"
    log "RUN: keytool -genkeypair -keystore $KEYSTORE_PATH -alias $KEY_ALIAS (password hidden)"
    set +e
    keytool -genkeypair -v \
      -keystore "$KEYSTORE_PATH" \
      -storetype JKS \
      -alias "$KEY_ALIAS" \
      -keyalg RSA \
      -keysize 2048 \
      -validity 10000 \
      -storepass "$KEYSTORE_PASSWORD" \
      -keypass "$KEYSTORE_PASSWORD" \
      -dname "CN=${KEYSTORE_DN_CN}, O=${KEYSTORE_DN_O}, C=${KEYSTORE_DN_C}" \
      2>&1 | log_cmd_output
    local kt_rc=${PIPESTATUS[0]}
    set -e
    [[ "$kt_rc" -eq 0 ]] || die "keytool failed to create the keystore"
  else
    log "Verifying existing keystore $KEYSTORE_PATH"
    if ! keytool -list -keystore "$KEYSTORE_PATH" -alias "$KEY_ALIAS" -storepass "$KEYSTORE_PASSWORD" >/dev/null 2>&1; then
      die "Cannot open keystore (wrong password, alias, or file)"
    fi
    log "Keystore opened successfully"
  fi

  chmod 600 "$KEYSTORE_PATH"

  mkdir -p "$ANDROID_DIR"
  umask 077
  cat >"$KEYSTORE_PROPS" <<EOF
password=$(escape_prop "$KEYSTORE_PASSWORD")
keyAlias=$(escape_prop "$KEY_ALIAS")
storeFile=$(escape_prop "$KEYSTORE_PATH")
EOF
  chmod 600 "$KEYSTORE_PROPS"
  umask 022
  log "Wrote $KEYSTORE_PROPS (mode 600)"
}

prepare_frontend_env() {
  log "=== Bake production API into the Android frontend ==="
  log "Updating app version ${ORIGINAL_TAURI_VERSION} → ${APP_VERSION} (versionCode ${APP_VERSION_CODE})"
  json_set_version "$APP_VERSION" "$APP_VERSION_CODE"

  cat >"$ENV_PROD_LOCAL" <<EOF
# Generated by build-android-driver.sh — temporary, removed after the APK build
VITE_API_URL=${API_URL}
VITE_MERCURE_URL=${MERCURE_URL}
EOF
  chmod 640 "$ENV_PROD_LOCAL"
  WROTE_ENV_PROD_LOCAL=1
  log "Wrote $ENV_PROD_LOCAL (VITE_API_URL / VITE_MERCURE_URL)"

  local cors
  cors="$(env_get "$ENV_LOCAL" CORS_ALLOW_ORIGIN)"
  if [[ -n "$cors" && "$cors" != *tauri* && "$cors" != '^.*$' && "$cors" != '^.*' ]]; then
    log "WARNING: CORS_ALLOW_ORIGIN may not allow the Android origin https://tauri.localhost"
    log "WARNING: current CORS_ALLOW_ORIGIN=$cors"
  fi
}

build_apk() {
  log "=== Build signed Android APK ==="
  RESTORE_WEB_SPA=1
  cd "$DRIVER_DIR"
  # Universal APK (all ABIs) for the public download / self-update page.
  run_logged npm run tauri -- android build --apk --ci
}

find_built_apk() {
  local apk=""
  apk="$(find "$ANDROID_DIR/app/build/outputs/apk" -type f -name '*universal*release*.apk' 2>/dev/null | head -n1 || true)"
  if [[ -z "$apk" ]]; then
    apk="$(find "$ANDROID_DIR/app/build/outputs/apk" -type f -name '*release*.apk' 2>/dev/null | head -n1 || true)"
  fi
  [[ -n "$apk" && -f "$apk" ]] || die "Release APK not found under gen/android/app/build/outputs/apk"
  printf '%s' "$apk"
}

verify_and_collect_apk() {
  log "=== Collect and verify APK ==="
  local built dest
  built="$(find_built_apk)"
  log "Built APK: $built"

  dest="$DIST_ANDROID_DIR/delivery-driver-${APP_VERSION}-universal-release.apk"
  cp -f "$built" "$dest"
  chmod 644 "$dest"
  log "Copied APK to $dest"

  local apksigner=""
  if [[ -d "$ANDROID_HOME/build-tools" ]]; then
    apksigner="$(find "$ANDROID_HOME/build-tools" -type f -name apksigner | sort | tail -n1 || true)"
  fi
  if [[ -n "$apksigner" && -x "$apksigner" ]]; then
    run_logged "$apksigner" verify --verbose "$dest"
  else
    log "apksigner not found — verifying with jarsigner"
    run_logged jarsigner -verify -verbose -certs "$dest"
  fi

  BUILT_APK_COPY="$dest"
}

publish_apk() {
  [[ "$PUBLISH_APK" -eq 1 ]] || {
    log "Skipping publish to backend/var/driver"
    return 0
  }
  log "=== Publish APK for download and self-update ==="
  local dest_dir="$ROOT/backend/var/driver"
  if mkdir -p "$dest_dir" 2>/dev/null && [[ -w "$dest_dir" ]]; then
    cp -f "$BUILT_APK_COPY" "$APK_PUBLISH_PATH"
  else
    log "backend/var/driver is not writable — using sudo to publish"
    can_sudo || die "Need write access or sudo to publish $APK_PUBLISH_PATH"
    run_sudo mkdir -p "$dest_dir"
    run_sudo cp -f "$BUILT_APK_COPY" "$APK_PUBLISH_PATH"
    run_sudo chown "$(id -un):$(id -gn)" "$APK_PUBLISH_PATH" || true
  fi
  chmod 644 "$APK_PUBLISH_PATH" 2>/dev/null || run_sudo chmod 644 "$APK_PUBLISH_PATH"
  if getent group www-data >/dev/null 2>&1; then
    if [[ -w "$dest_dir" ]]; then
      chgrp www-data "$dest_dir" "$APK_PUBLISH_PATH" 2>/dev/null || true
      chmod 755 "$dest_dir" 2>/dev/null || true
    else
      run_sudo chown "$(id -un):www-data" "$dest_dir" "$APK_PUBLISH_PATH" || true
      run_sudo chmod 755 "$dest_dir"
      run_sudo chmod 644 "$APK_PUBLISH_PATH"
    fi
  fi
  log "Published $APK_PUBLISH_PATH"

  if [[ "$UPDATE_BACKEND_ENV" -eq 1 ]]; then
    [[ -f "$ENV_LOCAL" ]] || die "backend/.env.local not found — cannot update DRIVER_APP_*"
    log "Updating DRIVER_APP_* in backend/.env.local"
    env_set "$ENV_LOCAL" DRIVER_APP_VERSION_CODE "$APP_VERSION_CODE"
    env_set "$ENV_LOCAL" DRIVER_APP_VERSION_NAME "$APP_VERSION"
    env_set "$ENV_LOCAL" DRIVER_APP_FORCE_UPDATE "$FORCE_UPDATE"
    env_set "$ENV_LOCAL" DRIVER_APP_CHANGELOG "$APP_CHANGELOG"
    env_set "$ENV_LOCAL" DRIVER_APP_APK_FILENAME "driver.apk"
    if have_cmd php; then
      log "Clearing Symfony cache"
      (cd "$ROOT/backend" && php bin/console cache:clear --no-interaction) 2>&1 | log_cmd_output || \
        log "WARNING: cache:clear failed — run it manually"
      if have_cmd systemctl; then
        local svc
        for svc in php8.5-fpm php8.4-fpm php8.3-fpm php-fpm; do
          if systemctl list-unit-files "${svc}.service" >/dev/null 2>&1; then
            if can_sudo; then
              run_sudo systemctl reload "$svc" && log "Reloaded $svc" || log "WARNING: could not reload $svc"
            fi
            break
          fi
        done
      fi
    else
      log "WARNING: php not found — skip cache:clear"
    fi
  fi
}

warn_cors_probe() {
  log "=== Probe production API ==="
  if have_cmd curl; then
    local code
    code="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 "${API_URL}/api/driver/app-version" || true)"
    log "GET ${API_URL}/api/driver/app-version → HTTP ${code:-failed}"
  fi
}

# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------

main() {
  local owner current
  owner="$(detect_owner)"
  current="$(id -un)"

  if [[ $EUID -eq 0 ]]; then
    if [[ -n "$owner" && "$owner" != "root" ]]; then
      echo "Running as root — re-executing as $owner so build files stay user-owned."
      exec sudo -u "$owner" -H bash "$ROOT/build-android-driver.sh" "$@"
    fi
    echo "WARNING: project is owned by root; continuing, but a dedicated app user is safer"
  elif [[ "$current" != "$owner" && "$owner" != "root" ]]; then
    if id "$owner" >/dev/null 2>&1 && can_sudo; then
      echo "Current user is $current, project owner is $owner — re-executing as $owner."
      exec sudo -u "$owner" -H bash "$ROOT/build-android-driver.sh" "$@"
    fi
    echo "ERROR: Run this script as \"$owner\" (project owner), not as \"$current\"" >&2
    exit 1
  fi

  # Truncate the log on every start, after switching to the project owner.
  if [[ ! -w "$ROOT" ]]; then
    echo "ERROR: Project root is not writable by $(id -un): $ROOT" >&2
    exit 1
  fi
  : >"$LOG_FILE"
  chmod 640 "$LOG_FILE" || true

  trap on_err ERR
  trap cleanup EXIT

  log "=== build-android-driver.sh start ==="
  log "User=$(id -un) uid=$EUID root=$ROOT"

  prepare_runtime
  collect_dialog
  warn_cors_probe
  check_dependencies
  if [[ ${#MISSING_ITEMS[@]} -gt 0 ]]; then
    install_missing_dependencies
  fi
  export_build_env
  ensure_android_project
  prepare_keystore
  prepare_frontend_env
  build_apk
  verify_and_collect_apk
  publish_apk

  # Restore web SPA in cleanup after removing Android env override.
  log "=== Done ==="
  log "APK copy: $BUILT_APK_COPY"
  if [[ "$PUBLISH_APK" -eq 1 ]]; then
    log "Published: $APK_PUBLISH_PATH"
    log "Download page: ${API_URL}/download  (or admin host /download)"
  fi
  echo
  echo "Build succeeded."
  echo "  APK: $BUILT_APK_COPY"
  [[ "$PUBLISH_APK" -eq 1 ]] && echo "  Published: $APK_PUBLISH_PATH"
  echo "  Log: $LOG_FILE"
}

main "$@"
