import email
import json
import smtplib
import sys
from email import policy
from pathlib import Path

def load(path):
    return json.loads(Path(path).read_text(encoding="utf-8"))

fixture, standard, english = map(load, sys.argv[1:])
messages = [email.message_from_string(entry["raw"], policy=policy.SMTP) for entry in (standard, english)]
assert standard["document_id"] != english["document_id"]
assert [str(message["To"]) for message in messages] == [fixture["clientEmail"]] * 2
assert [part.get_filename() for part in messages[0].iter_attachments()] == [standard["filename"]]
assert list(messages[1].iter_attachments()) == []
assert "/english-agreements/" + str(english["document_id"]) + "?" in messages[1].get_body(preferencelist=("html",)).get_content()
with smtplib.SMTP("127.0.0.1", 1025, timeout=10) as mailbox:
    for message in messages:
        mailbox.send_message(message)
print("Two original approval emails loaded into the isolated inbox.")