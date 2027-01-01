#!/bin/sh
#
# Usage: sh Tests/with-temporary-server.sh command [argument ...]
#
# Runs the command, e.g. vendor/bin/phpunit, with a PostgreSQL server of its own, which is removed again afterwards. The
# tests then leave nothing on the local server, not even those that Infection kills before their tearDown().
#
# PHPPGADMIN_TEST_SERVER_BIN_DIR, from the environment or from .env, names the directory with the programs of the
# PostgreSQL version to start. Without it, the script takes those on the PATH.

set -e

if [ $# -eq 0 ]; then
    echo "Usage: sh $0 command [argument ...]" >&2
    exit 64
fi

env_file=$(dirname "$0")/../.env
bin_dir=${PHPPGADMIN_TEST_SERVER_BIN_DIR:-}

if [ -z "$bin_dir" ] && [ -f "$env_file" ]; then
    bin_dir=$(sed -n "s/^PHPPGADMIN_TEST_SERVER_BIN_DIR=[\"']\{0,1\}\([^\"']*\).*/\1/p" "$env_file")
fi

initdb=${bin_dir:+$bin_dir/}initdb
pg_isready=${bin_dir:+$bin_dir/}pg_isready
postgres=${bin_dir:+$bin_dir/}postgres

for program in "$initdb" "$pg_isready" "$postgres"; do
    if ! command -v "$program" >/dev/null; then
        echo "$program not found. Set PHPPGADMIN_TEST_SERVER_BIN_DIR to the directory with the PostgreSQL programs." >&2
        exit 69
    fi
done

server_dir=$(mktemp -d "${TMPDIR:-/tmp}/phppgadmin-test.XXXXXX")

remove_server() {
    status=$?
    trap - EXIT
    # A second Ctrl+C must not keep the server running.
    trap '' HUP INT TERM

    # The server is the only background process. SIGQUIT stops it at once, without waiting for its clients, but a server
    # that has just been started still ignores it, unlike SIGTERM.
    if [ -n "$!" ]; then
        kill -TERM "$!" 2>/dev/null || true
        kill -QUIT "$!" 2>/dev/null || true

        # Not with wait, which once hung in dash although the server had stopped.
        tries=100
        while [ "$tries" -gt 0 ] && kill -0 "$!" 2>/dev/null; do
            sleep 0.1
            tries=$((tries - 1))
        done

        kill -KILL "$!" 2>/dev/null || true
    fi

    rm -rf "$server_dir"
    exit "$status"
}

trap remove_server EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# These variables of libpq would lead the command to another server, although it gets the host name of this one.
unset PGHOSTADDR PGSERVICE PGSERVICEFILE

# The server checks passwords, like the one in the CI. Otherwise a login with a wrong password would succeed.
username=postgres
password=postgres
echo "$password" >"$server_dir/password"

if ! "$initdb" -D "$server_dir/data" -U "$username" -A scram-sha-256 --pwfile="$server_dir/password" \
    -E UTF8 --locale=C --no-sync >"$server_dir/initdb.log" 2>&1; then
    cat "$server_dir/initdb.log" >&2
    exit 1
fi

# The port only names the socket here, as the server does not listen on TCP. The tests expect it to be 5432.
# Not with pg_ctl, which leaves a server that is still starting behind when Ctrl+C interrupts it.
"$postgres" -D "$server_dir/data" -c listen_addresses= -c port=5432 -c "unix_socket_directories=$server_dir" \
    -c fsync=off -c max_connections=200 >"$server_dir/server.log" 2>&1 &

deadline=$(($(date +%s) + 30))
until "$pg_isready" -q -h "$server_dir" -p 5432; do
    if ! kill -0 "$!" 2>/dev/null; then
        cat "$server_dir/server.log" >&2
        exit 1
    fi

    if [ "$(date +%s)" -ge "$deadline" ]; then
        echo "The temporary server did not accept connections within 30 seconds:" >&2
        "$pg_isready" -h "$server_dir" -p 5432 >&2 || true
        cat "$server_dir/server.log" >&2
        exit 1
    fi

    sleep 0.1
done

PHPPGADMIN_TEST_SERVER_HOSTNAME=$server_dir \
    PHPPGADMIN_TEST_SERVER_USERNAME=$username \
    PHPPGADMIN_TEST_SERVER_PASSWORD=$password \
    "$@"
