#!/bin/bash

test $# -eq 0 && echo "no arguments" && exit 1

ENV=""

if [ -n "${STAGING+x}" ];
then
    ENV="staging."
		echo "Using staging ENV"
fi

DOCKER_ENV=$([ -n "${ENV}" ] && echo staging || echo prod)

# SQL wykonuje sqlite3 w kontenerze webapp jako www-data – nigdy z konta ssh: baza działa w trybie WAL i kto
# pierwszy ją otworzy, zostaje właścicielem plików -wal/-shm, a aplikacja przestaje móc zapisywać.
function db_query() {
	ssh uprzejmiedonosze.net "docker exec -i -u www-data \$(docker ps -qf name=${DOCKER_ENV}-webapp-srv) \
		sqlite3 -readonly /var/www/uprzejmiedonosze.net/db/store.sqlite" <<< "$1"
}

db_query "select value from users where lower(key) = lower('$*')" \
	| jq -r '.data, "number: \(.number)", "appsCount: \(.appsCount)"'
