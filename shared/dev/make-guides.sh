#!/bin/bash
# Takes all pictures of the built-in guides again (run it after the apps changed):
#   bash shared/dev/make-guides.sh            all guides
#   ONLY=kasir,stok bash shared/dev/make-guides.sh   try some guides only; nothing is copied to Panduan/
cd "$(dirname "$0")/../.." || exit 1
export GUIDE_TMP="${GUIDE_TMP:-$(cygpath -m "${TEMP:-/tmp}")/vdos-guides}"; mkdir -p "$GUIDE_TMP"
[ -f Panduan/database/guides.json ] || echo '{"guides":[]}' > Panduan/database/guides.json
bash shared/dev/up.sh >/dev/null && node POS/tests/e2e-seed.mjs && node shared/dev/seed.mjs || exit 1
node shared/dev/capture-guides.mjs; ok=$?
[ -n "$ONLY" ] && exit $ok
[ $ok = 0 ] || { echo "Ada panduan yang gagal: hasil lama di Panduan/ tidak diganti."; exit 1; }
python shared/dev/guides-images.py "$GUIDE_TMP" Panduan
