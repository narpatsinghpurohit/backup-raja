#!/bin/sh
# Backup Raja uploads this script to the Neo4j server and runs it there, detached.
# It takes an offline dump (BR_MODE=backup) or loads one (BR_MODE=restore).
#
# It runs on the server, not over SSH step by step, so that Neo4j is started again
# even if Backup Raja stops or the connection drops while Neo4j is offline.
#
# BR_WORK     private work directory for this run
# BR_DB       database name
# BR_SUDO     "sudo -n", or empty when logged in as root
# BR_SERVICE  "neo4j" or "systemctl"
# BR_SETTLE   seconds Neo4j must stay up before it counts as started
# BR_CONF     path of neo4j.conf
#
# The exit code is written to $BR_WORK/exit:
#   10 not enough disk space      11 Neo4j did not stop        12 dump failed
#   13 safety copy failed         14 load failed, rolled back  15 load and rollback failed
#   16 loaded, but Neo4j did not start, rolled back            30 Neo4j did not start again

# Keep going when the SSH session that started this script ends
trap '' HUP

stopped=0

admin() { $BR_SUDO neo4j-admin "$@"; }

service() {
    if [ "$BR_SERVICE" = systemctl ]; then
        $BR_SUDO systemctl "$1" neo4j
    else
        $BR_SUDO neo4j "$1"
    fi
}

is_running() {
    if [ "$BR_SERVICE" = systemctl ]; then
        $BR_SUDO systemctl is-active --quiet neo4j
    else
        $BR_SUDO neo4j status >/dev/null 2>&1
    fi
}

start_neo4j() {
    echo "Starting Neo4j..."
    service start
    tries=0
    while [ "$tries" -lt 30 ]; do
        if is_running; then
            sleep "$BR_SETTLE"
            if is_running; then
                stopped=0
                echo "Neo4j is running again"
                return 0
            fi
        fi
        tries=$((tries + 1))
        sleep "$BR_SETTLE"
    done
    echo "ERROR: Neo4j did not start"
    return 1
}

stop_neo4j() {
    echo "Stopping Neo4j..."
    # Set first: from here on, every way out of this script starts Neo4j again
    stopped=1
    service stop
    if is_running; then
        echo "ERROR: Neo4j is still running"
        return 1
    fi
}

finish() {
    code=$?
    trap - EXIT INT TERM
    if [ "$stopped" = 1 ]; then
        start_neo4j || [ "$code" = 15 ] || code=30
    fi
    echo "$code" >"$BR_WORK/exit.tmp" && mv "$BR_WORK/exit.tmp" "$BR_WORK/exit"
}
trap finish EXIT
trap 'exit 143' INT TERM

find_data_dir() {
    dir=$($BR_SUDO sed -n 's/^[[:space:]]*server\.directories\.data=//p' "$BR_CONF" 2>/dev/null | tail -n 1)
    [ -n "$dir" ] || dir=/var/lib/neo4j/data
    if $BR_SUDO test -d "$dir/databases"; then echo "$dir"; fi
}

check_space() {
    [ -n "$data_dir" ] || return 0
    size_kb=$($BR_SUDO du -sk "$data_dir/databases/$BR_DB" 2>/dev/null | awk '{print $1}')
    free_kb=$(df -Pk "$BR_WORK" | awk 'NR==2 {print $4}')
    if [ -n "$size_kb" ] && [ -n "$free_kb" ] && [ "$free_kb" -lt "$size_kb" ]; then
        echo "ERROR: ${free_kb} KB free, but up to ${size_kb} KB may be needed"
        return 1
    fi
}

# usage: dump <directory>
dump() {
    admin database dump --to-path="$1" "$BR_DB" || return 1
    # sudo makes root the owner, but the SSH user has to download the file
    [ -z "$BR_SUDO" ] || $BR_SUDO chown "$(id -u)" "$1/$BR_DB.dump"
    [ -s "$1/$BR_DB.dump" ]
}

# usage: load <directory>
load() {
    admin database load --from-path="$1" --overwrite-destination=true "$BR_DB" || return 1
    # Loading as root leaves files that a Neo4j running as its own user cannot open
    if [ -n "$data_dir" ]; then
        owner=$($BR_SUDO stat -c '%U:%G' "$data_dir/databases" 2>/dev/null)
        for part in databases transactions; do
            if [ -n "$owner" ] && $BR_SUDO test -d "$data_dir/$part/$BR_DB"; then
                $BR_SUDO chown -R "$owner" "$data_dir/$part/$BR_DB"
            fi
        done
    fi
}

backup() {
    check_space || exit 10
    stop_neo4j || exit 11
    echo "Dumping database $BR_DB..."
    dump "$BR_WORK" || exit 12
    echo "Dump finished"
}

roll_back() {
    echo "Putting the previous data back..."
    load "$BR_WORK/safety" || exit 15
    echo "The previous data is back"
}

restore() {
    check_space || exit 10
    stop_neo4j || exit 11
    echo "Taking a safety copy of the current database..."
    dump "$BR_WORK/safety" || exit 13

    echo "Loading the backup into $BR_DB..."
    if ! load "$BR_WORK/incoming"; then
        echo "ERROR: The backup could not be loaded"
        roll_back
        exit 14
    fi

    if ! start_neo4j; then
        stop_neo4j
        roll_back
        exit 16
    fi

    # Keep only the latest safety copy, so they do not fill the disk
    kept="$(dirname "$BR_WORK")/backup-raja-safety-copy"
    mkdir -p "$kept" && chmod 700 "$kept" && mv -f "$BR_WORK/safety/$BR_DB.dump" "$kept/$BR_DB.dump" \
        && echo "The data from before this restore is kept in $kept/$BR_DB.dump"
    return 0
}

data_dir=$(find_data_dir)

case "$BR_MODE" in
    backup) backup ;;
    restore) restore ;;
    *) exit 2 ;;
esac
