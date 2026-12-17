import base64
from email import policy
from email.parser import BytesParser
import json
import os
import re
from socketserver import StreamRequestHandler, TCPServer
import subprocess
import threading

seen = []

class Mailbox(StreamRequestHandler):
    def handle(self):
        self.request.settimeout(15)
        self.wfile.write(b"220 ekicle.example.test QA mailbox\r\n")
        envelope = None
        while raw := self.rfile.readline():
            command = raw.strip().upper()
            if command == b"QUIT":
                self.wfile.write(b"221 Bye\r\n")
                return
            if command.startswith(b"RCPT TO:"):
                match = re.search(rb"<(ekicle-[a-z0-9]+-[0-9]+@example\.test)>", raw, re.I)
                if not match:
                    self.wfile.write(b"550 Only synthetic recipients are accepted\r\n")
                    continue
                envelope = match.group(1).decode().lower()
            if command == b"DATA":
                self.wfile.write(b"354 End with one dot\r\n")
                headers = []
                at_headers = True
                while line := self.rfile.readline():
                    if line == b".\r\n":
                        break
                    if at_headers:
                        headers.append(line)
                        at_headers = line != b"\r\n"
                mime = BytesParser(policy=policy.default).parsebytes(b"".join(headers), headersonly=True)
                reply = mime["Reply-To"].addresses[0] if mime["Reply-To"] else None
                to = mime["To"].addresses[0].addr_spec if mime["To"] else None
                seen.append((envelope, to, reply.addr_spec if reply else None, reply.display_name if reply else None))
            self.wfile.write(b"250 Accepted\r\n")

with TCPServer(("127.0.0.1", 0), Mailbox) as sink:
    receiver = threading.Thread(target=sink.serve_forever, daemon=True)
    receiver.start()
    try:
        run = subprocess.run(["php"], input=base64.b64decode("__PHP__"), stdout=subprocess.PIPE,
            env={**os.environ, "QA_PORT": str(sink.server_address[1])}, timeout=440, check=True)
    finally:
        sink.shutdown()
        receiver.join(timeout=15)

result = json.loads(run.stdout)
expected = result["synthetic_recipients"]
unique = len(set(email for email, _, _, _ in seen))
assert len(seen) == expected and unique == expected, "SMTP capture contains an omission or duplicate"
assert all(a == b and reply == "reply@example.test" and name == "QA Replies" for a, b, reply, name in seen), "Wrong recipient or Reply-To headers"
result.update(smtp_receipts=len(seen),unique_recipients=unique,verified_reply_to_headers=len(seen),external_recipients=0)
print(json.dumps(result))
