import base64
from email import policy
from email.parser import BytesParser
from email.utils import getaddresses
import hashlib
import json
import os
from pathlib import Path
import re
import socketserver
import subprocess
import sys
import threading
import time

os.chdir("/var/www/epathways-staging")
payload = json.load(sys.stdin)
for _ in range(90):
    if all(hashlib.sha256(Path(path).read_bytes()).hexdigest() == digest for path, digest in payload["hashes"].items()):
        break
    time.sleep(5)
else:
    raise SystemExit("The staging server did not deploy the expected Compose files.")

messages = {}
sender = "staging-qa@example.test"
to = "compose-qa-to@example.test"
copies = ["compose-qa-copy@example.test", "compose-qa-extra@example.test"]
allowed = {to, *copies}


class Inbox(socketserver.StreamRequestHandler):
    def reply(self, value):
        self.wfile.write((value + "\r\n").encode())

    def handle(self):
        self.request.settimeout(20)
        self.reply("220 Isolated Compose SMTP inbox")
        recipients = []
        while line := self.rfile.readline(65537):
            command = line.decode("ascii", "replace").strip()
            verb = command.split(" ", 1)[0].upper()
            if verb in {"EHLO", "HELO", "NOOP", "RSET"}:
                if verb == "RSET":
                    recipients = []
                self.reply("250 staging-qa")
            elif verb == "MAIL":
                recipients = []
                self.reply("250 Accepted" if command.lower() == f"mail from:<{sender}>" else "550 Test senders only")
            elif verb == "RCPT":
                match = re.fullmatch(r"RCPT TO:<([^>]+)>", command, re.I)
                address = match.group(1).lower() if match else ""
                if address not in allowed:
                    self.reply("550 Test recipients only")
                    continue
                recipients.append(address)
                self.reply("250 Accepted")
            elif verb == "DATA" and recipients:
                self.reply("354 End data with a single dot")
                data = bytearray()
                while chunk := self.rfile.readline(65537):
                    if chunk in {b".\r\n", b".\n"}:
                        break
                    data.extend(chunk[1:] if chunk.startswith(b"..") else chunk)
                    if len(data) > 2_000_000:
                        self.reply("552 Message too large")
                        return
                if not chunk:
                    return
                headers = BytesParser(policy=policy.default).parsebytes(data, headersonly=True)
                subject = str(headers["Subject"])
                if subject in messages:
                    self.reply("550 Duplicate message")
                    return
                messages[subject] = (
                    sorted(recipients),
                    [address for _, address in getaddresses(headers.get_all("To", []))],
                    [address for _, address in getaddresses(headers.get_all("Cc", []))],
                )
                self.reply("250 Delivered to test inboxes")
            elif verb == "QUIT":
                self.reply("221 Bye")
                return
            else:
                self.reply("503 Unexpected SMTP command")


with socketserver.ThreadingTCPServer(("127.0.0.1", 0), Inbox) as server:
    threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        subprocess.run(
            ["php"], input=base64.b64decode(payload["php"]),
            env=dict(os.environ, COMPOSE_QA_SMTP_PORT=str(server.server_address[1])),
            timeout=100, check=True,
        )
    finally:
        server.shutdown()

assert len(messages) == 4, f"Expected four staging messages, received {len(messages)}"
for portal in ("immigration", "accommodation"):
    assert messages[f"TKT-X2FJLJ {portal} blank"] == ([to], [to], [])
    assert messages[f"TKT-X2FJLJ {portal} multiple"] == (sorted([to, *copies]), [to], copies)
    print(f"{portal}: To inbox received both messages, and both CC inboxes received only the message with CC.")
