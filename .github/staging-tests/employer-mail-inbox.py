import base64
import hashlib
import json
import pathlib
import re
import smtplib
import sys
import urllib.request
from email import policy
from email.parser import BytesParser

inbox = "http://127.0.0.1:8025/api/v1/"
sources = [
    "app/Http/Controllers/Immigration/EmployerPortalController.php",
    "app/Http/Controllers/Portal/ImmigrationEmployerController.php",
    "app/Mail/EmployerEngagementDocumentsMail.php",
    "app/Services/Immigration/EmployerEngagementDocuments.php",
]


def sha(data):
    return hashlib.sha256(data).hexdigest()


if sys.argv[1] == "payload":
    checks = {path: sha(pathlib.Path(path).read_bytes()) for path in sources}
    php = pathlib.Path(".github/staging-tests/employer-mail.php").read_bytes()
    print(json.dumps({"hashes": base64.b64encode(json.dumps(checks).encode()).decode(), "php": base64.b64encode(php).decode()}))
    sys.exit(0)

if sys.argv[1] == "replay":
    proof = json.loads(pathlib.Path(sys.argv[2]).read_text())
    recipient = proof["expected"]["recipient"]
    assert recipient.endswith("@example.test")
    with smtplib.SMTP("127.0.0.1", 1025, timeout=15) as smtp:
        for message in proof["messages"]:
            smtp.sendmail("staging-qa@example.test", [recipient], base64.b64decode(message))
    pathlib.Path(sys.argv[3]).write_text(json.dumps(proof["expected"]))
    sys.exit(0)

expected = json.loads(pathlib.Path(sys.argv[1]).read_text())
number = expected["number"]
recipient = expected["recipient"]
assert recipient.endswith("@example.test")
with urllib.request.urlopen(inbox + "messages") as response:
    messages = json.load(response)["messages"]
assert len(messages) == 3, "Expected one invitation and two document emails"

attachments_seen = set()
for message in messages:
    assert [address["Address"] for address in message["To"]] == [recipient]
    with urllib.request.urlopen(inbox + "message/" + message["ID"] + "/raw") as response:
        received = BytesParser(policy=policy.default).parsebytes(response.read())
    if received["Subject"] == "Your EP Employer Portal login details":
        body = received.get_body().get_content()
        assert any(re.fullmatch(r"Password: [A-Za-z0-9]+", line.strip()) for line in body.splitlines()), "Missing invitation password line"
        assert "https://staging.epathways.co.nz/login" in body
        attachments_seen.add("invitation")
        continue
    assert received["Subject"] == "Job Check engagement and invoice - " + number
    files = {file.get_filename(): sha(file.get_payload(decode=True)) for file in received.iter_attachments()}
    unsigned = number + "-engagement.pdf"
    signed = number + "-engagement-signed.pdf"
    invoice = number + "-invoice.pdf"
    if unsigned in files:
        assert files == {unsigned: expected["hashes"]["agreement"], invoice: expected["hashes"]["invoice"]}
        attachments_seen.add("issued")
    else:
        assert files == {signed: expected["hashes"]["signed"], invoice: expected["hashes"]["invoice"]}
        attachments_seen.add("signed")
assert attachments_seen == {"invitation", "issued", "signed"}
print("SMTP inbox received the credentials invitation, issued agreement and invoice, and signed agreement plus original invoice. Every PDF matched the staging bytes.")
