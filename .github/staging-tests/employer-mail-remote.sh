#!/usr/bin/env bash
set -euo pipefail
umask 077
case "$PWD" in /tmp/employer-mail-*) ;; *) exit 1 ;; esac
fixture_dir="$PWD"
ports=$(python3 -c 'import socket; a=socket.socket(); b=socket.socket(); a.bind(("127.0.0.1",0)); b.bind(("127.0.0.1",0)); print(a.getsockname()[1], b.getsockname()[1])')
read -r smtp web <<< "$ports"
chmod 700 ./mailpit
./mailpit --smtp "127.0.0.1:$smtp" --listen "127.0.0.1:$web" --database "$fixture_dir/inbox.db" > "$fixture_dir/mailpit.log" 2>&1 &
mailpit_pid=$!
cleanup() {
  kill "$mailpit_pid" 2>/dev/null || true
  wait "$mailpit_pid" 2>/dev/null || true
}
trap cleanup EXIT
inbox="http://127.0.0.1:$web/api/v1/"
curl --fail --silent --show-error --retry 12 --retry-delay 1 --retry-all-errors "${inbox}messages" >/dev/null
cd /var/www/epathways-staging
EMPLOYER_QA_SMTP_PORT="$smtp" EMPLOYER_QA_HASHES="$1" php < "$fixture_dir/employer-mail.php" > "$fixture_dir/expected.json"
python3 - "$inbox" "$fixture_dir/expected.json" <<'PY'
import base64
import json
import sys
import urllib.request
from pathlib import Path

api, file = sys.argv[1:]
with urllib.request.urlopen(api + "messages") as response:
    messages = json.load(response)["messages"]
assert len(messages) == 3, "Exactly three messages must arrive in the staging SMTP inbox"
message_bytes = []
for message in reversed(messages):
    with urllib.request.urlopen(api + "message/" + message["ID"] + "/raw") as response:
        message_bytes.append(base64.b64encode(response.read()).decode())
print(json.dumps({"expected": json.loads(Path(file).read_text()), "messages": message_bytes}))
PY
