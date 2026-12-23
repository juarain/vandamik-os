#!/bin/bash
# Local demo servers of all Van Damik apps (Git Bash on Windows, MariaDB on 127.0.0.1:3317).
#   bash shared/dev/up.sh         fresh demo database + all servers
#   bash shared/dev/up.sh keep    restart the servers, keep the database
#   bash shared/dev/up.sh stop    stop the servers
# Portal 8190 · Inventory 8091 · POS 8092 · Cashflow 8093 · Karyawan 8094 · Stock Input 8095 · Panduan 8096 · Kontrak 8097 (login Portal asli)
# Login is switched off here (DEV_AUTH): never copy these settings to the hosting.
cd "$(dirname "$0")/../.." || exit 1
W="${VDOS_DEV_DIR:-$(cygpath -m "${TEMP:-/tmp}")/vdos-dev}"; mkdir -p "$W"
for p in 8190 8091 8092 8093 8094 8095 8096 8097; do for pid in $(netstat -ano | grep "127.0.0.1:$p .*LISTENING" | awk '{print $5}' | sort -u); do taskkill //F //PID $pid >/dev/null 2>&1; done; done
[ "$1" = stop ] && { rm -f POS/public/uploads/products/*.jpg; exit 0; } # demo product photos
[ "$1" = keep ] || php shared/dev/setup.php || exit 1
common() { cat <<E
APP_ENV=local
DB_HOST=127.0.0.1
DB_PORT=${DEV_DB_PORT:-3317}
DB_DATABASE=vdos_dev
DB_USERNAME=root
DB_PASSWORD=${DEV_DB_PASSWORD:-devroot}
PORTAL_URL=http://127.0.0.1:8190
RATE_LIMIT_ENABLED=false
STORAGE_PATH=$W/storage-$1
E
}
run() { # folder, env variable, name, port
  mkdir -p "$W/storage-$3"/{cache,logs,ratelimit,uploads}; rm -rf "$W/storage-$3"/cache/*
  common $3 > "$W/$3.env"
  if [ $3 = portal ]; then printf 'SESSION_COOKIE_SECURE=false\nSESSION_COOKIE_DOMAIN=\nMODULE_URL_ALLOWED_HOSTS=127.0.0.1:8091,127.0.0.1:8092,127.0.0.1:8093,127.0.0.1:8094,127.0.0.1:8095,127.0.0.1:8096,127.0.0.1:8097\nALLOWED_ORIGINS=http://127.0.0.1:8190\n' >> "$W/$3.env"
  else cat >> "$W/$3.env" <<E
DEV_AUTH=true
PORTAL_API_URL=http://127.0.0.1:8199
APP_TIMEZONE=Asia/Makassar
POS_URL=http://127.0.0.1:8092/
INVENTORY_URL=http://127.0.0.1:8091/
CASHFLOW_URL=http://127.0.0.1:8093/
KARYAWAN_URL=http://127.0.0.1:8094/
STOCK_URL=http://127.0.0.1:8095/
GUIDE_URL=http://127.0.0.1:8096/
INVENTORY_APP_PATH=$(pwd -W)/Inventory-Purchase
E
  fi
  if [ $3 = ct ]; then sed -i 's/^DEV_AUTH=.*/DEV_AUTH=false/; s#^PORTAL_API_URL=.*#PORTAL_API_URL=http://127.0.0.1:8190#' "$W/ct.env"; printf 'PORTAL_MODULE_KEY=contract\nPUBLIC_URL=http://127.0.0.1:8097\nAPP_KEY=%s\n' "$CT_KEY" >> "$W/ct.env"; fi
  ( cd "$1" && env "$2=$W/$3.env" php -S 127.0.0.1:$4 -t public tests/dev-router.php > "$W/$3.log" 2>&1 & )
}
run "Portal Login/portal-web" VDOS_ENV_FILE portal 8190
run Inventory-Purchase INV_ENV_FILE inv 8091
run POS POS_ENV_FILE pos 8092
run Cashflow CF_ENV_FILE cf 8093
run Karyawan HR_ENV_FILE hr 8094
run Stock-Input STOCK_ENV_FILE stock 8095
run Panduan KB_ENV_FILE kb 8096
# Kontrak signs in through the real Portal of this demo (owner@contoh.test), so that path is tested too.
[ -f "$W/ct.key" ] || php -r 'echo base64_encode(random_bytes(32));' > "$W/ct.key"
CT_KEY=$(cat "$W/ct.key") run Kontrak CT_ENV_FILE ct 8097
sleep 2
for p in 8091 8092 8093 8094 8095 8096 8097; do echo "$p $(curl -s -m 20 http://127.0.0.1:$p/api/health | head -c 160)"; done
echo "8190 $(curl -s -m 10 http://127.0.0.1:8190/v1/health | head -c 120)"
