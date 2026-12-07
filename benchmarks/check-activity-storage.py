"""Execute generated SQLite activity protection SQL; no Laravel dependency."""

import json
import sqlite3
import subprocess
from pathlib import Path

root = Path(__file__).resolve().parents[1]
php = r"""require $argv[1]; echo json_encode(\Tetranyble\Kinship\Audit\ActivityStorageGuard::statements('sqlite','"activities"','ks_guard',fn($s)=>'"'.$s.'"'));"""
sql = json.loads(
    subprocess.check_output(
        ["php", "-r", php, str(root / "src/Audit/ActivityStorageGuard.php")]
    )
)
db = sqlite3.connect(":memory:")
db.execute("CREATE TABLE activities(id INTEGER PRIMARY KEY, description TEXT)")
for stmt in sql:
    db.execute(stmt)
db.execute("INSERT INTO activities VALUES(1,'original')")
for stmt in ["UPDATE activities SET description='tampered'", "DELETE FROM activities"]:
    try:
        db.execute(stmt)
        raise AssertionError("DML should have been rejected")
    except sqlite3.IntegrityError as exc:
        assert "append-only" in str(exc)
        print("PASS: rejected", stmt)
assert db.execute("SELECT description FROM activities").fetchone() == ("original",)
print("PASS: original activity retained")
