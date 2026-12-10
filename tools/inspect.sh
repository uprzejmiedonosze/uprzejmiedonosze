#!/bin/bash
# shellcheck disable=SC2029

ENV=""

if [ -n "${STAGING+x}" ];
then
    ENV="staging."
		echo "Using staging ENV"
fi

PARAM="$*"
LOGS_URL="https://my.na-01.cloud.solarwinds.com/226499124363307008/logs?q="
DOCKER_ENV=$([ -n "${ENV}" ] && echo staging || echo prod)

# SQL wykonuje sqlite3 w kontenerze webapp jako www-data – nigdy z konta ssh: baza działa w trybie WAL i kto
# pierwszy ją otworzy, zostaje właścicielem plików -wal/-shm, a aplikacja przestaje móc zapisywać.
function db_query() {
	ssh uprzejmiedonosze.net "docker exec -i -u www-data \$(docker ps -qf name=${DOCKER_ENV}-webapp-srv) \
		sqlite3 -readonly /var/www/uprzejmiedonosze.net/db/store.sqlite" <<< "$1"
}

# Pseudonim użytkownika w logach – to samo co logUserId() w src/inc/Logger.php:
# "u:" + 8 znaków hex z HMAC-SHA256(e-mail małymi literami, LOG_PSEUDONYM_KEY z services/.env.{prod|staging}).
function log_user_id() {
	local env_file key email
	env_file="$(dirname "$0")/../services/.env.$([ -n "${ENV}" ] && echo staging || echo prod)"
	key=$(grep -E '^LOG_PSEUDONYM_KEY=' "${env_file}" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d "\"'")
	[ -z "${key}" ] && return 1
	email=$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]' | sed -E 's/^[[:space:]]+|[[:space:]]+$//g')
	printf 'u:%s' "$(printf '%s' "${email}" | openssl dgst -sha256 -hmac "${key}" | awk '{print $NF}' | cut -c1-8)"
}

function print_logs_url() {
	local id
	if id=$(log_user_id "$1"); then
		echo "Logs (${id}):"
		echo "      ${LOGS_URL}${id/:/%3A}"
	else
		echo "Logs: brak LOG_PSEUDONYM_KEY w services/.env.*"
	fi
}

function print_app_url() {
	echo "      https://${ENV}uprzejmiedonosze.net/ud-$1.html $2"
}

function is_app_key() {
	[[ "$1" =~ ^[0-9a-f-]{36}$ || "$1" =~ ^[0-9a-zA-Z]{12}$ ]]
}

function is_appId() {
	[[ "$1" =~ ^[Uu][Dd]/[0-9]+/[0-9]+$ ]]
}

function get_app_key_by_id() {
	db_query "select key from applications where json_extract(value, '$.number') = upper('$1') "
}

is_app_key "$1" && APPKEY=$1
is_appId "$1" && APPKEY=$(get_app_key_by_id "$1")

if [ ${APPKEY+x} ]; then
	echo "Checking application id ${APPKEY}:";
	db_query "select value from applications where key = '${APPKEY}'" | jq 'walk(if type == "string" then .[:100] else . end)'
	print_app_url "${APPKEY}"
	exit 0
fi

if [[ ${PARAM} =~ @ ]]; then
	WHERE1="key = '${PARAM}'"
	WHERE2="email = '${PARAM}'"
elif [[ ${PARAM} =~ [0-9] ]]; then
	echo "Apps with plate id ${PARAM}:"
	for key in $(db_query "select key, json_extract(value, '$.email'), plateId from applications where plateId = '${PARAM}' order by json_extract(value, '$.added') desc limit 100 "); do
		print_app_url "${key%%|*}" "(${key#*|})"
	done
	exit 0
else
	WHERE1="key like lower('%${PARAM}%')"
	WHERE2="email like lower('%${PARAM}%')"
fi

echo "Checking user ${PARAM}:";
db_query "select value from users where ${WHERE1} " | jq 'walk(if type == "string" then .[:100] else . end)'
echo "Stats:"
db_query "select value from applications where ${WHERE2} " | jq -r '.status' | sort | uniq -c | sort -nr

echo "Last 10 applications:"
for key in $(db_query "select key, json_extract(value, '$.status') from applications where ${WHERE2} and json_extract(value, '$.status') != 'draft' order by json_extract(value, '$.added') desc limit 10 "); do
	print_app_url "${key%|*}" "[${key#*|}]"
done

[[ ${PARAM} =~ @ ]] && print_logs_url "${PARAM}"
exit 0

