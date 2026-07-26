#!/bin/bash
set -u

export TZ=Europe/Prague

APP_DIR=/var/www/html
RUN_AT=18:00
RUN_TIMEOUT=300
RUN_KILL_AFTER=30

log() {
	printf '%s [notify-scheduler] %s\n' "$(date '+%Y-%m-%dT%H:%M:%S%z')" "$1"
}

trap 'log "Zachycen signál TERM, končím."; exit 143' TERM
trap 'log "Zachycen signál INT, končím."; exit 130' INT

is_epoch() {
	case "$1" in
		''|*[!0-9]*) return 1 ;;
	esac
	[ "${#1}" -le 10 ]
}

next_run_epoch() {
	local candidate now
	now=$(date +%s) || return 1
	is_epoch "$now" || return 1
	candidate=$(date -d "today $RUN_AT" +%s) || return 1
	is_epoch "$candidate" || return 1
	if [ "$candidate" -le "$now" ]; then
		candidate=$(date -d "tomorrow $RUN_AT" +%s) || return 1
		is_epoch "$candidate" || return 1
	fi
	[ "$candidate" -gt "$now" ] || return 1
	printf '%s' "$candidate"
}

while true; do
	target=$(next_run_epoch)
	is_epoch "$target" || {
		log "Nelze určit čas dalšího běhu (date selhalo), končím."
		exit 1
	}
	log "Další běh naplánován na $(date -d "@$target" '+%Y-%m-%d %H:%M:%S %Z')."

	while true; do
		now=$(date +%s) || {
			log "Nelze zjistit aktuální čas (date selhalo), končím."
			exit 1
		}
		is_epoch "$now" || {
			log "Nelze zjistit aktuální čas (date selhalo), končím."
			exit 1
		}
		[ "$now" -lt "$target" ] || break
		sleep "$(( target - now ))" &
		wait $!
	done

	log "Spouštím php bin/notify.php."
	timeout -k "$RUN_KILL_AFTER" --foreground "$RUN_TIMEOUT" php "$APP_DIR/bin/notify.php"
	exit_code=$?
	case "$exit_code" in
		124)
			log "bin/notify.php doběhl s exit kódem 124 — timeout ${RUN_TIMEOUT}s vypršel, proces byl zabit."
			;;
		*)
			log "bin/notify.php doběhl s exit kódem $exit_code."
			;;
	esac
done
