#!/usr/bin/env bash
# Runs every end-to-end suite against a running app (php -S on E2E_BASE_URL),
# resetting the `travelease` database before each suite. Needs the mysql
# client, PHP, Node with the playwright package, and the two fake servers
# (fake_mail.py on 127.0.0.1:8099, fake_storage.py on 127.0.0.1:8098,
# fake_geoip.py on 127.0.0.1:8097).
# The database is DROPPED: never point E2E_MYSQL_ARGS at real data.
set -u
cd "$(dirname "$0")/../.."
MYSQL="mysql ${E2E_MYSQL_ARGS:--uroot}"
OUT="${E2E_OUT:-work/e2e}"
mkdir -p "$OUT"
reset_db() {
  $MYSQL -e "DROP DATABASE IF EXISTS travelease" &&
  $MYSQL < database/schema.sql &&
  for m in 007 008 009 024; do $MYSQL travelease < database/migration_${m}_*.sql || return 1; done
  : > "${E2E_MAIL_LOG:-$OUT/mail.log}"
}
status=0
for suite in ${E2E_SUITES:-signup_trip account_security trip_extras forms avatar limits responsive insights alignment consultation events ui_updates}; do
  echo "== $suite"
  reset_db || { echo "database reset failed"; exit 1; }
  if ! node "tests/e2e/$suite.cjs" > "$OUT/$suite.txt" 2>&1; then status=1; fi
  grep -E '^(FAIL|PASS)' "$OUT/$suite.txt" | sort | uniq -c | awk '{print "   " $0}' | grep -E 'FAIL' || true
  echo "   $(grep -c '^PASS' "$OUT/$suite.txt") passed, $(grep -c '^FAIL' "$OUT/$suite.txt") failed"
  grep -vE '^(PASS|FAIL)' "$OUT/$suite.txt" | head -20
done
exit $status
