import base64
from email import policy
from email.parser import BytesParser
import json
import os
from socketserver import StreamRequestHandler, TCPServer
import subprocess
import threading

received = []


class StagingMailbox(StreamRequestHandler):
    def handle(self):
        self.request.settimeout(12)
        self.wfile.write(b"220 staging-mailbox.example.test test SMTP\r\n")
        while line := self.rfile.readline():
            command = line.strip().upper()
            if command == b"QUIT":
                self.wfile.write(b"221 Goodbye\r\n")
                return
            if command.startswith(b"RCPT TO:") and b"<BULK-MAIL-QA@EXAMPLE.TEST>" not in command:
                self.wfile.write(b"550 The staging mailbox only accepts the test recipient\r\n")
                continue
            if command == b"DATA":
                self.wfile.write(b"354 End with a line containing one dot\r\n")
                message = []
                while data := self.rfile.readline():
                    if data == b".\r\n":
                        break
                    message.append(data[1:] if data.startswith(b"..") else data)
                received.append(b"".join(message))
            self.wfile.write(b"250 Accepted\r\n")


with TCPServer(("127.0.0.1", 0), StagingMailbox) as mailbox:
    thread = threading.Thread(target=mailbox.serve_forever, daemon=True)
    thread.start()
    try:
        process = subprocess.run(
            ["php"], input=base64.b64decode("__PHP_BASE64__"),
            stdout=subprocess.PIPE, env={**os.environ, "QA_SMTP_PORT": str(mailbox.server_address[1])},
            timeout=70, check=True,
        )
    finally:
        mailbox.shutdown()
        thread.join(timeout=15)

result = json.loads(process.stdout)
assert len(received) == len(result["examples"]), "Unexpected SMTP message count"
result["received"] = []
for original in received:
    mime = BytesParser(policy=policy.default).parsebytes(original, headersonly=True)
    headers = {}
    for field in ("From", "Reply-To", "To"):
        headers[field] = [[address.display_name, address.addr_spec] for address in mime[field].addresses] if mime[field] else []
    result["received"].append({
        "subject": str(mime["Subject"]), "headers": headers, "date": str(mime["Date"]),
        "id": str(mime["Message-ID"]),
        "source": base64.b64encode(original.split(b"\r\n\r\n", 1)[0]).decode("ascii"),
    })
print(json.dumps(result))
