import email
import json
import smtplib
import sys
from email import policy
from pathlib import Path

first = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8"))
repeat = json.loads(Path(sys.argv[2]).read_text(encoding="utf-8"))
recipients = {"eireen.qa@example.test", "dev.luvep.qa@example.test", "dev.dimmigration.qa@example.test"}
assert len(first) == 3 and repeat == [], "Expected three captured emails and no repeat"
messages = [email.message_from_string(raw, policy=policy.SMTP) for raw in first]
assert {str(message["To"]) for message in messages} == recipients
with smtplib.SMTP("127.0.0.1", 1025, timeout=10) as mailbox:
    for message in messages:
        mailbox.send_message(message)
print("Staging generated three original messages on the first run and zero on the repeat. Captured originals loaded into the isolated test inbox.")