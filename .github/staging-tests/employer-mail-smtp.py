import base64
import json
import os
import re
import socketserver
import subprocess
import sys
import threading

payload = json.load(sys.stdin)
messages = []


class Inbox(socketserver.StreamRequestHandler):
    def reply(self, text):
        self.wfile.write((text + "\r\n").encode())

    def handle(self):
        self.request.settimeout(20)
        self.reply("220 Staging SMTP test inbox")
        recipient = None
        while line := self.rfile.readline(65537):
            command = line.decode("ascii", "replace").strip()
            verb = command.split(" ", 1)[0].upper()
            if verb in {"EHLO", "HELO", "NOOP", "RSET"}:
                if verb == "RSET":
                    recipient = None
                self.reply("250 staging-qa")
            elif verb == "MAIL":
                recipient = None
                self.reply("250 OK" if re.fullmatch(r"MAIL FROM:<staging-qa@example\.test>", command, re.I) else "550 Test senders only")
            elif verb == "RCPT":
                recipient = re.fullmatch(r"RCPT TO:<(employer-qa-[a-z0-9]+@example\.test)>", command, re.I)
                self.reply("250 OK" if recipient else "550 Test recipients only")
            elif verb == "DATA" and recipient:
                self.reply("354 End data with a single dot")
                data = bytearray()
                while chunk := self.rfile.readline(65537):
                    if chunk in {b".\r\n", b".\n"}:
                        break
                    data.extend(chunk[1:] if chunk.startswith(b"..") else chunk)
                    if len(data) > 8_000_000:
                        self.reply("552 Test message size limit exceeded")
                        return
                if not chunk:
                    return
                messages.append(base64.b64encode(data).decode())
                self.reply("250 Accepted by staging test inbox")
            elif verb == "QUIT":
                self.reply("221 Closing connection")
                return
            else:
                self.reply("503 Invalid test SMTP command")


with socketserver.ThreadingTCPServer(("127.0.0.1", 0), Inbox) as server:
    handler = threading.Thread(target=server.serve_forever, daemon=True)
    handler.start()
    env = dict(os.environ, EMPLOYER_QA_SMTP_PORT=str(server.server_address[1]), EMPLOYER_QA_HASHES=payload["hashes"])
    try:
        result = subprocess.run(
            ["php"], input=base64.b64decode(payload["php"]), stdout=subprocess.PIPE,
            env=env, cwd="/var/www/epathways-staging", timeout=220, check=True,
        )
    finally:
        server.shutdown()
assert len(messages) == 3, "Exactly three messages must arrive in the staging SMTP inbox"
print(json.dumps({"expected": json.loads(result.stdout), "messages": messages}))
