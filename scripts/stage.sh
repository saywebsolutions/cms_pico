#!/bin/sh
# Try this working tree on a throwaway Nextcloud in Docker, at http://localhost:8099.
#
#   scripts/stage.sh up [ssh-host:content-dir]   start it; with the second argument, copy that
#                                                website content in (read-only on the server)
#   scripts/stage.sh down                        remove it
#
# The website is at http://localhost:8099/index.php/apps/cms_pico/pico/stage
set -eu

name=pico-stage
password=stage-Pw-48213
occ() { docker exec -u www-data "$name" php occ "$@"; }

case "${1:-}" in
down)
    docker rm -fv "$name" >/dev/null # -v: its data volume too, about 1 GB
    ;;
up)
    cd "$(dirname "$0")/.."
    docker run -d --name "$name" -p 8099:80 -e SQLITE_DATABASE=nc -e NEXTCLOUD_ADMIN_USER=admin \
        -e NEXTCLOUD_ADMIN_PASSWORD="$password" -e NEXTCLOUD_TRUSTED_DOMAINS=localhost nextcloud:33-apache >/dev/null
    until occ status 2>/dev/null | grep -q 'installed: true'; do
        if [ "$(docker inspect -f '{{.State.Running}}' "$name")" != true ]; then
            docker logs --tail 5 "$name" >&2
            echo "Nextcloud did not start; remove it with: $0 down" >&2
            exit 1
        fi
        sleep 5
    done
    sleep 25 # the image finishes its own setup after the install
    occ maintenance:mode --off >/dev/null

    tar -c --exclude=.git --exclude=appdata_public . |
        docker exec -i "$name" sh -c 'mkdir -p custom_apps/cms_pico/appdata_public && tar -x -C custom_apps/cms_pico && chown -R www-data: custom_apps/cms_pico'
    occ app:enable cms_pico >/dev/null
    occ maintenance:repair >/dev/null 2>&1
    for attempt in 1 2; do # the first request after enabling only sets the app up
        curl -s -o /dev/null -u "admin:$password" -H 'OCS-APIRequest: true' \
            -d 'data[name]=Stage&data[site]=stage&data[path]=/Stage&data[theme]=default&data[template]=sample_pico' \
            http://localhost:8099/index.php/apps/cms_pico/personal/websites
    done

    if [ -n "${2:-}" ]; then
        ssh "${2%%:*}" "sudo tar -C '${2#*:}' -c ." |
            docker exec -i "$name" sh -c 'D=data/admin/files/Stage/content; find $D -mindepth 1 -delete; tar -x -C $D && chown -R www-data: $D'
        occ files:scan --path=/admin/files/Stage -q
    fi
    echo "http://localhost:8099/index.php/apps/cms_pico/pico/stage"
    ;;
*)
    sed -n '2,7p' "$0" >&2
    exit 2
    ;;
esac
