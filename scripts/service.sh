#!/usr/bin/env bash
# Campaign for North Africa (1940-43) — Background Worker Service Script
# Supports: start | stop | status | restart
# Runs as the current user (e.g. dwemer) without requiring root.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
WORKER_SCRIPT="${ROOT_DIR}/scripts/worker.php"
PID_FILE="${CNA_WORKER_PID:-/tmp/cna_worker.pid}"
LOG_FILE="${CNA_WORKER_LOG:-/tmp/cna_worker.log}"
PHP_BIN="${PHP_BIN:-php}"

is_running() {
    if [[ ! -f "${PID_FILE}" ]]; then
        return 1
    fi
    local pid
    pid="$(tr -d '[:space:]' < "${PID_FILE}" 2>/dev/null || true)"
    if [[ -z "${pid}" || ! "${pid}" =~ ^[0-9]+$ ]]; then
        return 1
    fi
    if ! kill -0 "${pid}" 2>/dev/null; then
        return 1
    fi
    if [[ -r "/proc/${pid}/cmdline" ]]; then
        if ! tr '\0' ' ' < "/proc/${pid}/cmdline" | grep -q "worker.php"; then
            return 1
        fi
    fi
    return 0
}

# Restore web-server access after an installer copies files with a restrictive umask.
repair_config_permissions() {
    local dir="$ROOT_DIR/config" file
    [[ -d "$dir" && ! -L "$dir" ]] || return 0
    if (( EUID == 0 )); then
        chown www-data:www-data "$dir" 2>/dev/null || true
    fi
    chmod 2770 "$dir" 2>/dev/null || true
    for file in "$dir/config.php" "$dir/config.php.lock"; do
        [[ -f "$file" && ! -L "$file" ]] || continue
        # Keep the same inode so a concurrent ConfigWriter retains its lock.
        if (( EUID == 0 )); then
            chown www-data:www-data "$file" 2>/dev/null || true
        fi
        chmod 660 "$file" 2>/dev/null || true
    done
}

start_worker() {
    repair_config_permissions
    if is_running; then
        local pid
        pid="$(tr -d '[:space:]' < "${PID_FILE}")"
        echo "cna worker already running (pid ${pid})"
        return 0
    fi

    rm -f "${PID_FILE}"

    if [[ ! -f "${WORKER_SCRIPT}" ]]; then
        echo "cna worker script not found: ${WORKER_SCRIPT}" >&2
        return 1
    fi

    touch "${LOG_FILE}" 2>/dev/null || true
    nohup "${PHP_BIN}" "${WORKER_SCRIPT}" >> "${LOG_FILE}" 2>&1 < /dev/null &
    local pid=$!
    echo "${pid}" > "${PID_FILE}"

    # Verify process survives initial startup (up to 1s)
    local checks=0
    while [[ ${checks} -lt 5 ]]; do
        sleep 0.2
        if ! kill -0 "${pid}" 2>/dev/null; then
            rm -f "${PID_FILE}"
            echo "cna worker exited immediately; check ${LOG_FILE}" >&2
            return 1
        fi
        checks=$((checks + 1))
    done

    echo "cna worker started (pid ${pid})"
    return 0
}

stop_worker() {
    if ! is_running; then
        rm -f "${PID_FILE}"
        echo "cna worker is not running"
        return 0
    fi

    local pid
    pid="$(tr -d '[:space:]' < "${PID_FILE}")"
    kill -TERM "${pid}" 2>/dev/null || true

    local waited=0
    while [[ ${waited} -lt 50 ]]; do
        if ! kill -0 "${pid}" 2>/dev/null; then
            rm -f "${PID_FILE}"
            echo "cna worker stopped (pid ${pid})"
            return 0
        fi
        sleep 0.2
        waited=$((waited + 1))
    done

    kill -KILL "${pid}" 2>/dev/null || true
    sleep 0.2
    rm -f "${PID_FILE}"
    echo "cna worker force-stopped (pid ${pid})"
    return 0
}

status_worker() {
    if is_running; then
        local pid
        pid="$(tr -d '[:space:]' < "${PID_FILE}")"
        echo "cna worker running (pid ${pid})"
        return 0
    fi
    echo "cna worker stopped"
    return 3
}

case "${1:-status}" in
    start)
        start_worker
        ;;
    stop)
        stop_worker
        ;;
    restart)
        stop_worker
        start_worker
        ;;
    status)
        status_worker
        ;;
    *)
        echo "Usage: $0 {start|stop|restart|status}" >&2
        exit 2
        ;;
esac
